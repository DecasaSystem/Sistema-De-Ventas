<script setup>
import { ref, computed, watch } from 'vue'
import { editarOrden, editarPago, registrarAnticipo, buscarProductos, getTiendas, revisarCambiosDePlata } from '@/api/ordenes'
import SolicitarCambioModal from '@/components/ordenes/SolicitarCambioModal.vue'
import { getVariantes } from '@/api/inventario'
import { getReservaInfo } from '@/api/reserva'
import { useToast } from '@/composables/useToast'
import { hoyBogota } from '@/utils/fechas'
import { useAuthStore } from '@/stores/auth'
import { SPECS_TEMPLATES, resolverCategoria, camposParaModo } from '@/constants/specsConfig'
import CampoOpciones from '@/components/common/CampoOpciones.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import { piezasDeOpcion, precioPieza, enJuegos } from '@/utils/juegos'
import { getPromocionesVigentes } from '@/api/promociones'
import { promoParaItem, rebajaDePromo, textoHasta } from '@/utils/promociones'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { describirTrabajo, trabajosParaFormulario } from '@/utils/trabajosRestauracion'
import { useAjustesDeclaracion, aplicaDeclaracion, limpiarFicha, faltaEnFicha } from '@/utils/declaracionEspeciales'
import FichaEspecialEditor from '@/components/anexo/FichaEspecialEditor.vue'
import { useTelas } from '@/composables/useTelas'
import TelaPicker from '@/components/ordenes/TelaPicker.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import { pctDeMonto, montoDePct, formatPct } from '@/utils/descuentos'
import { PencilSquareIcon, XMarkIcon, SparklesIcon, MagnifyingGlassIcon, TrashIcon, PlusIcon, PhotoIcon, WrenchScrewdriverIcon, GiftIcon, BuildingStorefrontIcon, ExclamationTriangleIcon, PlayIcon } from '@heroicons/vue/24/outline'
import { comprimirImagen, nombreParaSubir } from '@/utils/comprimirImagen'
import { cloudinaryOpt, esUrlDePdf } from '@/utils/cloudinary'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import IconoS from '@/components/common/IconoS.vue'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import { esVideo } from '@/utils/video'
import FirmaCanvas from '@/components/FirmaCanvas.vue'
import api from '@/api'
import { confirmar } from '@/composables/useConfirmar'

const props = defineProps({
  show: Boolean,
  orden: { type: Object, required: true },
  /**
   * La orden ya salió: sólo se corrigen los papeles.
   *
   * Se puede cambiar la foto de la factura, el anexo, las notas, la dirección
   * y lo que describe cada pieza; no el precio, la cantidad, los descuentos ni
   * qué productos lleva, porque eso ya se cobró, ya descontó bodega y ya
   * calculó comisión. El servidor lo rechaza igual: esto es para no ofrecer
   * campos que no se van a poder guardar.
   */
  soloPapeles: { type: Boolean, default: false },
  /**
   * Atajo desde el producto en el detalle de la orden (usuario, 2026-12-14):
   * { itemId, accion: 'quitar' | 'cambiar' }. Muestra solo ese producto y, al
   * cambiarlo, el formulario de "Agregar producto" para el reemplazo. Lo demás
   * de la orden no se toca. El vendedor no lo guarda: va como solicitud al
   * supervisor que escoja, igual que desde Editar orden.
   */
  atajo: { type: Object, default: null },
})
const emit = defineEmits(['close', 'guardado'])
const toast = useToast()
// Las fechas prometidas no se escogen en un día que ya pasó (hoy en Colombia,
// no en UTC: después de las 7 p. m. sería mañana).
const hoyMin = hoyBogota()
const auth  = useAuthStore()

const notas          = ref('')
// Fecha que se le prometio al cliente; referencia para quien asigna la entrega
const fechaSugeridaVendedor = ref('')

/**
 * Al corregir la fecha prometida, los ítems que seguían con la vieja la siguen
 * (el servidor hace lo mismo). Así quien edita ve aquí lo que va a quedar, y no
 * "10 jul" en el ítem con "10 nov" arriba. El que ya tenía otra fecha se queda.
 */
function cambiarFechaPrometida(e) {
  const vieja = fechaSugeridaVendedor.value
  const nueva = e.target.value
  // Escrita a mano se puede saltar el `min`: un día que ya pasó deja la orden
  // atrasada apenas se guarda. Se vuelve a la que tenía (el servidor también
  // la frena).
  if (nueva && nueva < hoyMin && nueva !== vieja) {
    e.target.value = vieja || ''
    toast.error('La fecha prometida no puede ser anterior a hoy.')
    return
  }
  fechaSugeridaVendedor.value = nueva
  if (!nueva) return
  for (const item of items.value) {
    if (!item.fecha_entrega_prom || item.fecha_entrega_prom === vieja) {
      item.fecha_entrega_prom = nueva
    }
  }
}
const canal        = ref('')
const direccionEnvio = ref('')
const ciudadEnvio    = ref('')
const anticipoPct    = ref('')
const items          = ref([])
const itemsEliminar  = ref([])   // IDs de ítems existentes a borrar
const itemsNuevos    = ref([])   // Ítems nuevos a agregar
const guardando      = ref(false)

// ── Anticipo ─────────────────────────────────────────────────────────────────
const pagoAnticipo       = ref(null)   // pago tipo='anticipo' de la orden, si existe
const anticipoMonto      = ref('')
const anticipoMetodo     = ref('efectivo')
const anticipoReferencia = ref('')

// Sin anticipo registrado (la orden se creó con $0, o viene de una
// cotización) se puede registrar desde aquí, en plata, mientras la orden no
// haya salido: los mismos estados en los que se puede corregir el monto.
const puedeRegistrarAnticipo = computed(() =>
  !pagoAnticipo.value && !props.soloPapeles
  && ['pendiente_anticipo', 'en_produccion'].includes(props.orden?.estado)
)

// ── Reasignación (solo supervisor) ──────────────────────────────────────────
const esSupervisor  = computed(() => auth.usuario?.rol === 'supervisor')

// Un vendedor no cambia dinero solo: precios, cantidades, productos,
// descuentos y abonos van como solicitud a un supervisor (con motivo y foto).
// Lo demás lo guarda directo. El borrador no: todavía no es una venta.
// La misma regla que el servidor (App\Services\CambiosDePlata).
const necesitaAprobacion = computed(() =>
  auth.usuario?.rol === 'vendedor' && props.orden?.estado !== 'borrador')
const solicitud = ref(null)   // { cambios, pedido } cuando hay que pedir aprobación

/**
 * El payload sin lo que es dinero: lo que el vendedor guarda directo.
 * El precio que se le pone a lo que espera cotización sí va: es el paso
 * normal de esas órdenes, no una corrección.
 */
function sinDinero(payload) {
  const {
    anticipo_pct, descuento_total, descuento_condicionado_monto, costo_envio, items_eliminar, items_nuevos,
    ...resto
  } = payload
  if (resto.items) {
    // El descuento del producto va con su precio: a la solicitud, no ya.
    resto.items = resto.items.map(({ precio_unitario, cantidad, producto_id, es_regalo, descuento_unitario, ...i }) => {
      const original = items.value.find(x => x.id === i.id)
      return original?._esperaCosto ? { ...i, precio_unitario } : i
    })
  }
  return resto
}
// En una orden que ya salió, el supervisor igual puede corregir el precio y
// los descuentos (se vendió por menos de lo registrado, por ejemplo). No
// productos ni cantidades: eso ya descontó bodega.
const corrigePrecios  = computed(() => props.soloPapeles && esSupervisor.value)
const puedeTocarPrecio = computed(() => !props.soloPapeles || corrigePrecios.value)
const vendedorId    = ref(null)
const tiendaId      = ref(null)
const covendedorId  = ref(null)
const esCompartida  = ref(false)
const tiendaAbonadaId = ref(null)   // media venta abonada a una tienda

// FV2 "sin restar el IVA": al crearla la prende quien tiene el permiso; si se
// le olvidó (o se marcó de más), la corrige un super admin. Cambia la
// bonificación del 5 % directo de quien la vendió (independientes y tiendas
// sin meta), Finanzas la cuenta como venta no gravada y no lleva IVA al facturar.
const esSuperAdmin  = computed(() => !!auth.usuario?.es_super_admin)
const fv2SinIva     = ref(false)
const puedeTocarIva = computed(() => esSuperAdmin.value && props.orden?.serie === 'FV2')
const tiendasLista    = ref([])
const vendedoresLista = ref([])

// La lista trae también a quien no es de ventas pero ayuda (conductor, taller).
// Vendedor de la orden solo puede ser quien tiene "Apto para ventas"; con
// "Apto para compartir ventas" solo sale de co-vendedor. El servidor lo revisa.
const opcionesVendedor = computed(() => {
  const list = vendedoresLista.value.filter(v => v.puede_vender !== false)
  const actual = props.orden.vendedor
  if (actual && !list.some(v => v.id === actual.id)) list.unshift({ id: actual.id, nombre: actual.nombre })
  return list
})
const opcionesCovendedor = computed(() => {
  const list = vendedoresLista.value.filter(v => v.puede_compartir !== false)
  const actual = props.orden.covendedor
  if (actual && !list.some(v => v.id === actual.id)) list.unshift({ id: actual.id, nombre: actual.nombre })
  return list
})

async function cargarListasSupervisor() {
  if (tiendasLista.value.length) return
  try {
    const [tiendasRes, asesoresRes] = await Promise.all([getTiendas(), api.get('/asesores', { params: { con_ayudantes: 1 } })])
    tiendasLista.value    = tiendasRes.data
    vendedoresLista.value = asesoresRes.data
  } catch {}
}

// ── Totales en tiempo real ───────────────────────────────────────────────────
// El descuento se guarda en pesos, así que aquí se edita en pesos. Antes se
// derivaba el % del monto, se redondeaba a un decimal y se recalculaba el monto
// desde ese %: un descuento de $100.000 sobre $1.350.000 se convertía en
// $99.900 con solo abrir el modal y guardar.
const descuentoModoEdit  = ref('monto')   // 'monto' | 'pct'
const descuentoInputEdit = ref(0)

const subtotalEstimado = computed(() => {
  const existentes = items.value
    .filter(i => !itemsEliminar.value.includes(i.id))
    .reduce((s, i) => s + precioEfectivo(i) * (i.cantidad || 1), 0)
  const nuevos = itemsNuevos.value
    .reduce((s, i) => s + (parseFloat(i.precio_unitario) || 0) * (parseInt(i.cantidad) || 1), 0)
  return existentes + nuevos
})

/** Un porcentaje por encima de 100 no significa nada. Sin tope, escribir 90000
 *  pensando en pesos mientras el campo está en % dejaba el total en $0. */
function pctValido(v) {
  return Math.min(Math.max(0, Number(v) || 0), 100)
}

const descuentoTotalEdit = computed(() => {
  const v = Number(descuentoInputEdit.value) || 0
  const bruto = descuentoModoEdit.value === 'pct'
    ? montoDePct(pctValido(v), subtotalEstimado.value)
    : Math.round(Math.max(0, v))
  return Math.min(bruto, subtotalEstimado.value)
})

const descuentoPctEdit = computed(() => pctDeMonto(descuentoTotalEdit.value, subtotalEstimado.value))

// ── Descuento por efectivo/transferencia ────────────────────────────────────
// No se podía editar, y peor: al guardar cualquier cambio el backend rehacía el
// total sin tenerlo en cuenta, así que se perdía solo y el precio le subía al
// cliente. Ya no.
const descCondModoEdit  = ref('monto')
const descCondInputEdit = ref(0)

const baseCondEdit = computed(() =>
  Math.max(0, subtotalEstimado.value - descuentoTotalEdit.value)
)

const descCondEdit = computed(() => {
  const v = Number(descCondInputEdit.value) || 0
  const bruto = descCondModoEdit.value === 'pct'
    ? montoDePct(pctValido(v), baseCondEdit.value)
    : Math.round(Math.max(0, v))
  return Math.min(bruto, baseCondEdit.value)
})

const descCondPctEdit = computed(() => pctDeMonto(descCondEdit.value, baseCondEdit.value))

/** Ya se perdió por haber pagado con tarjeta: no se vuelve a ofrecer. */
const condicionadoRevertido = computed(() =>
  !!props.orden?.descuento_condicionado_revertido_at
)

// El flete (usuario, 2026-12-04): se cobra entero, encima de los descuentos.
const costoEnvioInputEdit = ref(0)
const costoEnvioEdit = computed(() => Math.round(Math.max(0, Number(costoEnvioInputEdit.value) || 0)))

const totalEstimado = computed(() =>
  Math.max(0, baseCondEdit.value - descCondEdit.value) + costoEnvioEdit.value
)

// ── Consulta de costo dejada activada por error ──────────────────────────────
// La orden está trabada esperando al supervisor. El backend la destraba solo
// cuando NINGÚN ítem personalizado sigue en cero, así que aquí se cuenta lo
// que falta para poder decirlo antes de guardar.
const itemsEsperandoCosto = computed(() =>
  items.value.filter(i => i._esperaCosto && !itemsEliminar.value.includes(i.id))
)
const faltanPreciosPorPoner = computed(() =>
  itemsEsperandoCosto.value.filter(i => !(Number(i.precio_unitario) > 0))
)
/** Se le puso precio a todo lo que faltaba: al guardar, la orden se destraba. */
const seDestrabaAlGuardar = computed(() =>
  props.orden?.estado === 'pendiente_cotizacion'
  && itemsEsperandoCosto.value.length > 0
  && faltanPreciosPorPoner.value.length === 0
)

/** El total quedaría en cero: casi siempre es una digitación mal puesta. */
const totalEditEnCero = computed(() =>
  subtotalEstimado.value > 0 && totalEstimado.value - costoEnvioEdit.value === 0
)

