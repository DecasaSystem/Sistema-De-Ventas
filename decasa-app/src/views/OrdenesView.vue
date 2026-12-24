<script>
/**
 * Dónde iba el usuario la última vez que estuvo en esta lista.
 *
 * Va en este bloque y NO en el `<script setup>`: al entrar a una orden la
 * pantalla se destruye, y lo que se declara allá (también un `let`) nace de
 * nuevo cada vez. Así estuvo, y por eso al volver siempre arrancaba arriba
 * (usuario, 2026-12-23).
 */
let dondeIba = null

// Lo mínimo queda además en la pestaña: si la app se recargó estando dentro de
// la orden (versión nueva, el celular la cerró al abrir la cámara), se vuelven a
// pedir las que ya había bajado y se deja a la misma altura.
const LLAVE_SITIO = 'ordenes:donde-iba'
function sitioGuardado() {
  try { return JSON.parse(sessionStorage.getItem(LLAVE_SITIO) || 'null') } catch { return null }
}
</script>

<script setup>
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from 'vue'
import { seVolvioAtras, pantallaAnterior } from '@/router'
import { useAuthStore } from '@/stores/auth'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useRouter, useRoute, onBeforeRouteLeave } from 'vue-router'
import { MagnifyingGlassIcon, Cog6ToothIcon, ArrowDownTrayIcon, MapPinIcon, CalendarIcon } from '@heroicons/vue/24/outline'
import { XMarkIcon, MapPinIcon as MapPinSolid } from '@heroicons/vue/24/solid'
import { getOrdenes, getTiendas, fijarOrden, quitarFijada, getSugerenciasOrdenes, getChatsSinLeer, getVendedoresOrdenes } from '@/api/ordenes'
import { useNotificacionesStore } from '@/stores/notificaciones'
import { ChatBubbleLeftRightIcon } from '@heroicons/vue/24/solid'
import { useRealtime } from '@/composables/useRealtime'
import { useMismoSitio } from '@/composables/useMismoSitio'
import { useToast } from '@/composables/useToast'
import { exportarExcel } from '@/utils/exportarExcel'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import { restauracionCompartidaCon } from '@/utils/ordenCompartida'
import { hoyBogota } from '@/utils/fechas'

const router = useRouter()
const route  = useRoute()
const toast = useToast()
const auth = useAuthStore()

const ordenes = ref([])
// La lista no se corre cuando algo cambia por encima de lo que se está mirando.
const raiz = ref(null)
const { mirar, sinCorrerse, sostener } = useMismoSitio(raiz)
const loading = ref(true)
const loadingMore = ref(false)
const hasMore = ref(true)
const currentPage = ref(1)
const exportando = ref(false)

const showFilters = ref(false)

// Ordenar por fecha de entrega: las que están en espera o atrasadas, de la más
// próxima a la más lejana o al revés (usuario, 2026-12-23).
const porEntregar = ref(false)
const sentidoEntrega = ref('proximas')   // 'proximas' · 'lejanas'

const SENTIDOS_ENTREGA = [
  { value: 'proximas', label: 'Las más próximas' },
  { value: 'lejanas',  label: 'Las más lejanas'  },
]

function alternarPorEntregar() {
  porEntregar.value = !porEntregar.value
  buscar()
}

function cambiarSentido(sentido) {
  sentidoEntrega.value = sentido
  buscar()
}
const tiendas = ref([])
const busqueda = ref('')

const filtros = ref({
  estado: '',
  tienda_id: '',
  vendedor_id: '',    // las que vendió o le compartieron
  desde: '',
  hasta: '',
  serie: '',          // '' todas · 'normales' · 'FV2' descuentos especiales
  atrasados: false,   // con fecha de entrega vencida, en el estado que estén
})

// Al volver del detalle (o entrar otra vez por el menú) siguen puestos.
useFiltrosRecordados('ordenes', { filtros, busqueda, porEntregar, sentidoEntrega })

// Desde Carga de trabajo se llega con el filtro en la dirección (?estado=,
// ?retrasadas=1, ?tienda_id=). Manda sobre lo recordado: se tocó un número y
// la lista tiene que mostrar exactamente eso. Se limpia la dirección para que
// recargar no vuelva a imponerlo.
{
  const q = route.query
  if (q.estado || q.retrasadas || q.tienda_id) {
    filtros.value = {
      estado: q.retrasadas ? '' : String(q.estado ?? ''),
      tienda_id: q.tienda_id ? Number(q.tienda_id) : '',
      vendedor_id: '',
      desde: '', hasta: '', serie: '',
      atrasados: !!q.retrasadas,
    }
    busqueda.value = ''
    porEntregar.value = false
    router.replace({ query: {} })
  }
}

/**
 * ¿Hay que dejar la lista donde iba?
 *
 * Sí, si se volvió con "atrás", o si se salió de aquí a una orden y se regresa
 * desde la orden por cualquier camino (también tocando Órdenes en la barra).
 * Desde otra pantalla por el menú, se espera la lista fresca y desde arriba.
 * Tiene que ser la misma persona con los mismos filtros: si no, es otra lista.
 */
