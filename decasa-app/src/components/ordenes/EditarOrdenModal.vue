<script setup>
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
import { ref, computed, watch, nextTick } from 'vue'
import { editarOrden, editarPago, registrarAnticipo, buscarProductos, getTiendas, revisarCambiosDePlata } from '@/api/ordenes'
import SolicitarCambioModal from '@/components/ordenes/SolicitarCambioModal.vue'
import { useToast } from '@/composables/useToast'
import { hoyBogota } from '@/utils/fechas'
import { useAuthStore } from '@/stores/auth'
import { SPECS_TEMPLATES, resolverCategoria } from '@/constants/specsConfig'
import CampoOpciones from '@/components/common/CampoOpciones.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import FormularioProducto from '@/components/ordenes/FormularioProducto.vue'
import PagoDiferencia from '@/components/ordenes/PagoDiferencia.vue'
import { itemNuevoParaEnviar } from '@/utils/itemNuevo'
import { TRABAJOS_FABRICA, trabajoDe, trabajoInfo, esCambioTela, elegirTrabajoItem, getTelaSelection, telaResumidaCampo } from '@/utils/trabajosFabrica'
import { subirFoto } from '@/utils/subirFoto'
import { useTelas } from '@/composables/useTelas'
import TelaPicker from '@/components/ordenes/TelaPicker.vue'
import CantidadDelItem from '@/components/ordenes/CantidadDelItem.vue'
import { cantidadValida, minimoDeCantidad, pasoDeCantidad, tallerEmpezado } from '@/utils/cantidadItem'
import InputPesos from '@/components/common/InputPesos.vue'
import { pctDeMonto, montoDePct, formatPct } from '@/utils/descuentos'
import { PencilSquareIcon, XMarkIcon, SparklesIcon, MagnifyingGlassIcon, TrashIcon, PlusIcon, PhotoIcon, GiftIcon, BuildingStorefrontIcon, ExclamationTriangleIcon, PlayIcon } from '@heroicons/vue/24/outline'
import { cloudinaryOpt, esUrlDePdf } from '@/utils/cloudinary'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import IconoS from '@/components/common/IconoS.vue'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import { esVideo } from '@/utils/video'
import FirmaCanvas from '@/components/FirmaCanvas.vue'
import api from '@/api'
import { confirmar } from '@/composables/useConfirmar'
import { modoEspecificacion } from '@/utils/soloNumeros'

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
const emit = defineEmits(['close', 'guardado', 'pago-fallido'])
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
const itemsNuevos    = ref([])   // Ítems nuevos a agregar (los arma FormularioProducto)
const formNuevo      = ref(null)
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
  !auth.puede('cambios_plata.aprobar', auth.isSupervisor) && props.orden?.estado !== 'borrador')
// ── Cambiar un producto por otro más caro: cómo paga la diferencia ──────────
const cobro = ref(null)   // PagoDiferencia
const yaPagado = computed(() => Number(props.orden?.valor_total || 0) - Number(props.orden?.saldo_pendiente ?? 0))
const saldoConElCambio = computed(() => totalEstimado.value - yaPagado.value)
// Solo si el cambio sube lo que debe: un saldo que ya venía se cobra donde siempre.
const cobraDiferencia = computed(() => props.atajo?.accion === 'cambiar'
  && ['pendiente_anticipo', 'en_produccion', 'listo_entrega'].includes(props.orden?.estado)
  && (itemsNuevos.value.length > 0 || !!formNuevo.value?.hayPendiente)
  && saldoConElCambio.value > 0.5
  && totalEstimado.value - Number(props.orden?.valor_total || 0) > 0.5)
const solicitud = ref(null)   // { cambios, pedido } cuando hay que pedir aprobación

/**
 * El payload sin lo que es dinero: lo que el vendedor guarda directo.
 * El precio que se le pone a lo que espera cotización sí va: es el paso
 * normal de esas órdenes, no una corrección.
 */