// ── Eliminar ítem existente ──────────────────────────────────────────────────
function marcarEliminar(item) {
  const prod = item._produccion
  // Una pieza cancelada ya no está en el taller, y quitarla de la orden es
  // justo lo que uno va a hacer después de cancelarla: se mandó a fabricar
  // algo que no había que fabricar. Lo que sigue bloqueado es el trabajo de
  // verdad en curso.
  const enCurso = prod
    && prod.estado !== 'cancelado'
    && prod.pasos?.some(p => ['en_proceso', 'completado'].includes(p.estado))
  if (enCurso) {
    toast.error(`"${item.producto_nombre || item.nombre_custom || 'Este ítem'}" ya está en producción. `
      + 'Si fue un error, cancélalo primero desde Producción.')
    return
  }
  itemsEliminar.value.push(item.id)
}
function desmarcarEliminar(itemId) {
  itemsEliminar.value = itemsEliminar.value.filter(id => id !== itemId)
}

// ── Nuevo ítem ───────────────────────────────────────────────────────────────
const nuevoQuery      = ref('')
const nuevoResultados = ref([])
const nuevoBuscando   = ref(false)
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
    cantidad: 1, precio_unitario: '', stock_libre: null, _stockBase: null,
    // El producto como llega de la búsqueda: dice si se vende en juego.
    _producto: null,
    _piezas_por_juego: 0, _por_juego: true, _precio_juego: null, _precio_pieza: null,
    // Descuento propio del producto: en pesos por unidad o en %.
    _descuento_modo: 'monto', _descuento_valor: 0,
    // La fecha que se le promete por este producto; arranca con la de la orden.
    fecha_entrega_prom: fechaSugeridaVendedor.value || '',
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

/**
 * Cantidad y precio como los guarda el servidor: siempre en piezas. Un juego
 * de $900.000 sale como 2 piezas de $450.000 (hacia abajo al centavo, para
 * que las piezas nunca sumen más que el juego). Igual que Nueva orden.
 */
function lineaNuevaParaEnviar(i) {
  const k = i._piezas_por_juego
  const cant = parseInt(i.cantidad) || 1
  const precio = parseFloat(i.precio_unitario)
  if (!k) return { cantidad: cant, precio_unitario: precio }
  if (i._por_juego) {
    return { cantidad: cant * k, precio_unitario: Math.floor(precio / k * 100) / 100, venta_juego: 'juego' }
  }
  return { cantidad: cant, precio_unitario: precio, venta_juego: 'pieza' }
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
const nuevoTiendaOrigen = ref(null)   // tienda de la que sale el stock del ítem nuevo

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

// La Bodega Fábrica no viene en /tiendas: ese endpoint filtra es_fabrica. Se
// pide aparte y se agrega a mano al selector, igual que en Nueva Orden, para
// poder sacar de la reserva un producto que en la tienda ya no hay.
const fabricaId = ref(null)

// "Independientes" agrupa a los vendedores sin tienda: no es una bodega y no
// tiene stock del que sacar. Mismo criterio que en Nueva Orden.
/** El vendedor de la orden (o el que se esta poniendo) es independiente? */
const vendedorEsIndependiente = computed(() => {
  const id = vendedorId.value ?? props.orden?.vendedor_id
  // Si sigue siendo el vendedor de la orden, se cree al dato que vino con
  // ella: la lista de asesores no trae ebanistas, y Henry es uno.
  if (id === props.orden?.vendedor_id) return !!props.orden?.vendedor?.independiente
  return !!vendedoresLista.value.find(v => v.id === id)?.independiente
})
// Si el vendedor nuevo tiene tienda, la orden se va con él (lo hace el
// servidor al guardar, salvo que se escoja otra tienda a mano). Se avisa
// para que no sea una sorpresa.
const tiendaQueToma = computed(() => {
  if (!vendedorId.value || vendedorId.value === props.orden?.vendedor_id) return null
  if (tiendaId.value !== (props.orden?.tienda_id ?? null)) return null
  const v = vendedoresLista.value.find(x => x.id === vendedorId.value)
  if (!v?.tienda || v.tienda === '—' || v.tienda === props.orden?.tienda?.nombre) return null
  return { tienda: v.tienda, nombre: v.nombre }
})
const tiendasAbonables = computed(() =>
  tiendasLista.value.filter(t => !t.es_fabrica && !t.es_independientes && t.id !== tiendaId.value)
)

// Abonarle la mitad de la venta a un almacén no cambia de quién es la venta,
// así que el propio vendedor independiente puede fijarlo/quitarlo si se le
// olvidó al crear la orden. El supervisor lo hace desde "Reasignar".
const puedeEditarAbonoTienda = computed(() =>
  !props.soloPapeles
  && !esSupervisor.value
  && vendedorEsIndependiente.value
  && props.orden?.vendedor_id === auth.usuario?.id
)

const tiendasOrigen = computed(() =>
  tiendasLista.value.filter(t => !t.es_independientes)
)

async function cargarTiendas() {
  if (!fabricaId.value) {
    try { const { data } = await getReservaInfo(); fabricaId.value = data.id } catch {}
  }
  if (tiendasLista.value.length) return
  try { const { data } = await getTiendas(); tiendasLista.value = data } catch {}
}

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
  // Las variantes y su stock dependen de la tienda → recargar
  await cargarVariantesNuevo()
  aplicarJuegoNuevo()
}
watch(nuevoTiendaOrigen, refrescarStockNuevo)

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
// Los campos de la plantilla, como en Nueva orden: lo de catálogo no pide los
// que solo tienen sentido en un diseño nuevo.
const nuevoCamposSpecs = computed(() => camposParaModo(nuevoTemplate.value, !nuevoItem.value.es_custom))