function claveDeLaLista() {
  return JSON.stringify([auth.usuario?.id ?? null, filtros.value, busqueda.value, porEntregar.value, sentidoEntrega.value])
}

const sitio = (() => {
  const s = dondeIba ?? sitioGuardado()
  if (!s || !s.cuantas || s.clave !== claveDeLaLista()) return null
  const vuelveDeUnaOrden = s.salioA === 'orden-detalle' && pantallaAnterior() === 'orden-detalle'
  return seVolvioAtras() || vuelveDeUnaOrden ? s : null
})()

// Se pinta de una con lo que ya se tenía, antes de montar: sin spinner y con la
// altura completa. Tiendas y filtros abiertos van arriba de la lista y también
// cuentan para que quede a la misma altura.
if (sitio?.ordenes) {
  ordenes.value     = sitio.ordenes
  currentPage.value = sitio.page
  hasMore.value     = sitio.hasMore
  tiendas.value     = sitio.tiendas
  showFilters.value = sitio.showFilters
  loading.value     = false
}

// Como ahora se quedan puestos, el botón avisa: si no, una lista corta parece
// que le faltan órdenes. La serie no cuenta, ya se ve en los apartados.
const hayFiltros = computed(() => {
  const f = filtros.value
  return !!(f.estado || f.tienda_id || f.vendedor_id || f.desde || f.hasta || f.atrasados)
})

// Apartados: lo que lleva serie propia no gasta consecutivo de venta.
// "Normales" son las que sí lo gastan, o sea las que no tienen serie.
const APARTADOS = [
  { value: '',         label: 'Todas'         },
  { value: 'normales', label: 'Normales'      },
  { value: 'FV2',      label: 'FV2'           },
  { value: 'R',        label: 'Restauración'  },
]

// Cada apartado con su color, el mismo que ya usa esa serie en el resto
const COLOR_APARTADO = {
  FV2: 'bg-white shadow-sm text-amber-700',
  R:   'bg-white shadow-sm text-indigo-700',
}

function seleccionarApartado(serie) {
  filtros.value.serie = serie
  currentPage.value = 1
  fetchOrdenes(1)
}

const estadosOpts = [
  { value: '', label: 'Todos' },
  { value: 'borrador', label: 'Borrador' },
  { value: 'pendiente_cotizacion', label: 'Pendiente costo' },
  { value: 'pendiente_anticipo', label: 'En espera' },
  { value: 'en_produccion', label: 'En producción' },
  { value: 'listo_entrega', label: 'Listo entrega' },
  { value: 'en_camino', label: 'En camino' },
  // Volvió algo en el camión y espera decisión. Carga de trabajo las cuenta
  // y lleva aquí; sin la opción, el menú quedaba en blanco al llegar.
  { value: 'devuelto', label: 'Devuelto' },
  { value: 'entregado', label: 'Entregado' },
  { value: 'cancelado', label: 'Cancelado' },
  // No es un estado: son las que tienen la entrega vencida, estén en el
  // estado que estén. Va aquí porque es donde se busca.
  { value: 'retrasadas', label: 'Retrasadas (entrega vencida)' },
]

// El menú de estado maneja también "Retrasadas", que por dentro sigue siendo
// el filtro `atrasados` de siempre (así la lista guardada y el Excel no
// cambian): elegirla quita el estado, y elegir un estado la quita.
const estadoElegido = computed({
  get: () => (filtros.value.atrasados ? 'retrasadas' : filtros.value.estado),
  set: (v) => {
    filtros.value.atrasados = v === 'retrasadas'
    filtros.value.estado    = v === 'retrasadas' ? '' : v
  },
})

// Vendedores para el filtro. Salen de las órdenes que uno ve: al supervisor
// todos, al vendedor los de su tienda y con quienes compartió.
const vendedores = ref([])
async function loadVendedores() {
  try {
    const { data } = await getVendedoresOrdenes()
    vendedores.value = data ?? []
  } catch {}
}

const sentinel = ref(null)
let observer = null

async function loadTiendas() {
  try {
    const { data } = await getTiendas()
    await sinCorrerse(() => { tiendas.value = data })
  } catch {}
}

// Cada búsqueda nueva lleva su número. Si una respuesta vieja llega después
// de la nueva (se escribió rápido, o la red tardó), se bota: antes pisaba la
// lista y salían las órdenes de lo que se había escrito antes (usuario,
// 2026-12-01: "a veces es raro"). Bajar más páginas no abre búsqueda nueva.
let pedidoLista = 0