// `papeles`: la firma o las fotos que reemplazan una que ya estaba en una orden que
// ya salió. También van en la solicitud (los dice el servidor).
function sinDinero(payload, papeles = []) {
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
  for (const campo of papeles) delete resto[campo]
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
    // Lo que el cliente devolvió ya no se cobra (igual que en el servidor).
    .filter(i => !itemsEliminar.value.includes(i.id) && !i._devuelto)
    .reduce((s, i) => s + precioEfectivo(i) * (parseInt(i.cantidad) || i._cantidadOriginal || 1), 0)
  const nuevos = itemsNuevos.value
    .reduce((s, i) => s + (parseFloat(i.precio_unitario) || 0) * (parseInt(i.cantidad) || 1), 0)
  // Y lo que está escrito sin tocar "Agregar": al guardar también entra.
  return existentes + nuevos + (formNuevo.value?.valorPendiente ?? 0)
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

async function cargarTiendas() {
  if (tiendasLista.value.length) return
  try { const { data } = await getTiendas(); tiendasLista.value = data } catch {}
}

/** Obsequiar (o dejar de obsequiar) un ítem que ya está en la orden. */
function toggleRegaloItem(item) {
  item._regalo = !item._regalo
  // Un obsequio ya vale $0: un descuento encima no significa nada
  if (item._regalo) item._descuento_valor = 0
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
  cargarTiendas()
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
      // Para cambiarla (CantidadDelItem): de cuántas viene y de cuánto no baja.
      _cantidadOriginal: item.cantidad,
      _productoOriginal: item.producto?.id ?? item.producto_id,
      _entregadas:       Number(item.cantidad_entregada) || 0,
      _enGarantia:       Number(item.cantidad_en_garantia) || 0,
      _piezasJuego:      item.es_pieza_suelta ? 0 : (Number(item.piezas_juego) || 0),
      _tallerEmpezado:   tallerEmpezado(item.produccion),
      _devuelto:         !!item.devuelto_en,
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
    if (item) marcarEliminar(item)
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

// Reemplazar un ítem de stock por su versión personalizada / diseño especial:
// marca el viejo para eliminar y precarga el constructor de ítem nuevo con el
// mismo producto en modo personalizado (o como diseño especial si no es de catálogo).
function reemplazarPorPersonalizado(item) {
  marcarEliminar(item)
  if (!itemsEliminar.value.includes(item.id)) return  // no se pudo (ya en producción)
  formNuevo.value?.precargar(item.producto_id
    ? { modo: 'personalizado', producto_id: item.producto_id, producto_nombre: item.producto_nombre,
        producto_categoria: item.producto_categoria, cantidad: item.cantidad, precio_unitario: item.precio_unitario }
    : { es_custom: true, nombre_custom: item.producto_nombre, categoria_custom: item.categoria_custom || '',
        cantidad: item.cantidad, precio_unitario: item.precio_unitario })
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

  if (item.producto_id) {
    // Se conserva el precio pactado: el cliente ya aceptó ese valor, y esto es
    // corregir de dónde sale el mueble, no volver a negociar. Trae el stock real
    // y las variantes de la tienda, que es justo lo que hay que comprobar.
    await formNuevo.value?.precargar({
      modo: 'stock', producto_id: item.producto_id, producto_nombre: item.producto_nombre,
      producto_categoria: item.producto_categoria, cantidad: item.cantidad, precio_unitario: item.precio_unitario,
    })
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
  const faltaPago = cobraDiferencia.value && !necesitaAprobacion.value ? cobro.value?.validar() : null
  if (faltaPago) { toast.error(faltaPago); return }
  if (formNuevo.value?.hayPendiente && !(await formNuevo.value.agregar())) return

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
  const malCantidad = props.soloPapeles ? null : items.value.find(i =>
    !i._devuelto && !itemsEliminar.value.includes(i.id)
    && parseInt(i.cantidad) !== Number(i._cantidadOriginal) && !cantidadValida(i))
  if (malCantidad) {
    const nombre = malCantidad.producto_nombre || 'este producto'
    toast.error((parseInt(malCantidad.cantidad) || 0) < minimoDeCantidad(malCantidad)
      ? `La cantidad de "${nombre}" no puede ser menos de ${minimoDeCantidad(malCantidad)}.`
      : `"${nombre}" se vendió en juego de ${pasoDeCantidad(malCantidad)}: la cantidad tiene que ser de juegos completos.`)
    return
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
    // La diferencia del cambio: se valida y se suben los comprobantes antes de
    // mover nada; el pago se registra cuando la orden ya vale lo nuevo. Al
    // vendedor no se le pide aquí: su cambio espera aprobación.
    let cobrar = null
    if (cobraDiferencia.value && !necesitaAprobacion.value) {
      await nextTick()
      const problema = cobro.value?.validar()
      if (problema) { toast.error(problema); return }
      await cobro.value?.subir()
      cobrar = cobro.value?.preparar() ?? null
    }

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
          // La cantidad, solo si la cambiaron: así no pisa lo que otra
          // persona (o una entrega) haya movido mientras esto estaba abierto.
          const cambiaCantidad = parseInt(item.cantidad) !== Number(item._cantidadOriginal)
          if (! props.soloPapeles && ! item._devuelto && cambiaCantidad) out.cantidad = parseInt(item.cantidad)
          // El producto: lo de stock, retapizado incluido — sigue siendo el
          // sofá apartado en la tienda.
          if (! item.es_personalizado && ! props.soloPapeles) out.producto_id = item.producto_id
          return out
        }),
      items_eliminar: (! props.soloPapeles && itemsEliminar.value.length) ? itemsEliminar.value : undefined,
      items_nuevos: (! props.soloPapeles && itemsNuevos.value.length)
        ? itemsNuevos.value.map(itemNuevoParaEnviar)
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
        if (!props.atajo) await editarOrden(props.orden.id, sinDinero(payload, rev.papeles))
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
    if (data?.aviso_comisiones) toast.error(data.aviso_comisiones, 10000)
    if (cobrar) {
      let fallo = null
      try { await cobro.value.pagar(cobrar) } catch (e) { fallo = e }
      if (fallo) {
        toast.error('El cambio quedó guardado, pero el pago no: '
          + (fallo.response?.data?.message || 'falló la conexión') + ' Regístralo en "Registrar pago".', 12000)
        emit('pago-fallido')
      } else {
        toast.success('Cambio y pago registrados.')
      }
      // Los pagos cambiaron después de esta respuesta: que se recargue entera.
      emit('guardado', null)
      emit('close')
      return
    }
    toast.success('Orden actualizada correctamente.')
    emit('guardado', data)
    emit('close')
  } catch (e) {
    toast.error(e.response?.data?.message ?? (e.message?.startsWith('No se pudo subir') ? e.message : 'Error al guardar los cambios.'))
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
                  Se pueden corregir las notas, la dirección y lo que describe cada pieza, y
                  subir una foto que falte. Reemplazar o quitar la firma, el anexo o la
                  factura lo aprueba un supervisor. El precio, la cantidad y los productos no: eso ya se cobró y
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
                {{ soloPapeles && necesitaAprobacion
                  ? 'La orden ya salió: lo que reemplaces o quites aquí lo aprueba un supervisor.'
                  : 'Se pueden cambiar todas; la anterior queda en el historial.' }} Toca la foto para verla en grande.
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
                  v-numero="'decimal'"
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
                Solo cambia en independientes y tiendas sin meta: en una tienda con meta la venta entra a la bonificación de la tienda igual.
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

              <!-- Cuántas: de todo producto, venga del inventario o del taller -->
              <CantidadDelItem v-if="!soloPapeles && !item._devuelto" :item="item" :precio="Number(precioEfectivo(item)) || 0" />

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
                  v-numero="'decimal'"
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

              <!-- No personalizado: cambiar el producto -->
              <template v-if="!item.es_personalizado && !soloPapeles">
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
                    class="mt-1 bg-white border border-gray-200 rounded-xl max-h-64 overflow-y-auto divide-y divide-gray-100"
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
                  <QuisisteDecir v-else-if="!resultados[item.id]?.length" class="mt-2" :texto="query[item.id] ?? ''" fuente="productos" @usar="onBuscarProducto(item.id, $event)" />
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
                            v-numero="modoEspecificacion(campo)"
                            v-model="item.specs[campo.key]"
                            :type="campo.type"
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

              <FormularioProducto
                ref="formNuevo"
                v-model="itemsNuevos"
                :orden="orden"
                :fecha-base="fechaSugeridaVendedor"
                :cantidad-inicial="atajo?.accion === 'cambiar' ? (itemsVisibles[0]?.cantidad ?? 1) : 1"
              />
            </div>

            <!-- Lo nuevo vale más: cómo paga la diferencia -->
            <div v-if="cobraDiferencia" class="space-y-2 rounded-xl border border-gray-200 p-3">
              <div class="flex justify-between text-sm font-semibold text-amber-700">
                <span>Queda debiendo</span><span>${{ saldoConElCambio.toLocaleString('es-CO') }}</span>
              </div>
              <p v-if="necesitaAprobacion" class="text-xs text-gray-600">
                Este cambio lo aprueba un supervisor. Cuando lo apruebe, registra lo que pague el cliente con "Registrar pago".
              </p>
              <PagoDiferencia v-else ref="cobro" :orden="orden" :saldo="saldoConElCambio" />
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
                v-numero="'decimal'"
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
                  v-numero="'decimal'"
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