let nuevoDebounce = null
async function onBuscarNuevo(term) {
  nuevoQuery.value = term
  clearTimeout(nuevoDebounce)
  if (!term || term.length < 2) { nuevoResultados.value = []; return }
  nuevoDebounce = setTimeout(async () => {
    nuevoBuscando.value = true
    try {
      const { data } = await buscarProductos(term, nuevoTiendaOrigen.value)
      nuevoResultados.value = Array.isArray(data) ? data : (data.data ?? [])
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
  nuevoItem.value.modo               = 'stock'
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

/** Obsequiar (o dejar de obsequiar) un ítem que ya está en la orden. */
function toggleRegaloItem(item) {
  item._regalo = !item._regalo
  // Un obsequio ya vale $0: un descuento encima no significa nada
  if (item._regalo) item._descuento_valor = 0
}

function iniciarRestauracion() {
  nuevoItem.value = nuevoItemVacio()
  nuevoItem.value.es_custom        = true
  nuevoItem.value.es_restauracion  = true
  nuevoItem.value.categoria_custom = 'Restauración'
  nuevoQuery.value = ''
  nuevoResultados.value = []
}

// Consolida la tela elegida por campo del ítem nuevo (fase posterior: picker visual)
function telaResumidaNuevo(key) {
  const s = nuevoItem.value._telaSelections?.[key]
  if (!s?.marca || !s?.tipo || !s?.color) return ''
  return [s.marca, s.tipo, s.color].join(' · ')
}

/** Sube un archivo y devuelve su URL, o null si falló. */
async function subirFoto(file, carpeta) {
  const token = localStorage.getItem('token')
  const fd = new FormData()
  fd.append('foto', await comprimirImagen(file), nombreParaSubir(file, 'foto'))
  fd.append('folder', carpeta)
  const res  = await fetch('/api/upload/foto', {
    method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd,
  })
  const data = await res.json()
  return data.url ?? null
}

async function onNuevaFoto(e) {
  const files = Array.from(e.target.files || [])
  if (!files.length) return
  nuevoItem.value._subiendo = true
  try {
    for (const file of files) {
      const url = await subirFoto(file, 'bocetos')
      if (url) nuevoItem.value.boceto_urls.push(url)
    }
  } catch { toast.error('No se pudo subir la foto.') }
  finally { nuevoItem.value._subiendo = false; e.target.value = '' }
}

// ── Bocetos de un ítem que ya existe ────────────────────────────────────────
async function onBocetoItem(e, item) {
  const files = Array.from(e.target.files || [])
  if (!files.length) return
  if (item.boceto_urls.length + files.length > 10) {
    toast.error('Máximo 10 fotos por ítem.')
    e.target.value = ''
    return
  }
  item._subiendoBoceto = true
  try {
    for (const file of files) {
      const url = await subirFoto(file, 'bocetos')
      if (url) item.boceto_urls.push(url)
    }
  } catch { toast.error('No se pudo subir la foto.') }
  finally { item._subiendoBoceto = false; e.target.value = '' }
}

function quitarBocetoItem(item, i) {
  item.boceto_urls.splice(i, 1)
}

// ── Fotos de la orden (factura y anexo) ─────────────────────────────────────
const facturaFotoUrl = ref('')
const anexoFotoUrl   = ref('')
const subiendoOrden  = ref('')   // 'factura' | 'anexo' | ''

// ── Firma del cliente ───────────────────────────────────────────────────────
// Se vuelve a tomar en el momento, como al crear la orden; no se sube un
// archivo. Es la constancia de que el cliente aceptó, así que solo se
// reemplaza cuando quedó mal — nunca se borra.
const cambiandoFirma = ref(false)
const firmaBlob      = ref(null)
const firmaNuevaUrl  = ref('')

function abrirCambioFirma() {
  cambiandoFirma.value = true
  firmaBlob.value      = null
  firmaNuevaUrl.value  = ''
}

function cancelarCambioFirma() {
  cambiandoFirma.value = false
  firmaBlob.value      = null
  firmaNuevaUrl.value  = ''
}

async function onFotoOrden(e, cual) {
  const file = (e.target.files || [])[0]
  if (!file) return
  subiendoOrden.value = cual
  try {
    const url = await subirFoto(file, cual === 'factura' ? 'facturas' : 'anexos')
    if (url) {
      if (cual === 'factura') facturaFotoUrl.value = url
      else                    anexoFotoUrl.value   = url
    }
  } catch { toast.error('No se pudo subir la foto.') }
  finally { subiendoOrden.value = ''; e.target.value = '' }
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
function hayNuevoSinAgregar() {
  const n = nuevoItem.value
  return !!n && (!!n.producto_id || !!(n.nombre_custom ?? '').trim())
}

/** Devuelve true si el ítem quedó agregado; false si algo faltaba (ya avisado). */
function agregarNuevo() {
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
  if (!(parseInt(n.cantidad) >= 1)) {
    toast.error('La cantidad tiene que ser 1 o más.'); return false
  }

  const esUnico         = n.es_custom && !n.es_restauracion && !!n.producto_unico
  const esPersonalizado = n.es_custom || n.modo === 'personalizado' || n.modo === 'fabricar'
  const retapizar       = !n.es_custom && n.modo === 'retapizar'

  // Consolidar specs (campos del template + telas elegidas + notas). El mueble
  // único no lleva: no va a ningún taller.
  const specs = esUnico ? {} : { ...n.specs }
  if (!esUnico) {
    for (const key of Object.keys(n._telaSelections ?? {})) {
      const tela = telaResumidaNuevo(key)
      if (tela) specs[key] = tela
    }
    if (n.specs_notas) specs.notas = n.specs_notas
  }
  // El trabajo a realizar es lo que el taller necesita leer de una
  // restauración: los trabajos marcados con su cantidad y las notas.
  if (n.es_restauracion) {
    delete specs.notas
    const trabajo = trabajoRestauracionNuevo.value
    if (trabajo) specs.descripcion_trabajo = trabajo
  }

  if (!retapizar) delete specs.trabajo
  if (retapizar) {
    specs.trabajo = trabajoDe(n)
    // Sin la tela nueva el taller no tiene nada que hacerle al sofá; sin
    // decir qué color o qué arreglo, tampoco.
    if (esCambioTela(n) && !specs.tela) {
      toast.error('Elige la tela nueva para mandarlo a retapizar.')
      return false
    }
    if (!esCambioTela(n)) {
      delete specs.tela
      if (!specs.notas?.trim()) {
        toast.error('Di qué hay que hacerle en la fábrica.')
        return false
      }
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
  itemsNuevos.value.push({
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
  })
  // Se puede ver que falta, pero no frena: la ficha se completa también
  // desde el detalle de la orden antes de mandarla a firmar.
  if (nuevoPideFicha.value && faltaEnFicha(n.ficha_especial)) {
    toast.info(`Agregado. A la ficha para el cliente le falta ${faltaEnFicha(n.ficha_especial)}.`)
  }
  nuevoItem.value = nuevoItemVacio()
  nuevoQuery.value = ''
  trabajoPropioNuevo.value = ''
  nuevoVariantes.value = []
  nuevoVCGrupos.value  = []
  nuevoVCSelec.value   = {}
  return true
}
function quitarNuevo(idx) {
  itemsNuevos.value.splice(idx, 1)
}

/** Precio unitario con el descuento del ítem, en pesos o en %. */
function precioEfectivo(item) {
  // Un obsequio vale $0 pase lo que pase con el descuento
  if (item._regalo) return 0

  const base  = item.precio_unitario ?? 0
  const valor = Number(item._descuento_valor) || 0
  if (!valor) return base

  const rebaja = (item._descuento_modo ?? 'monto') === 'pct'
    ? Math.round(base * valor / 100)
    : Math.round(valor)

  return Math.max(0, base - rebaja)
}

function descuentoItemMonto(item) {
  return Math.max(0, (item.precio_unitario ?? 0) - precioEfectivo(item))
}

/**
 * Un descuento nuevo sobre un producto que ya estaba: se manda lo que queda
 * rebajado en total (el de antes + el de ahora), para que el detalle y el PDF
 * lo digan. Sin descuento nuevo no se manda nada y el servidor deja el que había
 * (o lo suelta si el precio se cambió a mano).
 */
function descuentoParaEnviar(item) {
  const nuevo = descuentoItemMonto(item)
  if (item._regalo || !(nuevo > 0)) return {}
  return { descuento_unitario: Math.round(((item._descuento_guardado || 0) + nuevo) * 100) / 100 }
}

/** Pesos con separador de miles, sin decimales: 1.020.000 */
function pesos(v) {
  return new Intl.NumberFormat('es-CO').format(Math.round(Number(v) || 0))
}

// ── Especificaciones por categoría (mismos templates que al crear la orden) ──
function getTemplate(item) {
  const nombre = item.producto_nombre || item.nombre_custom
  const cat    = item.producto_categoria || item.categoria_custom
  const key = resolverCategoria(nombre, cat)
  return SPECS_TEMPLATES[key] ?? SPECS_TEMPLATES['generico']
}

// Nombres legibles de campos que se guardan pero que ninguna plantilla declara
const ETIQUETAS_SUELTAS = {
  descripcion_trabajo: 'Trabajo a realizar',
  variante_marca:      'Marca de la tela',
  variante_color:      'Color de la tela',
  descripcion:         'Descripción',
  trabajo:             'Trabajo',
}

/**
 * Lo que el ítem tiene guardado y su plantilla no dibuja.
 *
 * La plantilla sale de adivinar la categoría por el nombre, así que puede no
 * coincidir con la de quien lo creó: una restauración de un "MODULAR TORONTO"
 * cae en la plantilla de modulares, que no tiene "Trabajo a realizar", y el
 * texto que escribió el vendedor quedaba guardado pero invisible — no había
 * forma de corregir ni una letra.
 *
 * Se guardaban bien y se mandaban de vuelta al guardar; solo faltaba pintarlos.
 */
function specsSueltas(item) {
  const conocidas = new Set((getTemplate(item).campos ?? []).map(c => c.key))
  return Object.keys(item.specs ?? {})
    .filter(k => ! conocidas.has(k))
    .map(k => ({
      key:   k,
      label: ETIQUETAS_SUELTAS[k] ?? (k.charAt(0).toUpperCase() + k.slice(1).replace(/_/g, ' ')),
    }))
}

// product search per item
const buscando  = ref({})
const resultados = ref({})
const query = ref({})

watch(() => props.show, (v) => {
  if (!v) return
  cargarTelas()
  notas.value          = props.orden.notas ?? ''
  facturaFotoUrl.value = props.orden.factura_foto_url ?? ''
  anexoFotoUrl.value   = props.orden.anexo_foto_url ?? ''
  fechaSugeridaVendedor.value = props.orden.fecha_sugerida_vendedor
    ? String(props.orden.fecha_sugerida_vendedor).substring(0, 10)
    : ''
  canal.value          = props.orden.canal ?? ''
  direccionEnvio.value = props.orden.direccion_envio ?? ''
  ciudadEnvio.value    = props.orden.ciudad_envio ?? ''
  // Number() a propósito: si llega "50.00" —como lo mandaba el backend antes—
  // el campo mostraba "50,00", y nadie escribe medio punto de anticipo.
  anticipoPct.value    = props.orden.anticipo_pct != null ? Number(props.orden.anticipo_pct) : ''
  // El descuento se carga en pesos, tal como está guardado. Derivarlo a % y
  // recalcularlo desde ahí perdía dinero en cada edición.
  descuentoModoEdit.value  = 'monto'
  descuentoInputEdit.value = Number(props.orden.descuento_total || 0)

  descCondModoEdit.value  = 'monto'
  descCondInputEdit.value = Number(props.orden.descuento_condicionado || 0)
  costoEnvioInputEdit.value = Number(props.orden.costo_envio || 0)

  pagoAnticipo.value       = (props.orden.pagos ?? []).find(p => p.tipo === 'anticipo') ?? null
  anticipoMonto.value      = pagoAnticipo.value?.monto ?? ''
  anticipoMetodo.value     = pagoAnticipo.value?.metodo ?? 'efectivo'
  anticipoReferencia.value = pagoAnticipo.value?.referencia ?? ''

  vendedorId.value   = props.orden.vendedor_id ?? null
  tiendaId.value     = props.orden.tienda_id ?? null
  covendedorId.value = props.orden.covendedor_id ?? null
  esCompartida.value = !!props.orden.es_compartida
  tiendaAbonadaId.value = props.orden.tienda_abonada_id ?? null
  fv2SinIva.value       = !!props.orden.sin_descontar_iva
  if (esSupervisor.value) cargarListasSupervisor()

  itemsEliminar.value  = []
  itemsNuevos.value    = []
  nuevoItem.value      = nuevoItemVacio()
  nuevoVariantes.value = []
  nuevoVCGrupos.value  = []
  nuevoVCSelec.value   = {}
  trabajoPropioNuevo.value = ''
  nuevoTiendaOrigen.value = props.orden.tienda_id ?? null
  // Las promociones son las de la tienda de la venta, como al crearla.
  if (!props.soloPapeles) cargarPromociones(props.orden.tienda_id)
  cargarTiendas()
  nuevoQuery.value     = ''
  items.value = (props.orden.items ?? []).map(item => {
    // Se preserva TAL CUAL el objeto de specs original (sea cual sea su
    // categoría/esquema) para no perder campos que este formulario no conoce.
    const specsRaw = { ...(item.specs_personalizacion || {}) }
    const notasPrevias = specsRaw.notas || ''
    delete specsRaw.notas
    return {
      id: item.id,
      es_personalizado: item.es_personalizado,
      producto_id: item.producto?.id ?? item.producto_id,
      // Un diseño especial no tiene producto de catálogo: su nombre vive en
      // nombre_custom. Sin esto se veía en blanco en toda la pantalla y la
      // plantilla de specs se resolvía con el nombre vacío.
      producto_nombre: item.producto?.nombre ?? item.nombre_custom ?? '',
      nombre_custom: item.nombre_custom ?? '',
      producto_categoria: item.producto?.categoria ?? null,
      categoria_custom: item.categoria_custom ?? null,
      // catalogo | retapizar | personalizado | fabricar | diseno_especial | restauracion
      _tipo_item: item.tipo_item,
      // Mueble de stock que se manda a la fábrica a cambiarle la tela. Se
      // guarda cómo venía para mandar la marca solo si cambió.
      _retapizar:         !!item.retapizar,
      _retapizarOriginal: !!item.retapizar,
      // La tela que tiene el mueble ("Azul → Rojo" si ya se retapiza): es lo
      // que se muestra como "tela actual" al marcarlo.
      variante_texto: item.variante_texto ?? '',
      cantidad: item.cantidad,
      precio_unitario: item.precio_unitario,
      _descuento_modo: 'monto',
      _descuento_valor: 0,
      // El descuento que ya tenía (Nueva orden). Uno nuevo se le suma.
      _descuento_guardado: Number(item.descuento_unitario) || 0,
      // "Obsequio" no se guarda en la base: es un ítem en $0. Al abrir se
      // deduce del precio, que es la única señal que hay. Se excluyen las
      // órdenes que esperan precio, donde el 0 significa "todavía sin cotizar",
      // no cortesía.
      // Ya viene guardado: antes se adivinaba por el precio, y en $0 esta
      // tanto el obsequio como lo que espera cotizacion.
      _regalo: item.es_regalo ?? (Number(item.precio_unitario) === 0
               && props.orden.estado !== 'pendiente_cotizacion'),      // Se dejó activado "consultar costo" y la orden quedó esperando al
      // supervisor. Se marca al abrir, no sobre el precio que se está
      // escribiendo, para que el aviso no desaparezca al teclear el primer dígito.
      _esperaCosto: props.orden.estado === 'pendiente_cotizacion'
                    && (item.es_personalizado || item.retapizar)
                    && Number(item.precio_unitario) === 0,
      fecha_entrega_prom: item.fecha_entrega_prom
        ? String(item.fecha_entrega_prom).substring(0, 10)
        : '',
      _produccion: item.produccion ?? null,
      specs: specsRaw,
      specs_notas: notasPrevias,
      _telaSelections: {},
      // Copia propia: se edita aquí y solo se manda al guardar
      boceto_urls: [...(item.bocetos_list ?? [])],
      _bocetosOriginales: [...(item.bocetos_list ?? [])],
      _subiendoBoceto: false,
    }
  })
  query.value = {}
  resultados.value = {}
  buscando.value = {}

  // Atajo: el producto ya va marcado para salir; si se cambia, el reemplazo
  // arranca con la misma cantidad.
  if (props.atajo && !props.soloPapeles) {
    const item = items.value.find(i => i.id === props.atajo.itemId)
    if (item) {
      marcarEliminar(item)
      if (props.atajo.accion === 'cambiar') nuevoItem.value.cantidad = item.cantidad
    }
  }
})

const itemsVisibles = computed(() => props.atajo
  ? items.value.filter(i => i.id === props.atajo.itemId)
  : items.value)
const atajoBloqueado = computed(() => !!props.atajo && !itemsEliminar.value.includes(props.atajo.itemId))
const tituloModal = computed(() => {
  if (props.atajo?.accion === 'quitar')  return 'Quitar producto'
  if (props.atajo?.accion === 'cambiar') return 'Cambiar producto'
  return `Editar orden ${props.orden.referencia ?? `#${props.orden.numero_orden ?? props.orden.id}`}`
})

// ── Inventario de telas (compartido con nueva orden y completar borrador) ────
const { cargarTelas } = useTelas()

// ── Selección de tela nueva por campo (marca → tipo → color) ────────────────
function getTelaSelection(item, key) {
  if (!item._telaSelections[key]) item._telaSelections[key] = { marca: '', tipo: '', color: '' }
  return item._telaSelections[key]
}
function telaResumidaCampo(item, key) {
  const s = item._telaSelections?.[key]
  if (!s?.marca || !s?.tipo || !s?.color) return ''
  return [s.marca, s.tipo, s.color].join(' · ')
}

// ── Búsqueda de producto ─────────────────────────────────────────────────────
let debounceTimer = null
async function onBuscarProducto(itemId, term) {
  query.value[itemId] = term
  clearTimeout(debounceTimer)
  if (!term || term.length < 2) { resultados.value[itemId] = []; return }
  debounceTimer = setTimeout(async () => {
    buscando.value[itemId] = true
    try {
      const { data } = await buscarProductos(term)
      resultados.value[itemId] = Array.isArray(data) ? data : (data.data ?? [])
    } catch { resultados.value[itemId] = [] }
    finally { buscando.value[itemId] = false }
  }, 300)
}

function seleccionarProducto(item, producto) {
  item.producto_id   = producto.id
  item.producto_nombre = producto.nombre
  query.value[item.id] = ''
  resultados.value[item.id] = []
  // Si se retapiza, la "tela actual" era la del mueble de antes: del nuevo
  // no se sabe. El servidor rehace la línea "de qué tela a qué tela".
  if (item._retapizar) {
    delete item.specs.tela_original
    item.variante_texto = ''
  }
}

/**
 * Mandar a cambiar de tela un mueble de stock que ya está en la orden.
 *
 * El caso: el cliente compró el sofá tal cual y después se arrepintió del
 * color. No hay que quitarlo y volverlo a agregar —perdería la reserva, el
 * precio pactado y el descuento—: se le marca, se elige la tela nueva y al
 * guardar el backend le crea la producción. Sigue apartado en la tienda.
 *
 * Desmarcarlo es el camino inverso, y solo cabe mientras el taller no haya
 * empezado: ahí ya hay trabajo hecho y se arregla desde Producción.
 */
function toggleRetapizarItem(item) {
  if (item._retapizar) {
    const prod = item._produccion
    const enCurso = prod && prod.estado !== 'cancelado'
      && (prod.estado !== 'pendiente' || prod.pasos?.some(p => ['en_proceso', 'completado'].includes(p.estado)))
    if (enCurso) {
      toast.error(`El taller ya empezó a trabajar "${item.producto_nombre}". Si fue un error, cancélalo desde Producción.`)
      return
    }
    item._retapizar = false
    item._telaSelections = {}
    return
  }
  item._retapizar = true
}

/** ¿Es un ítem de stock al que se le puede cambiar la tela? */
function sePuedeRetapizarItem(item) {
  return !!item.producto_id && !item.es_personalizado
      && !['producto_unico', 'restauracion'].includes(item._tipo_item)
}

/** La tela que tiene hoy el mueble, para mostrarla junto a la nueva. */
function telaActualItem(item) {
  return item.specs?.tela_original || item.variante_texto || ''
}

/**
 * Qué se le hace en la fábrica: cambio de tela, de color o un arreglo. Vive
 * en las specs (`trabajo`); lo marcado antes de que hubiera tipos era tela.
 * Solo el cambio de tela lleva tela nueva; los otros, que se diga qué.
 */
const TRABAJOS_FABRICA = [
  { k: 'tela',    label: 'Cambio de tela',  icono: '🧵' },
  { k: 'color',   label: 'Cambio de color', icono: '🎨',
    pregunta: '¿Qué color lleva?', ejemplo: 'Ej: lacar en nogal oscuro, patas en negro mate…' },
  { k: 'arreglo', label: 'Arreglo',         icono: '🔧',
    pregunta: '¿Qué hay que arreglarle?', ejemplo: 'Ej: cambiar pata rota, ajustar cajón, retocar rayón…' },
  // Agregarle o cambiarle algo que no está roto (cubierta de madera en vez de vidrio).
  { k: 'modificacion', label: 'Modificación', icono: '🪚',
    pregunta: '¿Qué se le agrega o se le cambia?', ejemplo: 'Ej: cubierta de madera en vez de vidrio, agregarle un cajón…' },
]
function trabajoDe(item) {
  // `trabajo` suelto es el del ítem que se está agregando, que aún no tiene specs.
  return item.specs?.trabajo || item.trabajo || 'tela'
}
function trabajoInfo(item) { return TRABAJOS_FABRICA.find(t => t.k === trabajoDe(item)) }
function esCambioTela(item) { return trabajoDe(item) === 'tela' }
function elegirTrabajoItem(item, k) {
  item.specs = { ...(item.specs ?? {}), trabajo: k }
  if (k !== 'tela') {
    delete item.specs.tela
    item._telaSelections = {}
  }
}

// Reemplazar un ítem de stock por su versión personalizada / diseño especial:
// marca el viejo para eliminar y precarga el constructor de ítem nuevo con el
// mismo producto en modo personalizado (o como diseño especial si no es de catálogo).
function reemplazarPorPersonalizado(item) {
  marcarEliminar(item)
  if (!itemsEliminar.value.includes(item.id)) return  // no se pudo (ya en producción)
  nuevoItem.value = nuevoItemVacio()
  if (item.producto_id) {
    nuevoItem.value.producto_id        = item.producto_id
    nuevoItem.value.producto_nombre    = item.producto_nombre
    nuevoItem.value.producto_categoria = item.producto_categoria
    nuevoItem.value.personalizable     = true
    nuevoItem.value.modo               = 'personalizado'
    nuevoItem.value.precio_unitario    = item.precio_unitario
  } else {
    nuevoItem.value.es_custom       = true
    nuevoItem.value.nombre_custom   = item.producto_nombre
    nuevoItem.value.categoria_custom = item.categoria_custom || ''
    nuevoItem.value.precio_unitario = item.precio_unitario
  }
  toast.success('Ítem marcado para reemplazo. Ajusta la personalización en "Agregar producto" y agrégalo.')
}

// El camino inverso, y el error más común del vendedor: no vio el producto en
// el inventario y lo mandó como "para fabricar" o personalizado cuando sí
// había en stock. Esto lo devuelve a ítem de catálogo.
//
// Marcarlo para eliminar es lo que lo saca de producción: al guardar, el
// backend le borra el registro de producción y sus pasos, así que la fábrica
// deja de verlo y nadie lo construye. Si el taller ya lo empezó, marcarEliminar
// no deja seguir — ahí ya hay trabajo hecho y esto se arregla hablando.
async function reemplazarPorStock(item) {
  marcarEliminar(item)
  if (!itemsEliminar.value.includes(item.id)) return  // ya está en producción

  nuevoItem.value = nuevoItemVacio()
  nuevoItem.value.modo     = 'stock'
  nuevoItem.value.cantidad = item.cantidad
  // Se conserva el precio pactado: el cliente ya aceptó ese valor, y esto es
  // corregir de dónde sale el mueble, no volver a negociar.
  nuevoItem.value.precio_unitario = item.precio_unitario

  if (item.producto_id) {
    nuevoItem.value.producto_id        = item.producto_id
    nuevoItem.value.producto_nombre    = item.producto_nombre
    nuevoItem.value.producto_categoria = item.producto_categoria
    // Trae el stock real y las variantes de la tienda: sin esto no se vería
    // si de verdad hay disponible, que es justo lo que hay que comprobar.
    await refrescarStockNuevo()
    toast.success('Listo: ahora sale de inventario y se quita de producción. Revisa el stock abajo y agrégalo.')
  } else {
    // Un diseño especial no tiene producto de catálogo al que volver.
    toast.success('Marcado. Busca abajo el producto del catálogo y agrégalo.')
  }
}

// ── Guardar ──────────────────────────────────────────────────────────────────
async function guardar() {
  // Si quedó un producto elegido sin presionar "Agregar", se agrega solo:
  // antes se perdía en silencio y, al estar reemplazando el único ítem de la
  // orden, el guardado fallaba con "debe conservar al menos un ítem" sin que
  // se entendiera que el reemplazo nunca se había sumado.
  if (hayNuevoSinAgregar() && !agregarNuevo()) return

  if (props.atajo) {
    if (atajoBloqueado.value) {
      toast.error('Este producto ya no se puede quitar de la orden.')
      return
    }
    if (props.atajo.accion === 'cambiar' && itemsNuevos.value.length === 0) {
      toast.error('Escoge abajo el producto que va en su lugar.')
      return
    }
  }

  if (itemsNuevos.value.some(i => (!i.producto_id && !i.nombre_custom) || i.precio_unitario === '' || i.precio_unitario == null)) {
    toast.error('Completa todos los campos de los ítems nuevos antes de guardar.')
    return
  }

  // Se avisa acá, con el porqué, en vez de dejar que el backend responda un
  // mensaje que no dice qué falta hacer.
  const quedan = items.value.filter(i => !itemsEliminar.value.includes(i.id)).length
  if (quedan === 0 && itemsNuevos.value.length === 0) {
    toast.error('Quitaste todos los ítems. Agrega el reemplazo antes de guardar.')
    return
  }
  if (pagoAnticipo.value) {
    const montoNum = parseFloat(anticipoMonto.value)
    if (!montoNum || montoNum <= 0) {
      toast.error('El monto del anticipo debe ser mayor a 0.')
      return
    }
  }
  // Sin anticipo registrado la casilla puede quedar vacía (no ha pagado);
  // si escriben algo, tiene que caber en lo que debe.
  if (!pagoAnticipo.value && puedeRegistrarAnticipo.value) {
    const montoNum = parseFloat(anticipoMonto.value) || 0
    const saldo    = Number(props.orden.saldo_pendiente ?? props.orden.valor_total ?? 0)
    if (montoNum < 0 || (saldo > 0 && montoNum > saldo + 0.01)) {
      toast.error(`El anticipo no puede superar lo que debe la orden ($${saldo.toLocaleString('es-CO')}).`)
      return
    }
  }
  // Un cambio de tela sin la tela nueva no le dice nada al taller.
  const sinTelaNueva = items.value.find(i =>
    i._retapizar && esCambioTela(i) && !itemsEliminar.value.includes(i.id)
    && !telaResumidaCampo(i, 'tela') && !(i.specs?.tela ?? '').toString().trim()
  )
  if (sinTelaNueva) {
    toast.error(`Elige la tela nueva de "${sinTelaNueva.producto_nombre}" para mandarlo a retapizar.`)
    return
  }
  // Ni un arreglo o un cambio de color sin decir qué.
  const sinQueHacer = items.value.find(i =>
    i._retapizar && !esCambioTela(i) && !itemsEliminar.value.includes(i.id)
    && !(i.specs_notas ?? '').trim()
  )
  if (sinQueHacer) {
    toast.error(`Di qué hay que hacerle a "${sinQueHacer.producto_nombre}" en la fábrica.`)
    return
  }
  if (cambiandoFirma.value && !firmaBlob.value) {
    toast.error('Falta que el cliente firme, o cancela el cambio de firma.')
    return
  }

  // La firma se dibuja en el momento y se sube recién aquí, al guardar.
  // Va sin comprimir: es un PNG con fondo transparente y pasarlo por el
  // compresor a JPEG le mete fondo negro y le come el trazo.
  if (firmaBlob.value) {
    try {
      const token = localStorage.getItem('token')
      const fd = new FormData()
      fd.append('foto', firmaBlob.value, 'firma.png')
      fd.append('folder', 'firmas')
      const res  = await fetch('/api/upload/foto', {
        method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd,
      })
      const data = await res.json()
      firmaNuevaUrl.value = data.url ?? ''
    } catch {
      toast.error('No se pudo guardar la firma.')
      return
    }
    if (!firmaNuevaUrl.value) {
      toast.error('No se pudo guardar la firma.')
      return
    }
  }

  guardando.value = true
  try {
    // La corrección del anticipo que ya estaba se arma aquí, pero se manda
    // más abajo: si la hace un vendedor y cambia el monto o el medio, va en
    // la solicitud en vez de guardarse.
    let cambioAnticipo = null
    if (pagoAnticipo.value) {
      const montoNum = parseFloat(anticipoMonto.value)
      const cambio =
        montoNum !== parseFloat(pagoAnticipo.value.monto) ||
        anticipoMetodo.value !== pagoAnticipo.value.metodo ||
        (anticipoReferencia.value || null) !== (pagoAnticipo.value.referencia || null)

      if (cambio) {
        cambioAnticipo = {
          id:         pagoAnticipo.value.id,
          monto:      montoNum,
          metodo:     anticipoMetodo.value,
          referencia: anticipoReferencia.value || null,
        }
      }
    } else if (puedeRegistrarAnticipo.value && (parseFloat(anticipoMonto.value) || 0) > 0) {
      // No tenía anticipo y ahora sí: se registra como el de una orden
      // nueva. Con tarjeta se pierde el descuento por efectivo/transferencia
      // y el servidor pide confirmarlo antes.
      const datos = {
        monto:      parseFloat(anticipoMonto.value),
        metodo:     anticipoMetodo.value,
        referencia: anticipoReferencia.value || null,
      }
      try {
        await registrarAnticipo(props.orden.id, datos)
      } catch (e) {
        const riesgo = e.response?.status === 409 ? e.response.data?.descuento_en_riesgo : null
        if (!riesgo) throw e
        const ok = await confirmar(
          `${e.response.data.message}\n\nTotal actual: $${Number(riesgo.valor_actual).toLocaleString('es-CO')} → sin descuento: $${Number(riesgo.valor_sin_descuento).toLocaleString('es-CO')}.\n\n¿Registrar el anticipo de todas formas?`
        , { titulo: '¿Se pierde el descuento?', boton: 'Seguir sin descuento', tono: 'aviso' })
        if (!ok) { guardando.value = false; return }
        await registrarAnticipo(props.orden.id, { ...datos, aceptar_perdida_descuento: true })
      }
    }

    const payload = {
      notas:           notas.value,
      canal:           canal.value,
      direccion_envio: direccionEnvio.value || null,
      ciudad_envio:    ciudadEnvio.value    || null,
      // Con la orden ya entregada esto no viaja: no es que el servidor lo
      // ignore, es que lo rechaza entero, así que mandarlo sin querer dejaría
      // sin guardar también la foto que sí se venía a cambiar.
      ...(props.soloPapeles ? {} : {
        anticipo_pct:    anticipoPct.value !== '' && anticipoPct.value !== null ? Number(anticipoPct.value) : undefined,
      }),
      ...(puedeTocarPrecio.value ? {
        descuento_total: Number(descuentoTotalEdit.value) || 0,
        descuento_condicionado_monto: Number(descCondEdit.value) || 0,
        costo_envio: costoEnvioEdit.value,
      } : {}),
      fecha_sugerida_vendedor: fechaSugeridaVendedor.value || null,
      // null explícito para poder QUITAR una foto, no solo reemplazarla
      ...(facturaFotoUrl.value !== (props.orden.factura_foto_url ?? '')
          ? { factura_foto_url: facturaFotoUrl.value || null } : {}),
      ...(anexoFotoUrl.value !== (props.orden.anexo_foto_url ?? '')
          ? { anexo_foto_url: anexoFotoUrl.value || null } : {}),
      ...(firmaNuevaUrl.value ? { firma_url: firmaNuevaUrl.value } : {}),
      items: items.value
        .filter(item => !itemsEliminar.value.includes(item.id))
        .map(item => {
          // De una orden entregada sólo viaja lo que describe la pieza: las
          // specs y los bocetos que ve el taller. El precio y la cantidad ya
          // están cobrados.
          const out = props.soloPapeles
            // El supervisor corrige el precio; nada más de la pieza.
            ? (corrigePrecios.value ? { id: item.id, precio_unitario: precioEfectivo(item), ...descuentoParaEnviar(item) } : { id: item.id })
            : {
                id:               item.id,
                precio_unitario:  precioEfectivo(item),
                ...descuentoParaEnviar(item),
                fecha_entrega_prom: item.fecha_entrega_prom || null,
                es_regalo:        !!item._regalo,
              }
          // Marcar o quitar el cambio de tela: solo si cambió, y nunca en
          // una orden que ya salió (el servidor lo rechaza como si fuera
          // plata: mandar al taller lo que ya se entregó no tiene sentido).
          if (! props.soloPapeles && sePuedeRetapizarItem(item) && item._retapizar !== item._retapizarOriginal) {
            out.retapizar = item._retapizar
          }

          // Specs y bocetos: lo que ve el taller. Del retapizado también,
          // aunque por inventario sea un ítem de stock.
          if (item.es_personalizado || item._retapizar) {
            const s = { ...item.specs }
            // Un arreglo o cambio de color no lleva tela nueva.
            if (!item._retapizar || esCambioTela(item)) {
              for (const key of Object.keys(item._telaSelections ?? {})) {
                const tela = telaResumidaCampo(item, key)
                if (tela) s[key] = tela
              }
            }
            if (item.specs_notas) s.notas = item.specs_notas
            out.specs_personalizacion = s

            // Solo si de verdad cambiaron: mandarlos siempre ensuciaría el
            // historial de ediciones con un "bocetos" en cada guardado.
            const antes = item._bocetosOriginales ?? []
            const ahora = item.boceto_urls ?? []
            if (JSON.stringify(antes) !== JSON.stringify(ahora)) {
              out.boceto_urls = ahora
            }
          }
          // Cantidad y producto: lo de stock, retapizado incluido — sigue
          // siendo el sofá apartado en la tienda.
          if (! item.es_personalizado && ! props.soloPapeles) {
            out.cantidad    = parseInt(item.cantidad)
            out.producto_id = item.producto_id
          }
          return out
        }),
      items_eliminar: (! props.soloPapeles && itemsEliminar.value.length) ? itemsEliminar.value : undefined,
      items_nuevos: (! props.soloPapeles && itemsNuevos.value.length)
        ? itemsNuevos.value.map(i => ({
            producto_id:      i.producto_id ?? undefined,
            variante_id:      i.variante_id ?? undefined,
            // La variante elegida, igual que al crear la orden: agregando un
            // ítem desde aquí se perdía qué medida o qué tela era.
            combo_config_id:  i.combo_config_id ?? undefined,
            variante_detalle: i.variante_label || undefined,
            nombre_custom:    i.nombre_custom ?? undefined,
            categoria_custom: i.categoria_custom ?? undefined,
            tienda_origen_id: i.tienda_origen_id ?? undefined,
            // En piezas si va en juego (cantidad, precio y venta_juego).
            ...lineaNuevaParaEnviar(i),
            // En la misma unidad que el precio (piezas si va en juego).
            descuento_unitario: i._descuento > 0
              ? (i._piezas_por_juego && i._por_juego ? Math.round(i._descuento / i._piezas_por_juego * 100) / 100 : i._descuento)
              : undefined,
            descuento_pct:    i._descuento > 0 && i._descuento_pct ? i._descuento_pct : undefined,
            es_personalizado: i.es_personalizado || undefined,
            fabricar_pedido:  i.fabricar_pedido || undefined,
            es_restauracion:  i.es_restauracion || undefined,
            producto_unico:   i.producto_unico || undefined,
            retapizar:        i.retapizar || undefined,
            tela_por_definir: i.tela_por_definir || undefined,
            es_regalo:        i._regalo || undefined,
            // Con qué promoción salió el precio (ya va rebajado arriba).
            promocion_id:     i.promocion_id || undefined,
            fecha_entrega_prom: i.fecha_entrega_prom || undefined,
            specs_personalizacion: i.specs_personalizacion ?? undefined,
            ficha_especial:   i.ficha_especial || undefined,
            boceto_urls:      i.boceto_urls?.length ? i.boceto_urls : undefined,
          }))
        : undefined,
    }

    if (esSupervisor.value) {
      if (vendedorId.value !== (props.orden.vendedor_id ?? null)) payload.vendedor_id = vendedorId.value
      if (tiendaId.value !== (props.orden.tienda_id ?? null)) payload.tienda_id = tiendaId.value
      if (covendedorId.value !== (props.orden.covendedor_id ?? null)) payload.covendedor_id = covendedorId.value
      if (esCompartida.value !== !!props.orden.es_compartida) payload.es_compartida = esCompartida.value
    }

    if ((esSupervisor.value || puedeEditarAbonoTienda.value)
        && (tiendaAbonadaId.value ?? null) !== (props.orden.tienda_abonada_id ?? null)) {
      payload.tienda_abonada_id = tiendaAbonadaId.value || null
    }

    if (puedeTocarIva.value && fv2SinIva.value !== !!props.orden.sin_descontar_iva) {
      payload.sin_descontar_iva = fv2SinIva.value
    }

    // Vendedor: ¿algo de esto es dinero? El servidor lo compara con lo
    // guardado (la pantalla manda el precio y la cantidad aunque no se toquen).
    if (necesitaAprobacion.value) {
      const pedido = { cambios_orden: payload, ...(cambioAnticipo ? { pago: cambioAnticipo } : {}) }
      const { data: rev } = await revisarCambiosDePlata(props.orden.id, pedido)
      if (rev.cambios?.length) {
        // Lo que no es dinero se guarda ya; lo de dinero va a la solicitud.
        // En el atajo no hay nada más que guardar: solo el producto.
        if (!props.atajo) await editarOrden(props.orden.id, sinDinero(payload))
        solicitud.value = { cambios: rev.cambios, pedido }
        return
      }
    }

    // Si el anticipo cambió, se corrige primero para que la orden quede
    // con los pagos ya actualizados al recargarse.
    if (cambioAnticipo) {
      const { id, ...datos } = cambioAnticipo
      try {
        await editarPago(id, datos)
      } catch (e) {
        // Pasarlo a tarjeta quita el descuento por efectivo: se confirma antes.
        const riesgo = e.response?.status === 409 ? e.response.data?.descuento_en_riesgo : null
        if (!riesgo) throw e
        const ok = await confirmar(
          `${e.response.data.message}\n\nTotal actual: $${Number(riesgo.valor_actual).toLocaleString('es-CO')} → sin descuento: $${Number(riesgo.valor_sin_descuento).toLocaleString('es-CO')}.\n\n¿Corregir el anticipo de todas formas?`
        , { titulo: '¿Se pierde el descuento?', boton: 'Seguir sin descuento', tono: 'aviso' })
        if (!ok) return
        await editarPago(id, { ...datos, aceptar_perdida_descuento: true })
      }
    }

    const { data } = await editarOrden(props.orden.id, payload)
    toast.success('Orden actualizada correctamente.')
    if (data?.aviso_comisiones) toast.error(data.aviso_comisiones, 10000)
    emit('guardado', data)
    emit('close')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al guardar los cambios.')
  } finally {
    guardando.value = false
  }
}

// La solicitud salió: la orden se recarga (con lo demás ya guardado) y se cierra.
function solicitudEnviada() {
  solicitud.value = null
  emit('guardado', null)
  emit('close')
}
</script>

<template>
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="show" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center" @click.self="emit('close')">
        <div class="absolute inset-0 bg-black/50" @click="emit('close')" />

        <div class="relative w-full sm:max-w-lg max-h-[90vh] overflow-y-auto bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl flex flex-col">
          <!-- Header -->
          <div class="sticky top-0 bg-white z-10 flex items-center justify-between px-5 py-4 border-b border-gray-100">
            <div>
              <h3 class="font-bold text-gray-900">{{ tituloModal }}</h3>
              <p class="text-xs text-gray-500 mt-0.5">
                {{ atajo ? `Orden ${orden.referencia ?? `#${orden.numero_orden ?? orden.id}`} · queda registrado con tu nombre` : 'Los cambios quedan registrados con tu nombre' }}
              </p>
            </div>
            <button @click="emit('close')" class="p-1.5 rounded-lg hover:bg-gray-100 transition-colors">
              <XMarkIcon class="w-5 h-5 text-gray-500" />
            </button>
          </div>

          <div class="p-5 space-y-5 overflow-y-auto">
            <!-- Vendedor: se dice desde el principio, no al guardar. -->
            <div v-if="necesitaAprobacion && !soloPapeles" class="flex items-start gap-2 bg-sky-50 border border-sky-200 rounded-xl px-3 py-2.5">
              <ExclamationTriangleIcon class="w-4 h-4 text-sky-600 flex-shrink-0 mt-0.5" />
              <p class="text-xs text-sky-900 leading-snug">
                <template v-if="atajo">
                  <span class="font-semibold">Esto lo aprueba un supervisor.</span>
                  Al continuar escoges a quién se lo mandas, con el motivo y una foto de soporte.
                  Hasta que lo apruebe, la orden sigue como está.
                </template>
                <template v-else>
                  <span class="font-semibold">Los cambios de dinero necesitan aprobación.</span>
                  Precios, cantidades, productos, descuentos y abonos se envían a un supervisor con el
                  motivo y una foto de soporte. Lo demás se guarda de una.
                </template>
              </p>
            </div>

            <!-- Por qué esta orden se edita a medias -->
            <div v-if="soloPapeles" class="flex items-start gap-2 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2.5">
              <ExclamationTriangleIcon class="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" />
              <div class="min-w-0">
                <p class="text-xs font-semibold text-amber-800">Esta orden ya salió</p>
                <p v-if="corrigePrecios" class="text-xs text-amber-700 mt-0.5 leading-snug">
                  Como supervisor puedes corregir los precios y los descuentos: el total,
                  el saldo y las bonificaciones que aún no se han pagado se ponen al día solos,
                  y queda en el historial. La cantidad y los productos no, porque ya
                  descontaron bodega. Para cambiar un producto entregado hay un botón
                  aparte en el detalle de la orden.
                </p>
                <p v-else class="text-xs text-amber-700 mt-0.5 leading-snug">
                  Se pueden corregir las fotos, las notas, la dirección y lo que describe
                  cada pieza. El precio, la cantidad y los productos no: eso ya se cobró y
                  ya descontó bodega. Para cambiar un producto entregado hay un botón
                  aparte en el detalle de la orden.
                </p>
              </div>
            </div>

            <!-- Atajo: qué se va a hacer con el producto -->
            <div v-if="atajo && atajoBloqueado" class="flex items-start gap-2 bg-red-50 border border-red-200 rounded-xl px-3 py-2.5">
              <ExclamationTriangleIcon class="w-4 h-4 text-red-500 flex-shrink-0 mt-0.5" />
              <p class="text-xs text-red-800 leading-snug">
                El taller ya empezó este producto, así que no se puede quitar de la orden.
                Si fue un error, primero hay que cancelarlo en Producción.
              </p>
            </div>
            <p v-else-if="atajo" class="text-xs text-gray-500 bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 leading-snug">
              {{ atajo.accion === 'quitar'
                ? 'Este producto sale de la orden y deja de cobrarse. Si era de inventario, se suelta lo apartado.'
                : 'Este producto sale de la orden y entra el que escojas abajo, con su precio. El total se recalcula.' }}
            </p>

            <!-- Orden -->
            <div v-if="!atajo" class="space-y-3">
              <p class="text-xs font-semibold text-gray-500 uppercase">Información general</p>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Canal de venta</label>
                <select
                  v-model="canal"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option value="" disabled>Seleccionar...</option>
                  <option value="fisica">Física</option>
                  <option value="whatsapp">WhatsApp</option>
                  <option value="instagram">Instagram</option>
                  <option value="facebook">Facebook</option>
                  <option value="pagina">Página web</option>
                  <option value="red_social">Red social</option>
                  <option value="otro">Otro</option>
                </select>
              </div>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Fecha prometida al cliente</label>
                <input
                  :value="fechaSugeridaVendedor"
                  @change="cambiarFechaPrometida"
                  type="date"
                  :min="hoyMin"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
                <AvisoDiaCerrado :fecha="fechaSugeridaVendedor" que="La entrega" @usar="f => cambiarFechaPrometida({ target: { value: f } })" />
                <p class="text-[11px] text-gray-500 mt-1">
                  Lo que se le dijo al cliente. Los ítems que tenían la fecha anterior pasan a esta; los que tienen otra fecha se quedan con la suya.
                </p>
              </div>
              <!-- Fotos de la orden -->
              <p class="text-xs font-semibold text-gray-500 uppercase pt-1">Comprobante, anexo y firma</p>
              <p class="text-[11px] text-gray-500 -mt-1.5">
                Se pueden cambiar todas. Toca la foto para verla en grande.
              </p>
              <div class="grid grid-cols-2 gap-3">
                <div v-for="f in [
                    { k: 'factura', url: facturaFotoUrl, label: 'Foto de la factura' },
                    { k: 'anexo',   url: anexoFotoUrl,   label: 'Foto anexa' },
                  ]" :key="f.k">
                  <label class="block text-xs font-medium text-gray-600 mb-1">{{ f.label }}</label>

                  <div v-if="f.url" class="relative">
                    <TarjetaPdf v-if="esUrlDePdf(f.url)" :href="f.url" :nombre="f.label" compacta class="!h-24" />
                    <a v-else :href="f.url" target="_blank" rel="noopener">
                      <img :src="cloudinaryOpt(f.url, 400)" class="w-full h-24 object-cover rounded-lg border border-gray-200" />
                    </a>
                    <button
                      type="button"
                      @click="f.k === 'factura' ? facturaFotoUrl = '' : anexoFotoUrl = ''"
                      class="absolute -top-1.5 -right-1.5 bg-white rounded-full shadow p-0.5 text-red-500 hover:text-red-700"
                      title="Quitar"
                    >
                      <XMarkIcon class="w-3.5 h-3.5" />
                    </button>
                    <!-- Botón de verdad, no un enlace de 11px: en el móvil el
                         anterior era casi imposible de acertar y parecía que no
                         se podía cambiar. -->
                    <label class="mt-1.5 flex items-center justify-center gap-1.5 py-2 rounded-lg border border-blue-200 bg-blue-50 text-xs font-semibold text-blue-700 cursor-pointer hover:bg-blue-100 transition-colors">
                      <PhotoIcon class="w-4 h-4" /> Cambiar foto o PDF
                      <input type="file" accept="image/*,application/pdf" class="hidden" @change="onFotoOrden($event, f.k)" />
                    </label>
                  </div>

                  <label
                    v-else
                    class="h-24 flex flex-col items-center justify-center gap-1 border-2 border-dashed border-gray-300 rounded-lg text-gray-400 cursor-pointer hover:border-blue-400 hover:text-blue-500 transition-colors"
                  >
                    <PhotoIcon class="w-5 h-5" />
                    <span class="text-[11px] font-semibold">Subir foto o PDF</span>
                    <input type="file" accept="image/*,application/pdf" class="hidden" @change="onFotoOrden($event, f.k)" />
                  </label>

                  <p v-if="subiendoOrden === f.k" class="text-[11px] text-gray-400 mt-1 flex items-center gap-1.5">
                    <IconoS class="w-3 h-3" /> Subiendo...
                  </p>
                </div>
              </div>

              <!-- Firma del cliente -->
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Firma del cliente</label>

                <template v-if="!cambiandoFirma">
                  <div v-if="props.orden.firma_url" class="flex items-center gap-3">
                    <a :href="props.orden.firma_url" target="_blank" rel="noopener" class="flex-shrink-0">
                      <img
                        :src="cloudinaryOpt(props.orden.firma_url, 300)"
                        class="h-16 w-32 object-contain rounded-lg border border-gray-200 bg-white"
                      />
                    </a>
                    <button
                      type="button"
                      @click="abrirCambioFirma"
                      class="flex items-center gap-1.5 px-3 py-2 rounded-lg border border-blue-200 bg-blue-50 text-xs font-semibold text-blue-700 hover:bg-blue-100 transition-colors"
                    ><PencilSquareIcon class="w-4 h-4" /> Volver a firmar</button>
                  </div>
                  <div v-else class="flex items-center gap-3">
                    <p class="text-xs text-amber-600">Esta orden no tiene firma.</p>
                    <button
                      type="button"
                      @click="abrirCambioFirma"
                      class="text-xs font-semibold text-blue-600 hover:underline"
                    >Tomar firma</button>
                  </div>
                </template>

                <div v-else class="space-y-2">
                  <p class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1.5">
                    La firma es la constancia de que el cliente aceptó la orden.
                    Debe firmar él, no se puede dejar en blanco, y el cambio queda
                    registrado con tu nombre.
                  </p>
                  <FirmaCanvas v-model="firmaBlob" />
                  <button
                    type="button"
                    @click="cancelarCambioFirma"
                    class="text-xs text-gray-500 hover:underline"
                  >Cancelar y dejar la firma anterior</button>
                </div>
              </div>

              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Notas</label>
                <textarea
                  v-model="notas"
                  rows="2"
                  placeholder="Notas internas de la orden..."
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
                />
              </div>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Dirección de envío</label>
                <input
                  v-model="direccionEnvio"
                  type="text"
                  placeholder="Calle, número, barrio..."
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Ciudad de envío</label>
                <input
                  v-model="ciudadEnvio"
                  type="text"
                  placeholder="Ciudad..."
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">% de anticipo sugerido</label>
                <input
                  v-model="anticipoPct"
                  type="number"
                  min="1"
                  max="100"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
                <!-- Es un porcentaje: la plata del anticipo va en el bloque de abajo. -->
                <p class="text-[11px] text-gray-400 mt-1">Porcentaje, no plata. El anticipo en pesos se registra abajo.</p>
              </div>
            </div>

            <!-- Anticipo: corregir el que hay, o registrar el que falta -->
            <div v-if="!atajo && ((pagoAnticipo && !soloPapeles) || puedeRegistrarAnticipo)" class="space-y-3 border border-amber-200 bg-amber-50 rounded-xl p-4">
              <p class="text-xs font-semibold text-amber-700 uppercase">
                Anticipo<span v-if="!pagoAnticipo" class="font-normal normal-case text-amber-600"> — sin registrar</span>
              </p>
              <p v-if="!pagoAnticipo" class="text-[11px] text-amber-700">
                Esta orden no tiene anticipo. Si el cliente ya dio plata, escribe cuánto y con qué pagó; queda como el anticipo de la orden.
                Si no ha pagado nada, déjalo en blanco.
              </p>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-medium text-gray-600 mb-1">Monto</label>
                  <InputPesos
                    v-model="anticipoMonto"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
                </div>
                <div>
                  <label class="block text-xs font-medium text-gray-600 mb-1">Método</label>
                  <select
                    v-model="anticipoMetodo"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  >
                    <option value="efectivo">Efectivo</option>
                    <option value="transferencia">Transferencia</option>
                    <option value="tarjeta">Tarjeta</option>
                    <option value="addi">Addi</option>
                    <option value="otro">Otro</option>
                  </select>
                </div>
              </div>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Referencia</label>
                <input
                  v-model="anticipoReferencia"
                  type="text"
                  placeholder="N.° de referencia o comprobante..."
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>
              <p class="text-[11px] text-amber-700">
                {{ pagoAnticipo
                  ? 'Corrige aquí si el anticipo se registró mal. El cambio queda en el historial de la orden.'
                  : 'Queda en el historial de la orden y le avisa a facturación, igual que cualquier pago.' }}
              </p>
            </div>

            <!-- FV2 sin restar el IVA (solo super admin). También con la
                 orden entregada: el olvido se nota al liquidar el mes. -->
            <div v-if="!atajo && puedeTocarIva" class="space-y-2 border border-amber-200 bg-amber-50 rounded-xl p-4">
              <p class="text-xs font-semibold text-amber-800 uppercase">FV2 · IVA en la bonificación</p>
              <label class="flex items-start gap-2 cursor-pointer">
                <input type="checkbox" v-model="fv2SinIva" class="mt-0.5 w-4 h-4 accent-amber-600" />
                <span class="text-sm text-gray-800">No restar el IVA a esta FV2</span>
              </label>
              <p class="text-[11px] text-amber-800">
                La bonificación del 5 % de quien la vendió se saca sobre el valor completo (sin ÷ 1,19).
                Solo cambia en independientes y tiendas sin meta: en una tienda con meta la venta entra al pool igual.
                Finanzas la cuenta como venta sin IVA. Lo ya pagado no se mueve, salvo al independiente,
                al que la diferencia le sale en el próximo pago.
              </p>
            </div>

            <!-- Reasignación (solo supervisor). También con la orden ya
                 entregada: el error de a quién le toca la bonificación se nota
                 casi siempre al liquidar el mes. Ahí la tienda no se cambia,
                 porque de ella salió lo apartado en bodega. -->
            <div v-if="!atajo && esSupervisor" class="space-y-3 border border-blue-200 bg-blue-50 rounded-xl p-4">
              <p class="text-xs font-semibold text-blue-700 uppercase">Reasignar</p>
              <p class="text-[11px] text-blue-700">
                {{ soloPapeles
                  ? 'Rehace las bonificaciones de esta orden en el mes en que se vendió. Si alguna ya se pagó, no se deja cambiar.'
                  : 'Cambiar el vendedor o la tienda afecta el cálculo de bonificaciones de esta orden.' }}
              </p>
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">Vendedor</label>
                <select
                  v-model.number="vendedorId"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option v-for="v in opcionesVendedor" :key="v.id" :value="v.id">{{ v.nombre }}</option>
                </select>
                <p v-if="tiendaQueToma" class="text-[11px] text-blue-700 mt-1">
                  Al guardar, la orden pasa a {{ tiendaQueToma.tienda }}, la tienda de {{ tiendaQueToma.nombre }}.
                  Lo apartado sigue saliendo de donde está.
                </p>
              </div>
              <div v-if="!soloPapeles">
                <label class="block text-xs font-medium text-gray-600 mb-1">Tienda</label>
                <select
                  v-model.number="tiendaId"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option v-for="t in tiendasLista" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                </select>
              </div>
              <label class="flex items-center gap-2 text-xs text-gray-600">
                <input type="checkbox" v-model="esCompartida" />
                Venta compartida
              </label>

              <!-- Media venta para otra tienda (50/50). Desde el 2026-11-12 la
                   comparte cualquiera, no solo un independiente. Con otro
                   asesor o con una tienda, no las dos. -->
              <div>
                <label class="block text-xs font-medium text-gray-600 mb-1">
                  Venta compartida con otra tienda
                </label>
                <select
                  v-model.number="tiendaAbonadaId"
                  :disabled="esCompartida"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:bg-gray-100 disabled:text-gray-400"
                >
                  <option :value="null">Sin compartir — la venta entera es del vendedor</option>
                  <option v-for="t in tiendasAbonables" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                </select>
              </div>
              <div v-if="esCompartida">
                <label class="block text-xs font-medium text-gray-600 mb-1">Co-vendedor</label>
                <select
                  v-model.number="covendedorId"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option :value="null">Sin co-vendedor</option>
                  <option v-for="v in opcionesCovendedor" :key="v.id" :value="v.id">{{ v.nombre }}{{ v.ayuda_en_ventas ? ' · ayuda en ventas' : '' }}</option>
                </select>
                <p v-if="opcionesCovendedor.find(v => v.id === covendedorId)?.ayuda_en_ventas" class="text-[11px] text-gray-500 mt-1">
                  No es de una tienda: cobra su bonificación sobre su mitad y esa mitad no suma a ninguna meta.
                </p>
              </div>
            </div>

            <!-- Compartir la venta con un almacén: el propio vendedor
                 independiente, si se le olvidó al crear la orden -->
            <div v-if="!atajo && puedeEditarAbonoTienda" class="space-y-2 border border-emerald-200 bg-emerald-50 rounded-xl p-4">
              <p class="text-xs font-semibold text-emerald-700 uppercase">Venta compartida con un almacén</p>
              <p class="text-[11px] text-emerald-700">
                Si un almacén te pasó el contacto, la mitad de la venta se le abona a esa tienda para su meta.
                Cambiar esto recalcula la bonificación de la orden.
              </p>
              <select
                v-model.number="tiendaAbonadaId"
                :disabled="esCompartida"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:bg-gray-100 disabled:text-gray-400"
              >
                <option :value="null">Sin compartir — la venta entera es tuya</option>
                <option v-for="t in tiendasAbonables" :key="t.id" :value="t.id">{{ t.nombre }}</option>
              </select>
              <p v-if="esCompartida" class="text-[11px] text-amber-700">
                Esta orden ya está compartida con otro asesor: no se puede además abonar a un almacén.
              </p>
            </div>

            <!-- Ítems -->
            <div
              v-for="item in itemsVisibles"
              :key="item.id"
              :class="['border rounded-xl p-4 space-y-3 transition-all', itemsEliminar.includes(item.id) ? 'border-red-300 bg-red-50 opacity-60' : 'border-gray-200']"
            >
              <div class="flex items-center gap-2">
                <SparklesIcon v-if="item.es_personalizado" class="w-4 h-4 text-purple-500 flex-shrink-0" />
                <p class="font-medium text-sm text-gray-800 truncate flex-1">
                  {{ item.producto_nombre }}
                  <span v-if="item._retapizar" class="ml-1 text-[10px] font-semibold px-1.5 py-0.5 rounded-full bg-orange-100 text-orange-700">{{ trabajoInfo(item).icono }} {{ trabajoInfo(item).label }}</span>
                </p>
                <!-- Botón quitar ítem -->
                <button
                  v-if="!itemsEliminar.includes(item.id) && !soloPapeles && !atajo"
                  type="button"
                  @click="marcarEliminar(item)"
                  class="p-1.5 rounded-lg text-gray-400 hover:text-red-600 hover:bg-red-50 transition-colors flex-shrink-0"
                  title="Quitar ítem de la orden"
                >
                  <TrashIcon class="w-4 h-4" />
                </button>
                <button
                  v-else-if="!atajo"
                  type="button"
                  @click="desmarcarEliminar(item.id)"
                  class="text-xs text-red-600 font-semibold hover:underline flex-shrink-0"
                >
                  Deshacer
                </button>
              </div>
              <!-- Aviso si marcado para eliminar -->
              <p v-if="itemsEliminar.includes(item.id)" class="text-xs text-red-600 font-medium">
                {{ atajo?.accion === 'cambiar' ? 'Sale de la orden: lo reemplaza el que escojas abajo' : 'Este ítem se eliminará al guardar' }}
              </p>

              <!-- Campos de edición (ocultos si marcado para eliminar) -->
              <template v-if="!itemsEliminar.includes(item.id)">

              <!-- Se dejó "consultar costo" activado y la orden quedó esperando -->
              <div
                v-if="item._esperaCosto"
                class="rounded-lg p-2.5 text-xs border"
                :class="Number(item.precio_unitario) > 0
                  ? 'bg-green-50 border-green-200 text-green-800'
                  : 'bg-amber-50 border-amber-200 text-amber-800'"
              >
                <template v-if="Number(item.precio_unitario) > 0">
                  <p class="font-semibold">Ya no hay que consultarlo</p>
                  <p class="mt-0.5">
                    Al guardar se le quita de la lista al supervisor.
                  </p>
                </template>
                <template v-else>
                  <p class="font-semibold">Esperando el costo del supervisor</p>
                  <p class="mt-0.5">
                    Si ya sabes cuánto vale, escríbelo aquí abajo y la orden sigue
                    su curso sin esperar.
                  </p>
                </template>
              </div>

              <!-- Precio + fecha -->
              <div v-if="puedeTocarPrecio" class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-medium text-gray-600 mb-1">Precio unitario</label>
                  <InputPesos
                    v-model="item.precio_unitario"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
                </div>
                <div v-if="!soloPapeles">
                  <label class="block text-xs font-medium text-gray-600 mb-1">Fecha entrega</label>
                  <input
                    v-if="auth.usuario?.rol === 'supervisor'"
                    v-model="item.fecha_entrega_prom"
                    type="date"
                    :min="hoyMin"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                  <AvisoDiaCerrado v-if="auth.usuario?.rol === 'supervisor'" :fecha="item.fecha_entrega_prom" que="La entrega" @usar="f => item.fecha_entrega_prom = f" />
                  <p v-else class="text-sm text-gray-800 py-2">
                    {{ item.fecha_entrega_prom || '—' }}
                  </p>
                </div>
              </div>

              <!-- Obsequiar este ítem. Queda en $0 pero se entrega igual, así
                   que sigue descontando del inventario. -->
              <label v-if="!soloPapeles" class="flex items-center gap-2 cursor-pointer select-none">
                <button
                  type="button"
                  @click="toggleRegaloItem(item)"
                  :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', item._regalo ? 'bg-pink-500' : 'bg-gray-300']"
                >
                  <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', item._regalo ? 'translate-x-5' : 'translate-x-0.5']" />
                </button>
                <span class="text-sm text-gray-600 flex items-center gap-1">
                  <GiftIcon class="w-4 h-4 text-pink-500" /> Obsequiar
                </span>
                <span v-if="item._regalo" class="text-xs font-semibold text-pink-700 bg-pink-50 border border-pink-200 rounded-full px-2 py-0.5">
                  $0 · se entrega igual
                </span>
              </label>

              <!-- Descuento — en pesos o en %. No aplica a un obsequio. -->
              <div v-if="!item._regalo && puedeTocarPrecio" class="flex items-center gap-2 flex-wrap">
                <label class="text-xs text-gray-500 flex-shrink-0">Descuento c/u</label>

                <div class="flex items-center gap-1">
                  <button
                    v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
                    :key="'im' + m.v" type="button"
                    @click="item._descuento_modo = m.v"
                    :class="['w-7 h-7 rounded-lg text-xs font-bold border transition-colors',
                      (item._descuento_modo ?? 'monto') === m.v
                        ? 'bg-gray-700 text-white border-gray-700'
                        : 'bg-white text-gray-500 border-gray-300']"
                  >{{ m.t }}</button>
                </div>

                <InputPesos
                  v-if="(item._descuento_modo ?? 'monto') !== 'pct'"
                  v-model="item._descuento_valor"
                  placeholder="0"
                  class="w-24 rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
                <input
                  v-else
                  v-model.number="item._descuento_valor"
                  type="number"
                  min="0"
                  :max="(item._descuento_modo ?? 'monto') === 'pct' ? 99 : item.precio_unitario"
                  step="1"
                  placeholder="0"
                  class="w-24 rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500"
                />

                <!-- En cuánto estaba y en cuánto queda: lo justo para confirmar
                     que el descuento entró bien -->
                <div
                  v-if="descuentoItemMonto(item) > 0"
                  class="text-xs bg-green-50 px-2 py-1 rounded-lg flex items-baseline gap-1.5 flex-shrink-0"
                >
                  <span class="text-gray-400 line-through">${{ pesos(item.precio_unitario) }}</span>
                  <span class="text-gray-400">→</span>
                  <span class="text-green-700 font-bold">${{ pesos(precioEfectivo(item)) }}</span>
                </div>
              </div>

              <!-- No personalizado: producto + cantidad -->
              <template v-if="!item.es_personalizado && !soloPapeles">
                <div>
                  <label class="block text-xs font-medium text-gray-600 mb-1">Cantidad</label>
                  <input
                    v-model="item.cantidad"
                    type="number"
                    min="1"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                </div>

                <!-- Búsqueda de producto -->
                <div class="relative">
                  <label class="block text-xs font-medium text-gray-600 mb-1">Producto</label>
                  <div class="flex gap-2">
                    <div class="flex-1 relative">
                      <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none" />
                      <input
                        :value="query[item.id] ?? ''"
                        @input="onBuscarProducto(item.id, $event.target.value)"
                        type="text"
                        placeholder="Buscar producto..."
                        class="w-full pl-9 pr-3 py-2 rounded-lg border border-gray-300 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                      />
                    </div>
                  </div>
                  <p class="text-xs text-gray-500 mt-1">
                    Actual: <span class="font-medium text-gray-700">{{ item.producto_nombre }}</span>
                  </p>
                  <!-- Resultados -->
                  <div
                    v-if="resultados[item.id]?.length"
                    class="absolute z-20 top-full left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-lg max-h-48 overflow-y-auto"
                  >
                    <button
                      v-for="prod in resultados[item.id]"
                      :key="prod.id"
                      @mousedown.prevent="seleccionarProducto(item, prod)"
                      class="w-full text-left px-4 py-2.5 hover:bg-blue-50 transition-colors border-b border-gray-50 last:border-0"
                    >
                      <p class="text-sm font-medium text-gray-800">{{ prod.nombre }}</p>
                      <p class="text-xs text-gray-400">{{ prod.categoria }}</p>
                    </button>
                  </div>
                  <p v-if="buscando[item.id]" class="text-xs text-gray-400 mt-1">Buscando...</p>
                </div>

                <!-- Cambiarle la tela en la fábrica. El sofá sigue apartado en
                     la tienda; lo que cambia es que antes de entregarlo pasa
                     por el taller. Es lo que se hace cuando el cliente ya lo
                     compró y se arrepintió del color. -->
                <label
                  v-if="sePuedeRetapizarItem(item)"
                  :class="['flex items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs cursor-pointer select-none border',
                    item._retapizar ? 'bg-orange-50 border-orange-300 text-orange-800' : 'bg-gray-50 border-gray-200 text-gray-600']"
                >
                  <input type="checkbox" :checked="item._retapizar" @change="toggleRetapizarItem(item)" class="rounded border-gray-300 text-orange-600 focus:ring-orange-500" />
                  <span class="font-medium">🏭 Llevar a fábrica antes de entregar</span>
                  <span class="text-gray-400">— sigue apartado y entra a producción</span>
                </label>

                <!-- Reemplazar por personalizado / diseño especial. No sobre
                     el que se retapiza: ese ya tiene su camino al taller. -->
                <button
                  v-if="!item._retapizar"
                  type="button"
                  @click="reemplazarPorPersonalizado(item)"
                  class="w-full text-xs text-purple-600 font-medium flex items-center justify-center gap-1 py-1.5 border border-purple-200 rounded-lg hover:bg-purple-50"
                >
                  <SparklesIcon class="w-3.5 h-3.5" /> Reemplazar por personalizado
                </button>
              </template>

              <!-- Cambio de tela: qué tela tiene y cuál le va. Es lo único que
                   el taller necesita de un mueble que ya existe; medidas y
                   acabados son los que tiene. -->
              <div v-if="item._retapizar" class="grid grid-cols-2 sm:grid-cols-4 gap-1.5">
                <button
                  v-for="t in TRABAJOS_FABRICA" :key="t.k" type="button"
                  @click="elegirTrabajoItem(item, t.k)"
                  :class="['rounded-lg border px-2 py-1.5 text-xs font-semibold transition-colors',
                    trabajoDe(item) === t.k
                      ? 'bg-orange-600 border-orange-600 text-white'
                      : 'bg-white border-gray-200 text-gray-600 hover:border-orange-300']"
                >{{ t.icono }} {{ t.label }}</button>
              </div>

              <!-- Cambio de color o arreglo: no hay tela nueva, hay que decir qué. -->
              <div v-if="item._retapizar && !esCambioTela(item)" class="bg-orange-50 border border-orange-200 rounded-xl p-3 space-y-2">
                <p class="text-xs font-semibold text-orange-800">
                  {{ trabajoInfo(item).pregunta }}
                  <span class="text-red-500">*</span>
                </p>
                <textarea
                  v-model="item.specs_notas"
                  rows="2"
                  :placeholder="trabajoInfo(item).ejemplo"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-orange-400 resize-none"
                />
              </div>

              <div v-if="item._retapizar && esCambioTela(item)" class="bg-orange-50 border border-orange-200 rounded-xl p-3 space-y-2">
                <div>
                  <p class="text-xs font-semibold text-orange-800">Tela nueva <span class="text-red-500">*</span></p>
                  <p class="text-xs text-gray-500 mt-0.5">
                    Tela actual: <span class="font-medium text-gray-700">{{ telaActualItem(item) || 'sin especificar' }}</span>
                  </p>
                </div>
                <TelaPicker
                  :seleccion="getTelaSelection(item, 'tela')"
                  :actual="item.specs.tela || ''"
                  etiqueta="Tela"
                  :producto-id="item.producto_id"
                  :cantidad="item.cantidad"
                />
                <p v-if="!telaResumidaCampo(item, 'tela') && !item.specs.tela" class="text-xs text-orange-600 italic">
                  Selecciona la tela para que producción sepa cuál ponerle
                </p>
                <textarea
                  v-model="item.specs_notas"
                  rows="2"
                  placeholder="Notas para el taller (opcional): qué partes se cambian, detalles…"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-orange-400 resize-none"
                />
              </div>

              <!-- Personalizado: specs (según categoría del producto) -->
              <template v-if="item.es_personalizado">
                <!-- Volver a inventario. El caso típico: el vendedor no vio el
                     producto en stock y lo mandó a fabricar sin necesidad. No
                     se ofrece en restauraciones, que son un mueble del cliente
                     y no tienen equivalente en catálogo. -->
                <div
                  v-if="!['restauracion', 'producto_unico'].includes(item._tipo_item) && !itemsEliminar.includes(item.id)"
                  class="bg-emerald-50 border border-emerald-200 rounded-lg p-2.5 space-y-1.5"
                >
                  <p class="text-[11px] text-emerald-800 leading-snug">
                    <span class="font-semibold">¿Sí había en inventario?</span>
                    Pásalo a producto de catálogo: se saca de producción para que en la fábrica no lo hagan,
                    y se reserva del stock.
                  </p>
                  <button
                    type="button"
                    @click="reemplazarPorStock(item)"
                    class="w-full text-xs text-emerald-700 font-semibold flex items-center justify-center gap-1 py-1.5 bg-white border border-emerald-300 rounded-lg hover:bg-emerald-100 transition-colors"
                  >
                    <BuildingStorefrontIcon class="w-3.5 h-3.5" /> Pasarlo a inventario
                  </button>
                </div>

                <!-- El mueble único no lleva especificaciones: son las que
                     tiene el mueble que está en el local, no algo que se le
                     pida a nadie. Pedirlas invita a llenar campos que no
                     va a leer ningún taller. -->
                <div v-if="item._tipo_item !== 'producto_unico'" class="space-y-3 pt-1 border-t border-purple-100">
                  <p class="text-xs font-medium text-purple-600">Especificaciones — {{ getTemplate(item).titulo }}</p>

                  <div class="grid grid-cols-2 gap-3">
                    <template v-for="campo in getTemplate(item).campos" :key="campo.key">
                      <div :class="campo.type === 'text' || campo.type === 'select' || campo.useVariantes ? 'col-span-2' : ''">
                        <label class="block text-xs font-semibold text-gray-600 mb-1">{{ campo.label }}</label>

                        <!-- Tela: mismo selector que en nueva orden y al completar -->
                        <TelaPicker
                          v-if="campo.useVariantes"
                          :seleccion="getTelaSelection(item, campo.key)"
                          :actual="item.specs[campo.key] || ''"
                          etiqueta="Nueva selección"
                          :producto-id="campo.key === 'tela' ? item.producto_id : null"
                          :cantidad="item.cantidad"
                        />

                        <!-- Opciones de Gestión, o "Otro…" y escribir la que sea -->
                        <CampoOpciones
                          v-else-if="campo.type === 'select'"
                          v-model="item.specs[campo.key]"
                          :options="campo.options ?? []"
                          :etiqueta="campo.label"
                        />

                        <!-- Text / Number (la unidad va dentro de la casilla) -->
                        <div v-else class="relative">
                          <input
                            v-model="item.specs[campo.key]"
                            :type="campo.type"
                            :inputmode="campo.type === 'number' ? 'decimal' : undefined"
                            :placeholder="campo.placeholder"
                            :min="campo.type === 'number' ? 1 : undefined"
                            :class="['w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500', campo.unit ? 'pr-10' : '']"
                          />
                          <span v-if="campo.unit" class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-gray-400">{{ campo.unit }}</span>
                        </div>
                      </div>
                    </template>
                  </div>

                  <!-- Lo que se guardó pero la plantilla de esta categoría no
                       dibuja: sin esto quedaba escrito e imposible de corregir -->
                  <div v-for="extra in specsSueltas(item)" :key="extra.key">
                    <label class="block text-xs font-medium text-gray-600 mb-1">{{ extra.label }}</label>
                    <textarea
                      v-model="item.specs[extra.key]"
                      rows="2"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
                    />
                  </div>

                  <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Notas adicionales</label>
                    <textarea
                      v-model="item.specs_notas"
                      rows="2"
                      placeholder="Detalles adicionales de personalización..."
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
                    />
                  </div>
                </div>
              </template>

              <!-- Bocetos del ítem: los que ve el taller. Van con todo lo que
                   pasa por él: personalizado, diseño especial, restauración y
                   el de stock que se retapiza (una foto del sofá tal cual está
                   le ahorra al taller adivinar cuál es). El mueble único no:
                   no va a ningún taller. -->
              <template v-if="(item.es_personalizado && item._tipo_item !== 'producto_unico') || item._retapizar">
                  <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">
                      Bocetos y fotos
                      <span class="font-normal text-gray-400">({{ item.boceto_urls.length }}/10)</span>
                    </label>
                    <div class="flex flex-wrap gap-2">
                      <div v-for="(url, bi) in item.boceto_urls" :key="bi" class="relative w-16 h-16">
                        <a :href="url" target="_blank" rel="noopener">
                          <img :src="cloudinaryOpt(url, 200)" class="w-16 h-16 object-cover rounded-lg border border-gray-200" />
                          <span v-if="esVideo(url)" class="absolute inset-0 flex items-center justify-center pointer-events-none"><PlayIcon class="w-6 h-6 text-white drop-shadow" /></span>
                        </a>
                        <button
                          type="button"
                          @click="quitarBocetoItem(item, bi)"
                          class="absolute -top-1.5 -right-1.5 bg-white rounded-full shadow p-0.5 text-red-500 hover:text-red-700"
                          title="Quitar"
                        >
                          <XMarkIcon class="w-3.5 h-3.5" />
                        </button>
                      </div>

                      <label
                        v-if="item.boceto_urls.length < 10"
                        class="w-16 h-16 flex flex-col items-center justify-center gap-0.5 border-2 border-dashed border-gray-300 rounded-lg text-gray-400 cursor-pointer hover:border-blue-400 hover:text-blue-500 transition-colors"
                      >
                        <PhotoIcon class="w-5 h-5" />
                        <span class="text-[10px]">Agregar</span>
                        <input type="file" accept="image/*" multiple class="hidden" @change="onBocetoItem($event, item)" />
                      </label>
                      <!-- Un video corto (máx. 30 s): se recorta y se sube al escogerlo. -->
                      <AgregarVideo
                        v-if="item.boceto_urls.length < 10"
                        carpeta="bocetos"
                        class="w-16 h-16 flex flex-col items-center justify-center gap-0.5 border-2 border-dashed border-gray-300 rounded-lg text-gray-400 cursor-pointer hover:border-blue-400 hover:text-blue-500 transition-colors text-xs"
                        @subido="item.boceto_urls.push($event)"
                      />
                    </div>
                    <p v-if="item._subiendoBoceto" class="text-[11px] text-gray-400 mt-1 flex items-center gap-1.5">
                      <IconoS class="w-3 h-3" /> Subiendo...
                    </p>
                    <p v-else-if="!item.boceto_urls.length" class="text-[11px] text-gray-400 mt-1">
                      Sin bocetos. El taller trabaja con lo que haya aquí y con las especificaciones.
                    </p>
                  </div>
              </template>

              </template><!-- /v-if !itemsEliminar -->
            </div>

            <!-- Agregar ítem nuevo -->
            <div v-if="!soloPapeles && (!atajo || (atajo.accion === 'cambiar' && !atajoBloqueado))" class="border-2 border-dashed border-blue-200 rounded-xl p-4 space-y-3 bg-blue-50/40">
              <p class="text-xs font-semibold text-blue-700 uppercase flex items-center gap-1.5">
                <PlusIcon class="w-3.5 h-3.5" /> {{ atajo ? 'Producto que va en su lugar' : 'Agregar producto a la orden' }}
              </p>

              <!-- Tienda de la que se busca/saca el stock -->
              <div v-if="tiendasLista.length">
                <label class="block text-[11px] text-gray-500 mb-1">Buscar / sacar stock de</label>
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
              </div>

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

              <!-- Paso 1: buscar producto o crear diseño especial -->
              <template v-if="!nuevoItem.producto_id && !nuevoItem.es_custom">
                <div class="relative">
                  <div class="flex items-center gap-2 bg-white border border-gray-300 rounded-lg px-3 py-2">
                    <MagnifyingGlassIcon class="w-4 h-4 text-gray-400 flex-shrink-0" />
                    <input
                      :value="nuevoQuery"
                      @input="onBuscarNuevo($event.target.value)"
                      type="text"
                      placeholder="Buscar producto del catálogo..."
                      class="flex-1 text-sm outline-none bg-transparent"
                    />
                    <span v-if="nuevoBuscando" class="text-xs text-gray-400">Buscando...</span>
                  </div>
                  <div
                    v-if="nuevoResultados.length"
                    class="absolute z-20 top-full left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-lg max-h-44 overflow-y-auto"
                  >
                    <button
                      v-for="prod in nuevoResultados"
                      :key="prod.id"
                      type="button"
                      @mousedown.prevent="seleccionarNuevo(prod)"
                      class="w-full text-left px-4 py-2.5 hover:bg-blue-50 transition-colors border-b border-gray-50 last:border-0"
                    >
                      <p class="text-sm font-medium text-gray-800">{{ prod.nombre }}</p>
                      <p class="text-xs text-gray-400">
                        {{ prod.categoria }}
                        <span v-if="prod.precio_base"> · ${{ pesos(prod.precio_base) }}</span>
                      </p>
                    </button>
                  </div>
                </div>
                <button type="button" @click="iniciarDisenoEspecial"
                  class="w-full text-xs text-indigo-600 font-medium flex items-center justify-center gap-1 py-1.5 border border-indigo-200 rounded-lg hover:bg-indigo-50">
                  <SparklesIcon class="w-3.5 h-3.5" /> Producto fuera de catálogo (diseño especial o mueble único)
                </button>
                <button type="button" @click="iniciarRestauracion"
                  class="w-full text-xs text-indigo-700 font-medium flex items-center justify-center gap-1 py-1.5 border border-indigo-200 rounded-lg hover:bg-indigo-50">
                  🛠️ Mueble del cliente para restaurar
                </button>
              </template>

              <!-- Paso 2: constructor del ítem -->
              <div v-else class="space-y-3">
                <div class="flex items-center justify-between gap-2">
                  <p class="text-sm font-semibold text-blue-700 truncate">
                    {{ nuevoItem.es_restauracion ? '🛠️ Mueble a restaurar'
                       : nuevoItem.es_custom ? 'Fuera de catálogo'
                       : nuevoItem.producto_nombre }}
                  </p>
                  <button type="button" @click="nuevoItem = nuevoItemVacio(); nuevoVariantes = []; nuevoVCGrupos = []" class="text-xs text-gray-500 underline flex-shrink-0">Cambiar</button>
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
                        <input v-if="t.marcado && (parseInt(nuevoItem.cantidad) || 1) > 1" v-model.number="t.cantidad"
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
                  <button v-if="nuevoItem.personalizable" type="button" @click="cambiarModoNuevo('personalizado')"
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
                  <p class="text-xs font-semibold text-gray-500 uppercase">Especificaciones — {{ nuevoTemplate.titulo }}</p>
                  <div class="grid grid-cols-2 gap-2">
                    <div v-for="campo in nuevoCamposSpecs" :key="campo.key" :class="campo.type === 'text' || campo.type === 'select' || campo.useVariantes ? 'col-span-2' : ''">
                      <label class="block text-xs font-semibold text-gray-600 mb-1">{{ campo.label }}</label>
                      <TelaPicker
                        v-if="campo.useVariantes"
                        :seleccion="getTelaSelection(nuevoItem, campo.key)"
                        :etiqueta="campo.label"
                        :producto-id="campo.key === 'tela' && !nuevoItem.es_custom ? nuevoItem.producto_id : null"
                        :cantidad="nuevoItem.cantidad"
                      />
                      <CampoOpciones v-else-if="campo.type === 'select'" v-model="nuevoItem.specs[campo.key]"
                        :options="campo.options ?? []" :etiqueta="campo.label" />
                      <div v-else class="relative">
                        <input v-model="nuevoItem.specs[campo.key]" :type="campo.type || 'text'"
                          :inputmode="campo.type === 'number' ? 'decimal' : undefined"
                          :placeholder="campo.placeholder" :min="campo.type === 'number' ? 1 : undefined"
                          :class="['w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500', campo.unit ? 'pr-10' : '']" />
                        <span v-if="campo.unit" class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-gray-400">{{ campo.unit }}</span>
                      </div>
                    </div>
                  </div>
                  <div>
                    <label class="block text-xs text-gray-500 mb-0.5">Notas / detalles</label>
                    <textarea v-model="nuevoItem.specs_notas" rows="2"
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
                  <p v-if="nuevoItem._subiendo" class="text-xs text-gray-400 flex items-center gap-1.5">
                    <IconoS class="w-3 h-3" /> Subiendo foto...
                  </p>
                </div>

                <!-- Ficha para el cliente: la declaración de diseños especiales -->
                <FichaEspecialEditor
                  v-if="nuevoPideFicha"
                  v-model="nuevoItem.ficha_especial"
                  :specs="nuevoItem.specs"
                  :nombre="nuevoItem.es_custom ? nuevoItem.nombre_custom : nuevoItem.producto_nombre"
                  :bocetos="nuevoItem.boceto_urls.length"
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
                    <input v-model="nuevoItem.cantidad" type="number" min="1" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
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
                  <PlusIcon class="w-4 h-4" /> Agregar ítem
                </button>
              </div>
            </div>
          </div>

          <!-- Footer -->
          <div class="sticky bottom-0 bg-white border-t border-gray-100 px-5 py-4 space-y-3">
            <!-- Descuento al total -->
            <div v-if="!atajo" class="flex items-center gap-2 text-sm">
              <span class="text-gray-500 flex-shrink-0">Descuento al total</span>
              <div class="flex items-center gap-1 ml-auto">
                <button
                  v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
                  :key="'em' + m.v" type="button"
                  @click="descuentoModoEdit = m.v; descuentoInputEdit = 0"
                  :class="['w-8 h-8 rounded-lg text-sm font-bold border transition-colors',
                    descuentoModoEdit === m.v
                      ? 'bg-blue-600 text-white border-blue-600'
                      : 'bg-white text-gray-500 border-gray-300']"
                >{{ m.t }}</button>

                <template v-if="descuentoModoEdit === 'pct'">
                  <button
                    v-for="p in [5, 10]" :key="'ep' + p" type="button"
                    @click="descuentoInputEdit = p"
                    class="px-2 py-1 rounded-lg text-xs font-semibold border transition-colors"
                    :class="descuentoInputEdit === p ? 'bg-blue-600 text-white border-blue-600' : 'border-gray-300 text-gray-600 hover:border-blue-400'"
                  >{{ p }}%</button>
                </template>

                <InputPesos
                v-if="descuentoModoEdit !== 'pct'"
                v-model="descuentoInputEdit"
                placeholder="0"
                :class="['rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500',
                    descuentoModoEdit === 'pct' ? 'w-16' : 'w-28']"
              />
              <input
                v-else
                  v-model.number="descuentoInputEdit"
                  type="number" min="0"
                  :max="descuentoModoEdit === 'pct' ? 100 : null"
                  :step="descuentoModoEdit === 'pct' ? 0.1 : 1000"
                  placeholder="0"
                  :class="['rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500',
                    descuentoModoEdit === 'pct' ? 'w-16' : 'w-28']"
                />
                <span class="text-xs text-gray-400">{{ descuentoModoEdit === 'pct' ? '%' : '$' }}</span>
              </div>
            </div>

            <!-- Descuento por efectivo/transferencia -->
            <div v-if="!atajo && !condicionadoRevertido" class="flex items-center gap-2 text-sm">
              <span class="text-gray-500 flex-shrink-0">Desc. efectivo/transferencia</span>
              <div class="flex items-center gap-1 ml-auto">
                <button
                  v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
                  :key="'ec' + m.v" type="button"
                  @click="descCondModoEdit = m.v; descCondInputEdit = 0"
                  :class="['w-8 h-8 rounded-lg text-sm font-bold border transition-colors',
                    descCondModoEdit === m.v
                      ? 'bg-amber-600 text-white border-amber-600'
                      : 'bg-white text-gray-500 border-gray-300']"
                >{{ m.t }}</button>
                <!-- En pesos va con puntos; en % sigue siendo un número suelto.
                     Es el mismo patrón que ya usan los otros dos descuentos de
                     este formulario: acá había un solo campo para los dos modos
                     y en pesos se escribía sin un separador. -->
                <InputPesos
                  v-if="descCondModoEdit !== 'pct'"
                  v-model="descCondInputEdit"
                  placeholder="0"
                  class="w-28 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-amber-500"
                />
                <input
                  v-else
                  v-model.number="descCondInputEdit"
                  type="number" min="0" max="100" step="0.1"
                  placeholder="0"
                  class="w-16 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-amber-500"
                />
                <span class="text-xs text-gray-400">{{ descCondModoEdit === 'pct' ? '%' : '$' }}</span>
              </div>
            </div>
            <p v-else-if="!atajo" class="text-xs text-gray-400">
              El descuento por efectivo/transferencia ya se perdió (se pagó con tarjeta).
            </p>

            <!-- Flete (costo de envío): se cobra entero, sin descuentos -->
            <div v-if="!atajo && puedeTocarPrecio" class="flex items-center gap-2 text-sm">
              <span class="text-gray-500 flex-shrink-0">Flete (costo de envío)</span>
              <div class="flex items-center gap-1 ml-auto">
                <span class="text-xs text-gray-400">+$</span>
                <InputPesos
                  v-model="costoEnvioInputEdit"
                  placeholder="0"
                  class="w-28 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>
            </div>

            <div v-if="totalEditEnCero" class="bg-red-50 border border-red-300 rounded-lg px-3 py-2 text-xs text-red-700 leading-snug">
              <p class="font-semibold">El total queda en $0.</p>
              <p v-if="descCondModoEdit === 'pct' || descuentoModoEdit === 'pct'">
                Revisa si el campo está en <strong>%</strong>: escribir 90000 ahí son 90.000 por ciento.
              </p>
            </div>
            <!-- Qué va a pasar con la consulta de costo al guardar -->
            <div
              v-if="itemsEsperandoCosto.length"
              class="rounded-lg px-3 py-2 text-xs leading-snug border"
              :class="seDestrabaAlGuardar
                ? 'bg-green-50 border-green-300 text-green-800'
                : 'bg-amber-50 border-amber-300 text-amber-800'"
            >
              <template v-if="seDestrabaAlGuardar">
                <p class="font-semibold">Al guardar, la orden deja de esperar el costo.</p>
                <p>
                  Pasa a espera de anticipo, se le asigna el número y se le quita
                  al supervisor de sus consultas pendientes.
                </p>
              </template>
              <template v-else>
                <p class="font-semibold">
                  {{ faltanPreciosPorPoner.length === 1
                     ? 'Falta el precio de 1 ítem.'
                     : `Faltan los precios de ${faltanPreciosPorPoner.length} ítems.` }}
                </p>
                <p>
                  Mientras alguno siga en $0, la orden sigue esperando al supervisor.
                </p>
              </template>
            </div>

            <!-- Total estimado -->
            <div class="flex items-center justify-between text-sm">
              <span class="text-gray-500">
                Total estimado
                <span v-if="descuentoTotalEdit > 0" class="text-green-600 font-normal">(− ${{ descuentoTotalEdit.toLocaleString('es-CO') }} · {{ formatPct(descuentoPctEdit) }}%)</span>
                <span v-if="descCondEdit > 0" class="text-amber-600 font-normal">(− ${{ descCondEdit.toLocaleString('es-CO') }} · {{ formatPct(descCondPctEdit) }}% efectivo)</span>
              </span>
              <span class="font-bold text-gray-900">${{ totalEstimado.toLocaleString('es-CO') }}</span>
            </div>
            <div class="flex gap-3">
              <button
                @click="emit('close')"
                class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50 transition-colors"
              >
                Cancelar
              </button>
              <button
                @click="guardar"
                :disabled="guardando || atajoBloqueado"
                :class="['flex-1 py-2.5 rounded-xl text-white text-sm font-semibold disabled:opacity-50 transition-colors',
                         atajo?.accion === 'quitar' ? 'bg-red-600 hover:bg-red-700' : 'bg-blue-600 hover:bg-blue-700']"
              >
                {{ guardando ? 'Guardando...'
                  : !atajo ? 'Guardar cambios'
                  : necesitaAprobacion ? 'Continuar'
                  : atajo.accion === 'quitar' ? 'Quitar de la orden' : 'Cambiar producto' }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Lo de dinero, a aprobación (vendedor). -->
    <SolicitarCambioModal
      :show="!!solicitud"
      :orden-id="orden.id"
      :cambios="solicitud?.cambios ?? []"
      :pedido="solicitud?.pedido ?? {}"
      :se-guardo-lo-demas="!atajo"
      @close="solicitud = null"
      @enviada="solicitudEnviada"
    />
  </Teleport>
</template>