// Los filtros puestos, como los espera el servidor.
function parametrosDeLaLista() {
  const params = {}
  if (filtros.value.estado) params.estado = filtros.value.estado
  if (filtros.value.tienda_id) params.tienda_id = filtros.value.tienda_id
  if (filtros.value.vendedor_id) params.vendedor_id = filtros.value.vendedor_id
  if (filtros.value.desde) params.desde = filtros.value.desde
  if (filtros.value.hasta) params.hasta = filtros.value.hasta
  if (filtros.value.serie) params.serie = filtros.value.serie
  if (filtros.value.atrasados) params.atrasados = 1
  if (busqueda.value) params.search = busqueda.value
  return Object.assign(params, ordenPorEntrega())
}

async function fetchOrdenes(page = 1, append = false) {
  const este = append ? pedidoLista : ++pedidoLista
  // Sin lista que mostrar, el spinner. Con lista, se recarga por debajo: si se
  // ocultara, la página se quedaría sin altura y el navegador devolvería el
  // scroll a cero.
  if (page === 1 && ! ordenes.value.length) {
    loading.value = true
  } else if (page > 1) {
    loadingMore.value = true
  }

  try {
    const { data } = await getOrdenes({ ...parametrosDeLaLista(), page })
    if (este !== pedidoLista) return

    const list = data.data ?? []
    if (append) {
      ordenes.value = [...ordenes.value, ...list]
    } else {
      ordenes.value = list
    }

    if (!append) pedirSugerencias(list.length)

    hasMore.value = data.current_page < data.last_page
    currentPage.value = Math.ceil(ordenes.value.length / 20) || 1
  } catch (e) {
    if (este === pedidoLista && page === 1 && ! ordenes.value.length) ordenes.value = []
  } finally {
    // La que se botó no apaga la carga de la que sigue en camino.
    if (este === pedidoLista) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

/**
 * Volver a pedir la lista sin sacar al usuario de donde estaba.
 *
 * Se piden todas las que ya había bajado: devolverle solo las primeras 20 haría
 * desaparecer el sitio donde iba. El servidor da máximo 200 por vez; si bajó
 * más, se piden varios bloques.
 */
const MAXIMO_POR_PAGINA = 200
let refrescando = 0   // el pedido de lista que es un refresco en curso

async function refrescarEnElSitio(cuantas = ordenes.value.length) {
  const este = refrescando = ++pedidoLista
  const bloques  = Math.max(1, Math.ceil(cuantas / MAXIMO_POR_PAGINA))
  const per_page = bloques > 1 ? MAXIMO_POR_PAGINA : Math.max(1, Math.ceil(cuantas / 20)) * 20

  try {
    const params = parametrosDeLaLista()
    const respuestas = await Promise.all(
      Array.from({ length: bloques }, (_, i) => getOrdenes({ ...params, page: i + 1, per_page }, { silencioso: true }))
    )
    if (este !== pedidoLista) return

    // El sitio se mira ahora y no al empezar: mientras llegaba la respuesta
    // pudo seguir bajando, y devolverlo al de antes sería otro salto.
    await sinCorrerse(() => {
      ordenes.value = respuestas.flatMap(r => r.data.data ?? [])
      const ultima = respuestas.at(-1).data
      hasMore.value     = ultima.current_page < ultima.last_page
      currentPage.value = Math.ceil(ordenes.value.length / 20) || 1
    })
  } catch { /* se queda la lista que ya se veía */ }
  finally {
    if (refrescando === este) refrescando = 0
    if (este === pedidoLista) {
      loading.value = false
      loadingMore.value = false
      setupObserver()
    }
  }
}

function applyFilters() {
  showFilters.value = false
  currentPage.value = 1
  fetchOrdenes(1, false)
}

function clearFilters() {
  filtros.value = { estado: '', tienda_id: '', vendedor_id: '', desde: '', hasta: '', serie: '', atrasados: false }
  busqueda.value = ''
  showFilters.value = false
  currentPage.value = 1
  fetchOrdenes(1, false)
  setupObserver()
}

function seleccionarTienda(id) {
  filtros.value.tienda_id = id
  currentPage.value = 1
  fetchOrdenes(1, false)
  setupObserver()
}

// ── "¿Quisiste decir…?" ──────────────────────────────────────────────────────
// Si se buscó un nombre y no salió nada, los clientes con un nombre parecido
// ("Maira Gonsales" → "Mayra González"). Un número o una serie no es un nombre.
const sugerencias = ref([])

async function pedirSugerencias(encontradas) {
  const q = busqueda.value.trim()
  sugerencias.value = []
  if (encontradas > 0 || q.length < 3 || /\d/.test(q)) return
  try {
    const { data } = await getSugerenciasOrdenes(q)
    // Si mientras tanto escribió otra cosa, estas ya no le sirven.
    if (busqueda.value.trim() === q) sugerencias.value = (data ?? []).map(s => s.nombre)
  } catch {}
}

function usarSugerencia(nombre) {
  busqueda.value = nombre
  sugerencias.value = []
  buscar()
}

function buscar() {
  currentPage.value = 1
  fetchOrdenes(1, false)
  setupObserver()
}

// Búsqueda en vivo: espera a que el usuario deje de escribir (debounce) para
// no disparar una petición por cada tecla.
let searchTimer = null
watch(busqueda, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(buscar, 350)
})

async function loadMore() {
  // Con un refresco en curso no: al terminar pisaría la página recién traída.
  // El refresco vuelve a mirar el final de la lista cuando acaba.
  if (loadingMore.value || !hasMore.value || (refrescando && refrescando === pedidoLista)) return
  await fetchOrdenes(currentPage.value + 1, true)
}

const estadoLabel = (estado) => estadosOpts.find(e => e.value === estado)?.label ?? estado

// Por fecha de entrega: el backend deja fuera lo entregado y lo cancelado, y sin
// un estado escogido muestra lo que está en espera o atrasado.
function ordenPorEntrega() {
  return porEntregar.value ? { orden: 'entrega', sentido: sentidoEntrega.value } : {}
}

// Trae TODAS las páginas que coincidan con los filtros actuales y las exporta.
async function exportarExcelOrdenes() {
  if (exportando.value) return
  exportando.value = true
  try {
    const baseParams = {}
    if (filtros.value.estado)    baseParams.estado    = filtros.value.estado
    if (filtros.value.tienda_id) baseParams.tienda_id = filtros.value.tienda_id
    if (filtros.value.vendedor_id) baseParams.vendedor_id = filtros.value.vendedor_id
    if (filtros.value.desde)     baseParams.desde     = filtros.value.desde
    if (filtros.value.hasta)     baseParams.hasta     = filtros.value.hasta
    if (filtros.value.serie)     baseParams.serie     = filtros.value.serie
    if (filtros.value.atrasados) baseParams.atrasados = 1
    if (busqueda.value)          baseParams.search    = busqueda.value
    Object.assign(baseParams, ordenPorEntrega())

    let page = 1
    let lastPage = 1
    const todas = []
    do {
      const { data } = await getOrdenes({ ...baseParams, page })
      todas.push(...(data.data ?? []))
      lastPage = data.last_page ?? 1
      page++
    } while (page <= lastPage)

    if (!todas.length) {
      toast.error('No hay órdenes para exportar con los filtros actuales.')
      return
    }

    const filas = todas.map(o => ({
      'N° orden':         o.referencia ?? o.numero_orden ?? o.id,
      'Estado':           estadoLabel(o.estado),
      'Tipo':             o.tipo === 'restauracion' ? 'Restauración' : 'Venta',
      'Cliente':          o.cliente?.nombre ?? '',
      'Tienda':           o.tienda?.nombre ?? '',
      'Vendedor':         o.vendedor?.nombre ?? '',
      'Fecha':            fechaVenta(o) ? new Date(fechaVenta(o)).toLocaleDateString('es-CO') : '',
      'Entrega':          o.fecha_entrega && !['entregado', 'cancelado'].includes(o.estado)
                            ? new Date(o.fecha_entrega + 'T00:00:00').toLocaleDateString('es-CO') : '',
      'Valor total':      Number(o.valor_total) || 0,
      'Saldo pendiente':  Number(o.saldo_pendiente) || 0,
      'Atrasado':         o.atrasado ? 'Sí' : 'No',
    }))
    exportarExcel(filas, { nombreArchivo: 'ordenes_decasa', hoja: 'Órdenes' })
  } catch (e) {
    toast.error('No se pudo generar el Excel. Intenta de nuevo.')
  } finally {
    exportando.value = false
  }
}

function setupObserver() {
  if (observer) observer.disconnect()

  observer = new IntersectionObserver((entries) => {
    if (entries[0].isIntersecting && hasMore.value && !loadingMore.value) {
      loadMore()
    }
  }, { rootMargin: '200px' })

  nextTick(() => {
    if (sentinel.value) observer.observe(sentinel.value)
  })
}

/**
 * Fijar o soltar una orden. Se pinta de una y se reordena al confirmar: en
 * la lista paginada una fijada puede venir de otra pagina, asi que hay que
 * volver a pedirla para que suba de verdad.
 */
async function toggleFijada(o) {
  const antes = !!o.fijada
  o.fijada = !antes
  try {
    if (antes) await quitarFijada(o.id)
    else       await fijarOrden(o.id)
    // La orden sube arriba, pero la pantalla se queda donde estaba: fijar algo
    // no es motivo para mandar al usuario al principio de la lista.
    await refrescarEnElSitio()
  } catch {
    o.fijada = antes
    toast.error('No se pudo cambiar la fijacion.')
  }
}

function goToDetalle(id) {
  router.push({ name: 'orden-detalle', params: { id } })
}

// La fecha de la venta. En un borrador `created_at` es el día en que el
// vendedor lo empezó, no el día en que se cerró: mostrar esa sería contradecir
// el lugar que la orden ocupa en la lista, que va por la de confirmación.
function fechaVenta(o) {
  return o?.confirmada_en || o?.created_at
}

function formatFecha(dateStr) {
  if (!dateStr) return ''
  const d = new Date(dateStr)
  return d.toLocaleDateString('es-CO', { day: '2-digit', month: 'short' })
}

// La tarjeta dice la entrega en lo que está en espera o atrasado, que es lo que
// se entraba a mirar una por una (usuario, 2026-12-23), y en todo lo que salga
// al ordenar por fecha de entrega. Un separado ya dice en su chip que no tiene.
function muestraEntrega(o) {
  if (o.atrasado) return !!o.fecha_entrega
  // `undefined` = el servidor viejo todavía no la manda: no inventar "por definir".
  return (o.estado === 'pendiente_anticipo' || porEntregar.value)
    && !o.es_separado && o.fecha_entrega !== undefined
}

// Llega como 'Y-m-d'. Con el año cuando no es el de hoy: en diciembre, "15 ene"
// solo se presta para confundirse.
function formatEntrega(fecha) {
  const otroAnio = fecha.slice(0, 4) !== hoyBogota().slice(0, 4)
  return new Date(fecha + 'T00:00:00').toLocaleDateString('es-CO', {
    weekday: 'short', day: 'numeric', month: 'short', ...(otroAnio ? { year: 'numeric' } : {}),
  })
}

/**
 * ¿Esta orden llegó por compartirla, y no porque la vendiera uno?
 *
 * A un supervisor le salen todas, y marcarlas todas seria ruido: el aviso es
 * para el vendedor, que solo ve las suyas y las que le tocan.
 */
function esDeOtro(o) {
  return auth.esVendedorLimitado && o.vendedor_id && o.vendedor_id !== auth.usuario?.id
}

// Los pasos del taller salen del catalogo; el de despacho es propio de aqui.
const { cargar: cargarTipos, nombre: nombreProceso, clases: clasesProceso } = useTiposProceso()
const PASO_FIJO = {
  pendiente_despachador: { text: 'Lista p/ despacho', cls: 'bg-purple-100 text-purple-700' },
}
const PASO_LABEL = new Proxy({}, {
  get: (_, k) => PASO_FIJO[k] ?? { text: nombreProceso(String(k)), cls: clasesProceso(String(k)) },
})

function pasoInfo(paso) {
  return PASO_LABEL[paso] ?? null
}

const { listen } = useRealtime()

// ── Mensajes sin leer del chat de cada orden ────────────────────────────────
// Sale de los avisos sin leer de la persona (los de la campana): así se ve en
// la lista qué órdenes tienen algo por leer, sin abrir una por una. Se pone al
// día cuando cambia la campana (llegó un aviso o se marcó como visto).
const notif = useNotificacionesStore()
const chatsSinLeer = ref(sitio?.chats ?? {})
let pidiendoChats = false
async function cargarChatsSinLeer() {
  if (pidiendoChats) return
  pidiendoChats = true
  try {
    const { data } = await getChatsSinLeer()
    // La marca puede hacer más alta la tarjeta: que no empuje la lista.
    await sinCorrerse(() => { chatsSinLeer.value = data?.ordenes ?? {} })
  } catch { /* la marca es una ayuda: si falla, la lista sigue igual */ }
  finally { pidiendoChats = false }
}
watch(() => notif.noLeidas, () => cargarChatsSinLeer())

// Primero la altura, para quedar cerca (y por si esas órdenes ya no están), y
// después las tarjetas que se veían, cada una en su punto de la pantalla.
function volverAlSitio() {
  window.scrollTo({ top: sitio.y, behavior: 'instant' })
  sostener(sitio.vistas)
}

let desmontada = false

onMounted(async () => {
  cargarChatsSinLeer()
  cargarTipos()   // nombres y colores de los procesos
  loadVendedores()

  if (sitio?.ordenes) {
    volverAlSitio()
    setupObserver()
    loadTiendas()
    // Ya está donde iba; por debajo se pone al día, que en la orden pudo
    // haber cobrado, editado o cancelado algo.
    refrescarEnElSitio()
  } else {
    // El router no toca el scroll de esta pantalla (`restauraSolo`).
    window.scrollTo({ top: 0, behavior: 'instant' })
    await loadTiendas()
    if (sitio) {
      await refrescarEnElSitio(sitio.cuantas)
      if (!desmontada) volverAlSitio()
    } else {
      await fetchOrdenes(1, false)
      setupObserver()
    }
  }
  // Salió mientras cargaba: suscribirse ahora dejaría la escucha colgada.
  if (desmontada) return

  // Que otra persona mueva una orden no puede mandarte al principio de la
  // lista mientras estás mirando: se refresca por debajo, sin moverte.
  listen('ordenes', 'orden.actualizada', () => refrescarEnElSitio())
})

// Se apunta ANTES de salir: al desmontarse, la pantalla nueva ya puede haber
// movido el scroll y se guardaría el de ella.
onBeforeRouteLeave((to) => {
  const s = {
    clave:   claveDeLaLista(),
    salioA:  to.name,
    y:       window.scrollY,
    vistas:  mirar(),
    cuantas: ordenes.value.length,
  }
  try { sessionStorage.setItem(LLAVE_SITIO, JSON.stringify(s)) } catch {}
  dondeIba = {
    ...s,
    ordenes:     ordenes.value,
    page:        currentPage.value,
    hasMore:     hasMore.value,
    tiendas:     tiendas.value,
    showFilters: showFilters.value,
    chats:       chatsSinLeer.value,
  }
})

onUnmounted(() => {
  desmontada = true
  pedidoLista++   // lo que venga en camino ya no toca nada (ni el scroll de otra pantalla)
  if (observer) observer.disconnect()
  clearTimeout(searchTimer)
})
</script>

<template>
  <div ref="raiz" class="p-4 pantalla space-y-3 pb-8 [overflow-anchor:none]">
    <!-- Header -->
    <div class="flex flex-wrap items-center gap-2">
      <div class="flex items-center gap-2 flex-1">
        <BotonAtras />
        <h2 class="text-lg font-bold text-gray-800">Órdenes</h2>
      </div>
      <!-- Lo que se borró sigue a mano: el historial es del supervisor. -->
      <RouterLink
        v-if="auth.isSupervisor"
        :to="{ name: 'ordenes-eliminadas' }"
        title="Historial de órdenes eliminadas"
        class="text-sm text-gray-600 font-medium px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 transition-colors"
      >Eliminadas</RouterLink>
      <button
        @click="exportarExcelOrdenes"
        :disabled="exportando"
        title="Descargar Excel (todas las órdenes del filtro actual)"
        class="text-sm text-white font-medium px-3 py-1.5 rounded-lg bg-green-600 hover:bg-green-700 disabled:opacity-50 transition-colors"
      >
        <ArrowDownTrayIcon class="w-4 h-4 inline-block mr-1" />
        {{ exportando ? 'Generando...' : 'Excel' }}
      </button>
      <button
        @click="alternarPorEntregar"
        :title="porEntregar ? 'Volver al orden normal' : 'Ordenar por fecha de entrega lo que está en espera o atrasado'"
        :class="['text-sm font-medium px-3 py-1.5 rounded-lg border transition-colors',
          porEntregar
            ? 'bg-amber-500 text-white border-amber-500 hover:bg-amber-600'
            : 'text-amber-700 border-amber-200 hover:bg-amber-50']"
      >
        <CalendarIcon class="w-4 h-4 inline-block mr-1" />
        Fecha de entrega
      </button>
      <button
        @click="showFilters = !showFilters"
        class="relative text-sm text-blue-600 font-medium px-3 py-1.5 rounded-lg border border-blue-200 hover:bg-blue-50 transition-colors"
      >
        <XMarkIcon v-if="showFilters" class="w-4 h-4 inline-block mr-1" />
        <Cog6ToothIcon v-else class="w-4 h-4 inline-block mr-1" />
        {{ showFilters ? 'Cerrar' : 'Filtros' }}
        <span v-if="hayFiltros" class="absolute -top-1 -right-1 w-2.5 h-2.5 rounded-full bg-blue-600 ring-2 ring-white" title="Hay filtros puestos"></span>
      </button>
    </div>

    <div v-if="porEntregar" class="space-y-1.5">
      <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
        <button
          v-for="s in SENTIDOS_ENTREGA"
          :key="s.value"
          @click="cambiarSentido(s.value)"
          :class="['flex-1 py-1.5 text-[13px] font-medium rounded-lg transition-colors',
            sentidoEntrega === s.value ? 'bg-white shadow-sm text-amber-700' : 'text-gray-500']"
        >{{ s.label }}</button>
      </div>
      <p class="text-xs text-gray-500">
        {{ filtros.estado || filtros.atrasados || busqueda
          ? 'Ordenadas por fecha de entrega.'
          : 'En espera y atrasadas. Para las de otro estado, escógelo en Filtros.' }}
        Las que no tienen fecha van al final.
      </p>
    </div>

    <!-- Buscador -->
    <div class="relative">
      <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400" />
      <input
        v-model="busqueda"
        @keyup.enter="buscar"
        placeholder="Cliente, celular, 2567, R-1098, FV2-45..."
        class="w-full rounded-lg border border-gray-300 pl-10 pr-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
      />
    </div>

    <!-- Apartados: normales vs órdenes con descuento especial -->
    <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
      <button
        v-for="a in APARTADOS"
        :key="a.value"
        @click="seleccionarApartado(a.value)"
        :class="['flex-1 py-1.5 text-[13px] font-medium rounded-lg transition-colors whitespace-nowrap',
          filtros.serie === a.value
            ? (COLOR_APARTADO[a.value] ?? 'bg-white shadow-sm text-gray-800')
            : 'text-gray-500']"
      >{{ a.label }}</button>
    </div>

    <p v-if="filtros.serie === 'FV2'" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
      Órdenes con descuento especial. Llevan numeración FV2-N propia, no gastan
      consecutivo de orden y sí generan comisión.
    </p>

    <p v-if="filtros.serie === 'R'" class="text-xs text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg px-3 py-2">
      Restauraciones: trabajos sobre un mueble que ya es del cliente. Llevan
      numeración R-N propia, no gastan consecutivo de venta y sí generan
      comisión. Si la orden además lleva algo vendido, va con número normal.
    </p>

    <!-- Filtro rápido por tienda -->
    <div v-if="tiendas.length" class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide">
      <button
        @click="seleccionarTienda('')"
        :class="[
          'shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          filtros.tienda_id === ''
            ? 'bg-blue-600 text-white border-blue-600'
            : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400'
        ]"
      >
        Todas
      </button>
      <button
        v-for="t in tiendas"
        :key="t.id"
        @click="seleccionarTienda(t.id)"
        :class="[
          'shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          filtros.tienda_id === t.id
            ? 'bg-blue-600 text-white border-blue-600'
            : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400'
        ]"
      >
        {{ t.nombre }}
      </button>
    </div>

    <!-- Panel de filtros -->
    <div v-if="showFilters" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <!-- Estado -->
      <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Estado</label>
        <select
          v-model="estadoElegido"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option v-for="e in estadosOpts" :key="e.value" :value="e.value">{{ e.label }}</option>
        </select>
      </div>

      <!-- Tienda -->
      <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Tienda</label>
        <select
          v-model="filtros.tienda_id"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option value="">Todas</option>
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
        </select>
      </div>

      <!-- Vendedor: solo si hay de quién escoger (un independiente solo se ve a sí mismo) -->
      <div v-if="vendedores.length > 1">
        <label class="block text-xs font-medium text-gray-500 mb-1">Vendedor</label>
        <select
          v-model="filtros.vendedor_id"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option value="">Todos</option>
          <option v-for="v in vendedores" :key="v.id" :value="v.id">{{ v.nombre }}{{ v.activo ? '' : ' (inactivo)' }}</option>
        </select>
        <p class="text-[11px] text-gray-400 mt-1">Incluye las ventas que comparte con otro asesor.</p>
      </div>

      <!-- Fechas -->
      <div class="grid grid-cols-2 gap-2">
        <div>
          <label class="block text-xs font-medium text-gray-500 mb-1">Desde</label>
          <input
            v-model="filtros.desde"
            type="date"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
        </div>
        <div>
          <label class="block text-xs font-medium text-gray-500 mb-1">Hasta</label>
          <input
            v-model="filtros.hasta"
            type="date"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
        </div>
      </div>

      <!-- Botones -->
      <div class="flex gap-2">
        <button
          @click="clearFilters"
          class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2 text-sm font-semibold hover:bg-gray-200 transition-colors"
        >Limpiar</button>
        <button
          @click="applyFilters"
          class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 transition-colors"
        >Aplicar</button>
      </div>
    </div>

    <!-- Loading inicial -->
    <AppSpinner v-if="loading" />

    <!-- Empty state, con "¿Quisiste decir…?" si se buscó un nombre parecido -->
    <div v-else-if="ordenes.length === 0" class="space-y-3">
      <div v-if="sugerencias.length" class="bg-white rounded-xl shadow-sm p-4 space-y-2.5">
        <p class="text-sm text-gray-700">
          No hay órdenes de <span class="font-semibold">"{{ busqueda }}"</span>. ¿Quisiste decir…?
        </p>
        <div class="flex flex-wrap gap-2">
          <button
            v-for="s in sugerencias" :key="s" type="button"
            @click="usarSugerencia(s)"
            class="rounded-full border border-blue-200 bg-blue-50 px-3.5 py-2 text-sm font-medium text-blue-700 hover:bg-blue-100 active:bg-blue-200"
          >
            {{ s }}
          </button>
        </div>
      </div>
      <EmptyState
        v-else
        :message="busqueda ? 'No se encontraron órdenes.' : 'No hay órdenes registradas.'"
      />
    </div>

    <!-- Lista de órdenes -->
    <template v-else>
      <ul class="rejilla">
        <li
          v-for="o in ordenes"
          :key="o.id"
          :data-sitio="o.id"
          @click="goToDetalle(o.id)"
          :class="['rounded-xl shadow-sm p-4 cursor-pointer transition-colors active:bg-blue-100',
            o.fijada
              ? 'bg-blue-50 border-l-4 border-blue-500 hover:bg-blue-100'
              : 'bg-white hover:bg-blue-50']"
        >
          <div class="flex justify-between items-start gap-2">
            <div class="flex-1 min-w-0">
              <div class="flex items-center gap-2 mb-1 flex-wrap">
                <button
                  type="button"
                  @click.stop="toggleFijada(o)"
                  :class="['flex-shrink-0 transition-colors', o.fijada ? 'text-blue-600' : 'text-gray-300 hover:text-blue-500']"
                  :title="o.fijada ? 'Quitar de arriba' : 'Fijar arriba'"
                >
                  <MapPinSolid v-if="o.fijada" class="w-4 h-4" />
                  <MapPinIcon v-else class="w-4 h-4" />
                </button>
                <span class="font-semibold text-sm text-gray-800">{{ o.referencia ?? ('#' + (o.numero_orden ?? o.id)) }}</span>
                <!-- Cada serie dice lo suyo: antes cualquiera ponía "Descuento",
                     y una restauración no lo es. -->
                <span
                  v-if="o.serie === 'R'"
                  class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-700"
                >Restauración</span>
                <span
                  v-else-if="o.serie"
                  class="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700"
                >Descuento</span>
                <BadgeEstado :estado="o.estado" :entrega="o.entrega" />
                <!-- Mensajes del chat sin leer: rojo si me arrobaron -->
                <span
                  v-if="chatsSinLeer[o.id]"
                  :class="['text-xs font-semibold px-2 py-0.5 rounded-full flex items-center gap-1',
                    chatsSinLeer[o.id].mencion ? 'bg-red-600 text-white' : 'bg-blue-600 text-white']"
                  :title="chatsSinLeer[o.id].mencion ? 'Te preguntaron en el chat' : 'Mensajes sin leer en el chat'"
                >
                  <ChatBubbleLeftRightIcon class="w-3 h-3" />
                  {{ chatsSinLeer[o.id].total }}
                </span>
                <span
                  v-if="o.atrasado"
                  class="text-xs font-semibold px-2 py-0.5 rounded-full bg-red-100 text-red-700"
                >⚠︎ Atrasado</span>
                <span
                  v-if="o.es_separado && !['entregado', 'cancelado'].includes(o.estado)"
                  class="text-xs font-semibold px-2 py-0.5 rounded-full bg-violet-100 text-violet-700"
                  title="Pagó pero todavía no dice para cuándo"
                >Separado</span>
                <span
                  v-if="o.tipo === 'restauracion'"
                  class="text-xs font-semibold px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700"
                >Restauración</span>
              </div>
              <p class="text-sm text-gray-600 truncate">{{ o.cliente?.nombre }}</p>
              <p class="text-xs text-gray-400 mt-0.5 truncate">
                {{ [o.tienda?.nombre, o.vendedor?.nombre, formatFecha(fechaVenta(o))].filter(Boolean).join(' · ') }}
              </p>
              <!-- Una venta compartida le sale a todos los que cobran por ella.
                   Sin decir de quién es, a uno le aparecen ordenes que no
                   vendió y no entiende por qué están ahí. -->
              <p v-if="esDeOtro(o)" class="text-xs text-emerald-600 mt-0.5 font-medium">
                🤝 Compartida por {{ o.vendedor?.nombre }}
              </p>
              <p
                v-if="muestraEntrega(o)"
                :class="['text-xs font-semibold mt-1 flex items-center gap-1',
                  o.atrasado ? 'text-red-600' : o.fecha_entrega ? 'text-blue-700' : 'text-amber-700']"
              >
                <CalendarIcon class="w-3.5 h-3.5 flex-shrink-0" />
                <template v-if="o.atrasado">Era para el {{ formatEntrega(o.fecha_entrega) }}</template>
                <template v-else-if="o.fecha_entrega">Entrega: {{ formatEntrega(o.fecha_entrega) }}</template>
                <template v-else>Entrega por definir</template>
              </p>
              <span
                v-if="o.paso_produccion_actual && pasoInfo(o.paso_produccion_actual)"
                :class="['inline-block mt-1.5 text-xs font-semibold px-2 py-0.5 rounded-full', pasoInfo(o.paso_produccion_actual).cls]"
              >
                En producción: {{ pasoInfo(o.paso_produccion_actual).text }}
              </span>
            </div>
            <div class="text-right flex-shrink-0">
              <!-- Restauración compartida: con qué almacén o con quién. -->
              <p v-if="restauracionCompartidaCon(o)"
                 class="text-[10px] font-semibold text-indigo-700 bg-indigo-50 border border-indigo-100 rounded px-1.5 py-0.5 mb-1 max-w-[9rem] truncate ml-auto"
                 :title="'Compartida con ' + restauracionCompartidaCon(o)">
                Compartida con {{ restauracionCompartidaCon(o) }}
              </p>
              <p class="text-sm font-semibold text-gray-700"><MoneyDisplay :amount="o.valor_total" /></p>
              <p
                v-if="o.saldo_pendiente > 0"
                class="text-xs font-medium text-red-500 mt-0.5"
              >
                Resta <MoneyDisplay :amount="o.saldo_pendiente" />
              </p>
              <p v-else class="text-xs font-medium text-green-500 mt-0.5">Pagada</p>
            </div>
          </div>
        </li>
      </ul>

      <!-- Sentinel para scroll infinito -->
      <div ref="sentinel" class="py-4 text-center">
        <div v-if="loadingMore" class="flex items-center gap-2 text-sm text-gray-400"><IconoS class="w-4 h-4" />Cargando más...</div>
        <div v-else-if="!hasMore" class="text-xs text-gray-300">No hay más órdenes.</div>
      </div>
    </template>
  </div>
</template>
