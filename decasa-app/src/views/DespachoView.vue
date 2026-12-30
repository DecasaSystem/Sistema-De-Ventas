<script setup>
import Buscador from '@/components/common/Buscador.vue'
import AvisoFiltrosBusqueda from '@/components/common/AvisoFiltrosBusqueda.vue'
import { useBusquedaAmpliada } from '@/composables/useBusquedaAmpliada'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import { hoyBogota } from '@/utils/fechas'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useVisorFoto } from '@/composables/useVisorFoto'
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useRouter } from 'vue-router'
import { useDespachoStore } from '@/stores/despacho'
import { useDespachoSocket } from '@/composables/useDespachoSocket'
import { asignar, asignados, historialDespacho, detalleDespacho, camiones as getCamiones, crearCamion, actualizarCamion, listarRutas, crearRuta, actualizarRuta, eliminarRuta as apiEliminarRuta, agregarOrdenARuta, quitarOrdenDeRuta, fijarFleteViaje, reordenarRuta, enviarRuta, reprogramarRuta as apiReprogramarRuta } from '@/api/despacho'
import { useToast } from '@/composables/useToast'
import { ChevronDownIcon, XMarkIcon, ArrowTopRightOnSquareIcon, TruckIcon, PencilSquareIcon, CheckIcon, TrashIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import DespachoCard from '@/components/despacho/DespachoCard.vue'
import { descargarHojaRuta, descargarOrdenesEntregaRuta } from '@/api/despacho'
import OrdenEntregaVistaPrevia from '@/components/despacho/OrdenEntregaVistaPrevia.vue'
import { DocumentTextIcon } from '@heroicons/vue/24/outline'
import ProductosParaRuta from '@/components/despacho/ProductosParaRuta.vue'
import FleteDelViaje from '@/components/despacho/FleteDelViaje.vue'
import NotaParada from '@/components/despacho/NotaParada.vue'
import NotaConductor from '@/components/despacho/NotaConductor.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import ColaCamionesModal from '@/components/despacho/ColaCamionesModal.vue'
import RegresarAlTallerModal from '@/components/produccion/RegresarAlTallerModal.vue'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import RecogidasPendientes from '@/components/despacho/RecogidasPendientes.vue'
import { confirmar } from '@/composables/useConfirmar'

const router   = useRouter()
const despacho = useDespachoStore()
const socket   = useDespachoSocket()
const toast    = useToast()

const tab = ref('pendientes')

// Selección de órdenes
const seleccionadas = ref(new Map()) // ordenId → posicion (1-indexed)

// Qué productos de cada orden van en el camión: { [ordenId]: { [itemId]: cantidad } }.
// Por defecto todo lo que se pueda entregar hoy; se desmarca lo que no.
const lineasPorOrden = ref({})

function lineasPorDefecto(orden) {
  const l = {}
  for (const i of orden.items ?? []) {
    if (i.entregable && (i.pendiente_entregar ?? 0) > 0) l[i.id] = i.pendiente_entregar
  }
  return l
}
function lineasDe(orden) {
  if (!lineasPorOrden.value[orden.id]) lineasPorOrden.value[orden.id] = lineasPorDefecto(orden)
  return lineasPorOrden.value[orden.id]
}
// Lo marcado se guarda la primera vez que se pinta la orden. Si la cola se
// recarga y la orden cambió —un producto que ya salió del taller, otro que
// volvió—, lo guardado deja de servir: se vuelve a lo de por defecto.
watch(() => despacho.cola, (cola) => {
  const vigentes = {}
  for (const o of cola) {
    const guardadas = lineasPorOrden.value[o.id]
    if (!guardadas) continue
    const defecto = lineasPorDefecto(o)
    const sigueValida = Object.keys(guardadas).length > 0
      && Object.keys(guardadas).every(id => defecto[id] !== undefined)
    if (sigueValida) vigentes[o.id] = guardadas
  }
  lineasPorOrden.value = vigentes
})
// ── Flete de los viajes extra ────────────────────────────────────────────────
// Usuario, 2026-12-10: el flete de Nueva orden cubre el primer viaje; desde el
// segundo, cada viaje cobra el suyo. Arranca con el de la orden
// (flete_sugerido, lo calcula el servidor) y Despacho lo cambia o lo deja en
// $0. Ver FleteDeViaje en el servidor.
const fletePorOrden = ref({})
// La nota para el conductor de lo que se está armando: { [orden_id]: texto }.
const notaPorOrden = ref({})
/** ¿La orden ya tuvo una entrega? Entonces este viaje es uno extra. */
function esViajeExtra(orden) {
  return (orden.entrega?.entregados ?? 0) > 0
}
function fleteDe(orden) {
  return fletePorOrden.value[orden.id] ?? Number(orden.flete_sugerido ?? 0)
}
/** Lo que va en la petición: solo en los viajes extra. */
function fleteParaEnviar(orden) {
  return esViajeExtra(orden) ? Math.round(Number(fleteDe(orden)) || 0) : undefined
}

function notaParaEnviar(orden) {
  return notaPorOrden.value[orden.id]?.trim() || undefined
}

function tieneEntregables(orden) {
  return Object.keys(lineasPorDefecto(orden)).length > 0
}
function comoLista(lineas) {
  return Object.entries(lineas ?? {}).filter(([, c]) => Number(c) > 0)
    .map(([id, c]) => ({ orden_item_id: Number(id), cantidad: Number(c) }))
}
/** "2 de 3 productos" para un renglón de ruta. */
function resumenLineas(item) {
  const lineas = (item.lineas ?? []).filter(l => l.resultado !== 'devuelto')
  const total  = (item.orden?.items ?? []).filter(i => !i.devuelto_en).length
  if (!lineas.length || !total) return null
  const nombres = lineas.map(l => {
    const it = (item.orden?.items ?? []).find(i => i.id === l.orden_item_id)
    return it ? (it.producto?.nombre || it.nombre_custom) : null
  }).filter(Boolean)
  return { n: lineas.length, total, parcial: lineas.length < total, nombres }
}

const ordenesSeleccionadas = computed(() =>
  despacho.cola.filter(o => seleccionadas.value.has(o.id))
)

const haySeleccionadas = computed(() => seleccionadas.value.size > 0)

const totalSaldoSeleccionado = computed(() =>
  ordenesSeleccionadas.value.reduce((sum, o) => sum + (parseFloat(o.saldo_pendiente) || 0), 0)
)

const mostrarModalCamion = ref(false)
const asignando = ref(false)

// ── Devolver una pieza al taller antes de que salga ────────────────────────
// Se olvidó algo, se equivocaron, o se dañó a último momento. Vuelve solo el
// producto con el problema, y solo se rehacen los pasos que hagan falta.
const retorno = ref(null)   // { produccion_id, nombre }

function abrirRetorno(item) {
  retorno.value = {
    produccionId: item.produccion_id,
    nombre: item.producto?.nombre || item.nombre_custom || 'Producto',
  }
}

async function trasDevolverAlTaller() {
  // La pieza dejó de estar lista: la cola y lo marcado para el camión se
  // recalculan desde el servidor, que es quien sabe qué quedó entregable.
  seleccionadas.value = new Map()
  lineasPorOrden.value = {}
  await despacho.refrescar()
}

function toggleSeleccion(ordenId) {
  if (seleccionadas.value.has(ordenId)) {
    // Quitar
    const pos = seleccionadas.value.get(ordenId)
    seleccionadas.value.delete(ordenId)
    // Re-indexar posiciones después de la removida
    for (const [id, p] of seleccionadas.value) {
      if (p > pos) {
        seleccionadas.value.set(id, p - 1)
      }
    }
  } else {
    seleccionadas.value.set(ordenId, seleccionadas.value.size + 1)
  }
  // Crear un nuevo Map para reactividad
  seleccionadas.value = new Map(seleccionadas.value)
}

function abrirAsignar() {
  if (!haySeleccionadas.value) return
  mostrarModalCamion.value = true
}

async function confirmarAsignacion({ camion, fecha, nombre_ruta, instrucciones }) {
  asignando.value = true
  mostrarModalCamion.value = false
  try {
    const ordenes = ordenesSeleccionadas.value.map(o => ({
      orden_id: o.id,
      posicion: seleccionadas.value.get(o.id),
      // Sin la lista de productos, o si aquí no hay nada que marcar (datos
      // viejos de la cola), se manda sin líneas: el servidor mira la base y
      // sube todo lo que se pueda entregar, o dice qué orden no tiene nada.
      lineas:   o.items && tieneEntregables(o) ? comoLista(lineasDe(o)) : undefined,
      flete:    fleteParaEnviar(o),
      nota:     notaParaEnviar(o),
    }))
    const vacia = ordenesSeleccionadas.value.find((o, i) => ordenes[i].lineas && !ordenes[i].lineas.length)
    if (vacia) {
      const num = vacia.referencia ?? `#${vacia.numero_orden ?? vacia.id}`
      toast.error(`La orden ${num} (${vacia.cliente?.nombre ?? 'sin cliente'}) no tiene ningún producto marcado para el camión.`)
      asignando.value = false
      mostrarModalCamion.value = true
      return
    }
    await asignar({ camion_id: camion.id, fecha_despacho: fecha, nombre_ruta, instrucciones, ordenes })
    const nombreCamion = camion.nombre ?? `Camión ${camion.id}`
    toast.success(`Despacho asignado a ${nombreCamion} — ${camion.conductor?.nombre}`)
    notaPorOrden.value = {}
    seleccionadas.value = new Map()
    await despacho.refrescar()
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al asignar')
  } finally {
    asignando.value = false
  }
}

function verDetalle(ordenId) {
  router.push({ name: 'orden-detalle', params: { id: ordenId } })
}

// ── Camiones ─────────────────────────────────────────────────────────────────
const camionesList    = ref([])
const editandoCamion  = ref(null)  // { id, nombre, placa, conductor_id }
const guardandoCamion = ref(false)
const mostrarFormNuevo = ref(false)
const formNuevo        = ref({ nombre: '', placa: '', conductor_id: '' })
const creandoCamion    = ref(false)

async function cargarCamiones() {
  try {
    const { data } = await getCamiones()
    camionesList.value = data
  } catch {}
}

function abrirEditCamion(c) {
  editandoCamion.value = { id: c.id, nombre: c.nombre ?? '', placa: c.placa ?? '', conductor_id: c.conductor_id ?? '' }
}

async function crearNuevoCamion() {
  creandoCamion.value = true
  try {
    await crearCamion({
      nombre:       formNuevo.value.nombre       || null,
      placa:        formNuevo.value.placa         || null,
      conductor_id: formNuevo.value.conductor_id || null,
    })
    formNuevo.value      = { nombre: '', placa: '', conductor_id: '' }
    mostrarFormNuevo.value = false
    await cargarCamiones()
    toast.success('Camión creado')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al crear camión')
  } finally {
    creandoCamion.value = false
  }
}

async function guardarCamion() {
  if (!editandoCamion.value) return
  guardandoCamion.value = true
  try {
    await actualizarCamion(editandoCamion.value.id, {
      nombre:       editandoCamion.value.nombre       || null,
      placa:        editandoCamion.value.placa         || null,
      conductor_id: editandoCamion.value.conductor_id || null,
    })
    editandoCamion.value = null
    await cargarCamiones()
    toast.success('Camión actualizado')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al guardar')
  } finally {
    guardandoCamion.value = false
  }
}

// conductores disponibles para asignar al camión
const conductoresDisponibles = ref([])
const nombresConductores = computed(() => camionesList.value.map(c => c.conductor?.nombre))
async function cargarConductores() {
  try {
    const { conductores } = await import('@/api/despacho')
    const { data } = await conductores()
    conductoresDisponibles.value = data
  } catch {}
}

// ── Reprogramar ruta atrasada ─────────────────────────────────────────────────
const reprogramando    = ref(null)   // { despacho_id, nueva_fecha }
const guardandoFecha   = ref(false)

function abrirReprogramar(grupo) {
  reprogramando.value = {
    despacho_id: grupo.despacho_id,
    nueva_fecha: hoyBogota(),
  }
}

async function confirmarReprogramar() {
  if (!reprogramando.value) return
  guardandoFecha.value = true
  try {
    await apiReprogramarRuta(reprogramando.value.despacho_id, { fecha_despacho: reprogramando.value.nueva_fecha })
    toast.success('Ruta reprogramada y conductor notificado')
    reprogramando.value = null
    await cargarAsignadosFiltrados()
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al reprogramar')
  } finally {
    guardandoFecha.value = false
  }
}

function esAtrasada(grupo) {
  const fecha = grupo[0]?.despacho?.fecha_despacho
  if (!fecha) return false
  const hoy = hoyBogota()
  return String(fecha).slice(0, 10) < hoy && grupo[0]?.despacho?.estado === 'asignado'
}

// ── Asignados con filtros ────────────────────────────────────────────────────
const asignadosFiltrados    = ref([])
const cargandoAsignados     = ref(false)
const filtrosAsignados      = ref({ camion_id: '', desde: '', hasta: '' })

async function cargarAsignadosFiltrados() {
  cargandoAsignados.value = true
  try {
    const params = {}
    if (filtrosAsignados.value.camion_id) params.camion_id = filtrosAsignados.value.camion_id
    if (filtrosAsignados.value.desde) params.desde = filtrosAsignados.value.desde
    if (filtrosAsignados.value.hasta) params.hasta = filtrosAsignados.value.hasta
    const { data } = await asignados(params)
    asignadosFiltrados.value = data
  } catch {} finally {
    cargandoAsignados.value = false
  }
}

function limpiarFiltrosAsignados() {
  filtrosAsignados.value = { camion_id: '', desde: '', hasta: '' }
  cargarAsignadosFiltrados()
}

const hayFiltrosAsignados = computed(() =>
  filtrosAsignados.value.camion_id || filtrosAsignados.value.desde || filtrosAsignados.value.hasta
)

// ── Historial ────────────────────────────────────────────────────────────────
const historial = ref([])
const cargandoHistorial = ref(false)
const filtrosHistorial = ref({ camion_id: '', desde: '', hasta: '', conductor: '' })
useFiltrosRecordados('despacho', { tab, filtrosAsignados, filtrosHistorial })
const historialPaginacion = ref(null)
const detalleExpandido = ref(null)
const detalleExpandidoAsignado = ref(null)
const cargandoDetalle = ref(false)
const cargandoDetalleAsignado = ref(false)

// Se busca al conductor; el camión y las fechas pueden esconder sus viajes.
const conductorBuscado = computed(() => filtrosHistorial.value.conductor)
const filtrosPuestos = computed(() => {
  const f = filtrosHistorial.value
  const dia = (d) => d.split('-').reverse().join('/')
  return [
    f.camion_id && (camionesList.value.find(c => c.id === f.camion_id)?.nombre ?? `Camión ${f.camion_id}`),
    f.desde && 'Desde ' + dia(f.desde),
    f.hasta && 'Hasta ' + dia(f.hasta),
  ].filter(Boolean)
})
const { ampliada, pedir } = useBusquedaAmpliada(conductorBuscado, filtrosPuestos)

function quitarFiltrosHistorial() {
  filtrosHistorial.value = { camion_id: '', desde: '', hasta: '', conductor: filtrosHistorial.value.conductor }
  cargarHistorial()
}

let pedidoHistorial = 0   // al escribir rápido, la respuesta vieja se bota
/** @param {number} page  Otra página de lo mismo que se está viendo. */
async function cargarHistorial(page = null) {
  const mio = ++pedidoHistorial
  cargandoHistorial.value = true
  try {
    const f = filtrosHistorial.value
    const params = {}
    if (page) params.page = page
    if (f.conductor.trim()) params.conductor = f.conductor.trim()
    const puestos = {}
    if (f.camion_id) puestos.camion_id = f.camion_id
    if (f.desde) puestos.desde = f.desde
    if (f.hasta) puestos.hasta = f.hasta
    const { data } = await pedir(
      (sinFiltros) => historialDespacho(sinFiltros ? params : { ...params, ...puestos }),
      { sigue: !!page, vigente: () => mio === pedidoHistorial },
    )
    if (mio !== pedidoHistorial) return
    historial.value = data.data
    historialPaginacion.value = {
      current: data.current_page,
      last: data.last_page,
      total: data.total,
      next: data.next_page_url,
      prev: data.prev_page_url,
    }
  } catch {} finally {
    if (mio === pedidoHistorial) cargandoHistorial.value = false
  }
}

// ── Rutas (borradores) ────────────────────────────────────────────────────────
const rutas            = ref([])
const cargandoRutas    = ref(false)
const mostrarFormRuta  = ref(false)
const formRuta         = ref({ nombre_ruta: '', fecha_despacho: '', instrucciones: '' })
const creandoRuta      = ref(false)
// Guardan el id de lo que se está procesando, no un booleano: con varias rutas
// en pantalla hay que saber en cuál poner el spinner.
const borrandoRutaId   = ref(null)
const quitandoItemId   = ref(null)
const agregandoOrdenId = ref(null)
const editandoRuta     = ref(null)   // { id, nombre_ruta, fecha_despacho, instrucciones }
const guardandoRuta    = ref(false)

// ruta cuyo selector de "agregar orden" está abierto
const rutaAgregando    = ref(null)
// ruta cuyo modal "cerrar y enviar" está abierto
const rutaEnviando        = ref(null)
const camionEnvio         = ref('')
const editNombreRuta      = ref('')
const editInstrucciones   = ref('')
const enviandoRuta        = ref(false)

async function cargarRutas() {
  cargandoRutas.value = true
  try {
    const { data } = await listarRutas()
    rutas.value = data
  } catch {} finally {
    cargandoRutas.value = false
  }
}

function abrirEditRuta(ruta) {
  editandoRuta.value = {
    id:             ruta.id,
    nombre_ruta:    ruta.nombre_ruta    ?? '',
    fecha_despacho: ruta.fecha_despacho ? String(ruta.fecha_despacho).slice(0, 10) : '',
    instrucciones:  ruta.instrucciones  ?? '',
  }
}

async function guardarEditRuta() {
  if (!editandoRuta.value) return
  guardandoRuta.value = true
  try {
    const { data } = await actualizarRuta(editandoRuta.value.id, {
      nombre_ruta:    editandoRuta.value.nombre_ruta    || null,
      fecha_despacho: editandoRuta.value.fecha_despacho || null,
      instrucciones:  editandoRuta.value.instrucciones  || null,
    })
    const ruta = rutas.value.find(r => r.id === editandoRuta.value.id)
    if (ruta) {
      ruta.nombre_ruta    = data.nombre_ruta
      ruta.fecha_despacho = data.fecha_despacho
      ruta.instrucciones  = data.instrucciones
    }
    editandoRuta.value = null
    toast.success('Ruta actualizada')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al guardar')
  } finally {
    guardandoRuta.value = false
  }
}

async function borrarRuta(ruta) {
  if (!await confirmar(`¿Eliminar la ruta "${ruta.nombre_ruta || 'sin nombre'}"? Las órdenes volverán a la cola${ruta.items?.some(i => i.nota) ? ' y se pierden las notas de las paradas' : ''}.`, { boton: 'Eliminar ruta', tono: 'peligro' })) return
  if (borrandoRutaId.value) return
  borrandoRutaId.value = ruta.id
  try {
    await apiEliminarRuta(ruta.id)
    rutas.value = rutas.value.filter(r => r.id !== ruta.id)
    await despacho.refrescar()
    toast.success('Ruta eliminada')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al eliminar')
  } finally {
    borrandoRutaId.value = null
  }
}

async function crearNuevaRuta() {
  if (!formRuta.value.nombre_ruta.trim() || !formRuta.value.fecha_despacho) return
  creandoRuta.value = true
  try {
    const { data } = await crearRuta({
      nombre_ruta:    formRuta.value.nombre_ruta.trim(),
      fecha_despacho: formRuta.value.fecha_despacho,
      instrucciones:  formRuta.value.instrucciones.trim() || null,
    })
    rutas.value.unshift(data)
    formRuta.value     = { nombre_ruta: '', fecha_despacho: '', instrucciones: '' }
    mostrarFormRuta.value = false
    toast.success('Ruta creada')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al crear ruta')
  } finally {
    creandoRuta.value = false
  }
}

// Órdenes de la cola que NO están ya en ninguna ruta
function colaDisponible(ruta) {
  const idsEnRutas = new Set(
    rutas.value.flatMap(r => r.items?.map(i => i.orden_id) ?? [])
  )
  return despacho.cola.filter(o => !idsEnRutas.has(o.id))
}

// En el panel de la ruta se marca qué va antes de agregar.
const ordenAbriendo = ref(null)

async function agregarOrden(ruta, orden) {
  if (agregandoOrdenId.value) return
  const lineas = orden.items && tieneEntregables(orden) ? comoLista(lineasDe(orden)) : undefined
  if (lineas && !lineas.length) { toast.error('Marca al menos un producto para el camión.'); return }
  agregandoOrdenId.value = orden.id
  try {
    const { data } = await agregarOrdenARuta(ruta.id, { orden_id: orden.id, lineas, flete: fleteParaEnviar(orden), nota: notaParaEnviar(orden) })
    ruta.items = [...(ruta.items ?? []), data]
    // quitar de la cola local
    despacho.quitarDeCola(orden.id)
    delete notaPorOrden.value[orden.id]
    // El panel se cierra al confirmar, no al hacer clic: así el spinner de la
    // fila se alcanza a ver y si falla la lista sigue ahí para reintentar.
    rutaAgregando.value = null
    toast.success('Orden agregada a la ruta')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al agregar orden')
  } finally {
    agregandoOrdenId.value = null
  }
}

/** El flete del viaje que todavía no está en el saldo de la orden (se suma al entregar). */
function fleteSinCobrar(item) {
  return Math.max(0, (Number(item.flete) || 0) - (Number(item.flete_cobrado) || 0))
}
/** Lo que se cobra en esa parada: el saldo más el flete del viaje extra. */
function saldoConFlete(item) {
  return (parseFloat(item.orden?.saldo_pendiente) || 0) + fleteSinCobrar(item)
}
/** Lo que de verdad entra en la ruta: en una entrega parcial no se cobra hoy. */
function cobraHoy(item) {
  return item.es_parcial ? 0 : saldoConFlete(item)
}
// Cambiar el flete de una parada ya en la ruta (se equivocaron, o el viaje
// extra resultó ser por la fábrica y va en $0).
const editandoFleteId = ref(null)
const fleteEditado    = ref(0)
const guardandoFlete  = ref(false)
function editarFlete(item) {
  editandoFleteId.value = item.id
  fleteEditado.value    = Number(item.flete) || 0
}
async function guardarFlete(item) {
  if (guardandoFlete.value) return
  guardandoFlete.value = true
  try {
    const { data } = await fijarFleteViaje(item.id, Math.round(Number(fleteEditado.value) || 0))
    item.flete = data.flete
    editandoFleteId.value = null
    toast.success('Flete del viaje guardado')
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar el flete')
  } finally {
    guardandoFlete.value = false
  }
}

async function quitarOrden(ruta, item) {
  if (item.nota && !await confirmar(`¿Quitar a ${item.orden?.cliente?.nombre ?? 'esta orden'} de la ruta? Se pierde la nota: "${item.nota}"`, { boton: 'Quitar', tono: 'aviso' })) return
  if (quitandoItemId.value) return
  quitandoItemId.value = item.id
  try {
    await quitarOrdenDeRuta(ruta.id, item.id)
    ruta.items = ruta.items.filter(i => i.id !== item.id)
    // re-numerar posiciones locales
    ruta.items.forEach((it, idx) => { it.posicion = idx + 1 })
    // devolver a la cola local
    await despacho.refrescar()
    toast.success('Orden devuelta a la cola')
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al quitar orden')
  } finally {
    quitandoItemId.value = null
  }
}

async function subirOrden(ruta, idx) {
  if (idx === 0) return
  const items = [...ruta.items]
  ;[items[idx - 1], items[idx]] = [items[idx], items[idx - 1]]
  items.forEach((it, i) => { it.posicion = i + 1 })
  ruta.items = items
  await reordenarRuta(ruta.id, { items: items.map(i => ({ id: i.id, posicion: i.posicion })) })
}

async function bajarOrden(ruta, idx) {
  if (idx >= ruta.items.length - 1) return
  const items = [...ruta.items]
  ;[items[idx], items[idx + 1]] = [items[idx + 1], items[idx]]
  items.forEach((it, i) => { it.posicion = i + 1 })
  ruta.items = items
  await reordenarRuta(ruta.id, { items: items.map(i => ({ id: i.id, posicion: i.posicion })) })
}

async function confirmarEnvioRuta() {
  if (!camionEnvio.value || !rutaEnviando.value) return
  enviandoRuta.value = true
  try {
    await enviarRuta(rutaEnviando.value.id, {
      camion_id:     camionEnvio.value,
      nombre_ruta:   editNombreRuta.value.trim()    || null,
      instrucciones: editInstrucciones.value.trim() || null,
    })
    toast.success('Ruta enviada al conductor')
    rutaEnviando.value = null
    camionEnvio.value  = ''
    await Promise.all([cargarRutas(), despacho.refrescar()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error al enviar ruta')
  } finally {
    enviandoRuta.value = false
  }
}

// La hoja de ruta para imprimir y darle al conductor.
const imprimiendoRuta = ref(null)
async function imprimirHojaRuta(despachoId) {
  if (imprimiendoRuta.value) return
  imprimiendoRuta.value = despachoId
  try {
    const response = await descargarHojaRuta(despachoId)
    const blob = new Blob([response.data], { type: 'application/pdf' })
    const url  = window.URL.createObjectURL(blob)
    if (!window.open(url, '_blank')) toast.error('El navegador bloqueó la ventana del PDF.')
    setTimeout(() => window.URL.revokeObjectURL(url), 10000)
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo generar la hoja de ruta')
  } finally {
    imprimiendoRuta.value = null
  }
}

// ── Orden de entrega de cada orden, con vista previa ─────────────────────────
// En la cola sale con lo marcado para el camión (por defecto, lo que está
// listo: lo del taller queda como pendiente); en una ruta o un despacho
// activo, con lo que se cargó en ese viaje.
const vistaPrevia = ref(null)   // { ordenId, entregaId, lineas, contexto }

function ordenEntregaDeCola(orden) {
  let lineas = null
  if (orden.items && tieneEntregables(orden)) {
    lineas = comoLista(lineasDe(orden))
    if (!lineas.length) { toast.error('Marca al menos un producto para el camión.'); return }
  }
  vistaPrevia.value = { ordenId: orden.id, entregaId: null, lineas, contexto: orden.cliente?.nombre ?? '' }
}

function ordenEntregaDeParada(item, nombreRuta) {
  vistaPrevia.value = {
    ordenId: item.orden_id ?? item.orden?.id,
    entregaId: item.id,
    lineas: null,
    contexto: [nombreRuta, item.posicion ? `parada ${item.posicion}` : null].filter(Boolean).join(' · '),
  }
}

// Todas las órdenes de entrega de la ruta en un PDF, una por hoja, para
// imprimirlas de una vez antes de cargar el camión.
const descargandoOrdenesRuta = ref(null)
async function descargarOrdenesDeRuta(despachoId, nombre) {
  if (!despachoId || descargandoOrdenesRuta.value) return
  descargandoOrdenesRuta.value = despachoId
  try {
    const res = await descargarOrdenesEntregaRuta(despachoId)
    const url = window.URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
    const a   = document.createElement('a')
    a.href     = url
    a.download = `ordenes-entrega-${(nombre || `ruta-${despachoId}`).toLowerCase().replace(/[^a-z0-9]+/g, '-')}.pdf`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => window.URL.revokeObjectURL(url), 10000)
  } catch (e) {
    let msg = null
    try { msg = JSON.parse(await e.response?.data?.text?.())?.message } catch {}
    toast.error(msg || 'No se pudieron generar las órdenes de entrega')
  } finally {
    descargandoOrdenesRuta.value = null
  }
}

function fmtFechaCorta(f) {
  if (!f) return ''
  return new Date(f + 'T12:00:00').toLocaleDateString('es-CO', { weekday: 'short', day: 'numeric', month: 'short' })
}

function fmtDinero(n) {
  return Number(n || 0).toLocaleString('es-CO')
}

const { abrirFoto } = useVisorFoto()

async function toggleDetalle(despachoId) {
  if (detalleExpandido.value?.id === despachoId) {
    detalleExpandido.value = null
    return
  }
  cargandoDetalle.value = true
  try {
    const { data } = await detalleDespacho(despachoId)
    detalleExpandido.value = data
  } catch {} finally {
    cargandoDetalle.value = false
  }
}

async function toggleDetalleAsignado(grupo) {
  const despachoId = grupo[0]?.despacho_id
  if (!despachoId) return
  if (detalleExpandidoAsignado.value?.id === despachoId) {
    detalleExpandidoAsignado.value = null
    return
  }
  cargandoDetalleAsignado.value = true
  try {
    const { data } = await detalleDespacho(despachoId)
    detalleExpandidoAsignado.value = data
  } catch {} finally {
    cargandoDetalleAsignado.value = false
  }
}

function cargarPagina(page) {
  if (!page || page < 1 || page > (historialPaginacion.value?.last ?? 1)) return
  cargarHistorial(page)
}

function formatFecha(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  return d.toLocaleDateString('es-CO', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function fotoUrl(url) {
  if (!url) return ''
  if (url.startsWith('http')) return url
  return url
}

onMounted(async () => {
  await Promise.all([
    despacho.refrescar().then(() => socket.conectar()),
    cargarCamiones(), cargarConductores(), cargarAsignadosFiltrados(), cargarRutas(),
  ])
  // Se volvió con Historial abierto: el watch de `tab` no se entera.
  if (tab.value === 'historial') cargarHistorial()
})

watch(tab, (t) => {
  if (t === 'asignados') cargarAsignadosFiltrados()
  if (t === 'historial') cargarHistorial()
  if (t === 'camiones')  cargarCamiones()
  if (t === 'rutas')     cargarRutas()
})

onBeforeUnmount(() => {
  socket.desconectar()
})
</script>

<template>
  <div class="p-4 pantalla space-y-4">
    <!-- Header -->
    <div class="flex items-center justify-between">
      <div class="flex items-center gap-2">
        <BotonAtras />
        <h1 class="text-xl font-bold text-gray-900">Despacho</h1>
      </div>
      <span v-if="despacho.ordenesPendientes > 0" class="text-sm text-gray-500">
        {{ despacho.ordenesPendientes }} pendiente(s)
      </span>
    </div>

    <!-- Tabs -->
    <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
      <button
        @click="tab = 'pendientes'"
        class="flex-1 py-2 text-sm font-medium rounded-lg transition-colors"
        :class="tab === 'pendientes' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500'"
      >
        Cola ({{ despacho.cola.length }})
      </button>
      <button
        @click="tab = 'asignados'"
        class="flex-1 py-2 text-sm font-medium rounded-lg transition-colors"
        :class="tab === 'asignados' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500'"
      >
        Activos
      </button>
      <button
        @click="tab = 'rutas'"
        class="flex-1 py-2 text-sm font-medium rounded-lg transition-colors relative"
        :class="tab === 'rutas' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500'"
      >
        Rutas
        <span v-if="rutas.length > 0" class="absolute -top-1 -right-1 w-4 h-4 bg-amber-500 text-white text-[10px] font-bold rounded-full flex items-center justify-center">{{ rutas.length }}</span>
      </button>
      <button
        @click="tab = 'camiones'"
        class="flex-1 py-2 text-sm font-medium rounded-lg transition-colors"
        :class="tab === 'camiones' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500'"
      >
        Camiones
      </button>
      <button
        @click="tab = 'historial'"
        class="flex-1 py-2 text-sm font-medium rounded-lg transition-colors"
        :class="tab === 'historial' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500'"
      >
        Historial
      </button>
    </div>

    <!-- Tab: Cola pendiente -->
    <div v-if="tab === 'pendientes'" class="space-y-3">
      <!-- Lo que un cliente devolvió en un cambio de producto y falta traer -->
      <RecogidasPendientes />

      <div v-if="asignando" class="text-center py-4 text-sm text-gray-400">Asignando...</div>

      <template v-if="despacho.cola.length === 0">
        <EmptyState message="No hay órdenes en la cola de despacho" />
      </template>

      <template v-else>
        <p class="text-xs text-gray-400">
          Toca las órdenes en el orden en que deben entregarse
        </p>

        <DespachoCard
          v-for="o in despacho.cola"
          :key="o.id"
          :orden="o"
          :seleccionado="seleccionadas.has(o.id)"
          :posicion="seleccionadas.get(o.id)"
          :lineas="lineasDe(o)"
          :flete="esViajeExtra(o) ? fleteDe(o) : null"
          :nota="notaPorOrden[o.id] ?? ''"
          @update:nota="v => { notaPorOrden[o.id] = v }"
          permite-retorno
          @update:lineas="v => { lineasPorOrden[o.id] = v }"
          @update:flete="v => { fletePorOrden[o.id] = v }"
          @toggle="toggleSeleccion"
          @ver-detalle="verDetalle"
          @devolver-al-taller="abrirRetorno"
          @orden-entrega="ordenEntregaDeCola"
        />

        <!-- Botón Asignar flotante -->
        <Transition name="slide-up">
          <div
            v-if="haySeleccionadas"
            class="sticky bottom-20 bg-blue-600 text-white rounded-xl p-3 shadow-lg flex items-center justify-between"
          >
            <span class="text-sm font-semibold">
              {{ seleccionadas.size }} orden(es) seleccionada(s)
            </span>
            <button
              @click="abrirAsignar"
              class="bg-white text-blue-600 px-4 py-1.5 rounded-lg text-sm font-bold hover:bg-blue-50 transition-colors"
            >
              Asignar
            </button>
          </div>
        </Transition>
      </template>
    </div>

    <!-- Tab: Rutas (borradores) -->
    <div v-if="tab === 'rutas'" class="rejilla">

      <!-- Botón nueva ruta -->
      <div class="col-span-full flex items-center justify-between">
        <p class="text-xs text-gray-400">Crea rutas y asigna órdenes antes de enviarlas al conductor.</p>
        <button
          @click="mostrarFormRuta = !mostrarFormRuta"
          class="flex items-center gap-1.5 text-xs bg-blue-600 text-white px-3 py-1.5 rounded-lg hover:bg-blue-700 transition-colors"
        >
          + Nueva ruta
        </button>
      </div>

      <!-- Formulario nueva ruta -->
      <div v-if="mostrarFormRuta" class="col-span-full bg-blue-50 border border-blue-200 rounded-xl p-4 space-y-3">
        <p class="text-xs font-semibold text-blue-700 uppercase">Nueva ruta</p>
        <input
          v-model="formRuta.nombre_ruta"
          type="text"
          placeholder="Nombre de la ruta (ej: Ruta Norte)"
          class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
        />
        <input
          v-model="formRuta.fecha_despacho"
          type="date"
          class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
        />
        <AvisoDiaCerrado :fecha="formRuta.fecha_despacho" que="La ruta" @usar="f => formRuta.fecha_despacho = f" />
        <textarea
          v-model="formRuta.instrucciones"
          rows="2"
          placeholder="Instrucciones para el conductor (opcional)"
          class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400 resize-none"
        />
        <div class="flex gap-2">
          <button @click="mostrarFormRuta = false" class="flex-1 border border-blue-200 text-blue-600 rounded-lg py-2 text-sm font-medium hover:bg-blue-100">
            Cancelar
          </button>
          <button
            @click="crearNuevaRuta"
            :disabled="creandoRuta || !formRuta.nombre_ruta.trim() || !formRuta.fecha_despacho"
            class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
          >
            {{ creandoRuta ? 'Creando...' : 'Crear ruta' }}
          </button>
        </div>
      </div>

      <div v-if="cargandoRutas" class="col-span-full text-center py-8 text-sm text-gray-400">Cargando rutas...</div>
      <EmptyState class="col-span-full" v-else-if="rutas.length === 0 && !mostrarFormRuta" message="No hay rutas en preparación. Crea una para empezar." />

      <!-- Tarjetas de ruta -->
      <div v-for="ruta in rutas" :key="ruta.id" class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">

        <!-- Header de la ruta -->
        <div class="bg-gradient-to-r from-blue-600 to-blue-500 px-4 py-3 text-white">
          <!-- Modo vista -->
          <template v-if="editandoRuta?.id !== ruta.id">
            <div class="flex items-center justify-between gap-2">
              <div class="flex-1 min-w-0">
                <p class="font-bold truncate">{{ ruta.nombre_ruta || 'Sin nombre' }}</p>
                <p class="text-xs text-blue-200">{{ fmtFechaCorta(ruta.fecha_despacho) }} · {{ ruta.items?.length ?? 0 }} orden(es)</p>
              </div>
              <div class="flex items-center gap-1 flex-shrink-0">
                <button @click.stop="abrirEditRuta(ruta)" class="p-1.5 rounded-lg hover:bg-white/20 transition-colors" title="Editar fecha / nombre">
                  <PencilSquareIcon class="w-4 h-4 text-blue-200" />
                </button>
                <button
                  @click.stop="borrarRuta(ruta)"
                  :disabled="borrandoRutaId === ruta.id"
                  class="p-1.5 rounded-lg hover:bg-white/20 transition-colors disabled:opacity-60"
                  title="Eliminar ruta"
                >
                  <IconoS v-if="borrandoRutaId === ruta.id" class="w-4 h-4 text-red-300" />
                  <TrashIcon v-else class="w-4 h-4 text-red-300" />
                </button>
              </div>
            </div>
            <p v-if="ruta.instrucciones" class="text-xs text-blue-100 mt-1.5 leading-snug">📋 {{ ruta.instrucciones }}</p>
          </template>

          <!-- Modo edición inline -->
          <template v-else>
            <p class="text-xs text-blue-200 font-semibold uppercase mb-2">Editar ruta</p>
            <div class="space-y-2">
              <input
                v-model="editandoRuta.nombre_ruta"
                type="text"
                placeholder="Nombre de la ruta"
                class="w-full rounded-lg bg-white/20 text-white placeholder-blue-300 border border-white/30 px-3 py-2 text-sm focus:outline-none focus:bg-white/30"
              />
              <input
                v-model="editandoRuta.fecha_despacho"
                type="date"
                class="w-full rounded-lg bg-white/20 text-white border border-white/30 px-3 py-2 text-sm focus:outline-none focus:bg-white/30"
              />
              <textarea
                v-model="editandoRuta.instrucciones"
                rows="2"
                placeholder="Instrucciones (opcional)"
                class="w-full rounded-lg bg-white/20 text-white placeholder-blue-300 border border-white/30 px-3 py-2 text-sm focus:outline-none focus:bg-white/30 resize-none"
              />
              <div class="flex gap-2 pt-1">
                <button @click="editandoRuta = null" class="flex-1 border border-white/30 text-blue-100 rounded-lg py-1.5 text-xs font-medium hover:bg-white/10">
                  Cancelar
                </button>
                <button
                  @click="guardarEditRuta"
                  :disabled="guardandoRuta"
                  class="flex-1 bg-white text-blue-700 rounded-lg py-1.5 text-xs font-bold hover:bg-blue-50 disabled:opacity-50"
                >
                  {{ guardandoRuta ? 'Guardando...' : 'Guardar' }}
                </button>
              </div>
            </div>
          </template>
        </div>

        <!-- Total a cobrar -->
        <div v-if="ruta.items?.length" class="px-4 py-2 bg-green-50 border-b border-green-100 flex items-center justify-between">
          <span class="text-xs text-green-600 font-medium">Total a cobrar en esta ruta</span>
          <span class="text-sm font-bold text-green-700">
            ${{ fmtDinero(ruta.items.reduce((s, i) => s + cobraHoy(i), 0)) }}
          </span>
        </div>

        <!-- Lista de órdenes -->
        <div class="divide-y divide-gray-50">
          <div v-for="(item, idx) in ruta.items" :key="item.id" class="px-4 py-3">
            <div class="flex items-center gap-3">
            <!-- Posición -->
            <span class="w-6 h-6 rounded-full bg-blue-100 text-blue-700 text-xs font-bold flex items-center justify-center flex-shrink-0">
              {{ item.posicion }}
            </span>
            <!-- Info cliente -->
            <div class="flex-1 min-w-0">
              <p class="text-sm font-medium text-gray-800 truncate">{{ item.orden?.cliente?.nombre }}</p>
              <p class="text-xs text-gray-400 truncate">{{ item.orden?.cliente?.direccion }}</p>
              <p v-if="resumenLineas(item)" class="text-[11px] truncate" :class="resumenLineas(item).parcial ? 'text-teal-700 font-medium' : 'text-gray-500'">
                {{ resumenLineas(item).parcial ? `Va ${resumenLineas(item).n} de ${resumenLineas(item).total}: ` : '' }}{{ resumenLineas(item).nombres.join(', ') }}
              </p>
              <p v-if="saldoConFlete(item) > 0" class="text-xs text-orange-600 font-medium">
                {{ item.es_parcial ? 'Debe' : 'Cobra' }}: ${{ fmtDinero(saldoConFlete(item)) }}
                <span v-if="item.es_parcial" class="text-gray-400 font-normal">· el saldo se cobra en la última entrega</span>
              </p>
              <!-- Flete del viaje extra: solo en órdenes que ya tuvieron una entrega -->
              <div v-if="editandoFleteId === item.id" class="flex items-center gap-1.5 mt-1">
                <span class="text-[11px] text-gray-500">Flete del viaje +$</span>
                <InputPesos v-model="fleteEditado" placeholder="0" class="w-20 border border-gray-300 rounded px-1.5 py-0.5 text-xs text-right focus:ring-1 focus:ring-blue-500 outline-none" />
                <button @click="guardarFlete(item)" :disabled="guardandoFlete" class="bg-blue-600 text-white rounded-lg px-2 py-0.5 text-[11px] font-semibold disabled:opacity-50">Guardar</button>
                <button @click="editandoFleteId = null" class="text-[11px] text-gray-400 hover:text-gray-600">Cancelar</button>
              </div>
              <button
                v-else-if="item.estado === 'pendiente' && (Number(item.flete) > 0 || item.orden?.items?.some(i => Number(i.cantidad_entregada) > 0))"
                @click="editarFlete(item)"
                class="mt-0.5 text-[11px] text-gray-500 hover:text-blue-600 flex items-center gap-1"
              >
                <TruckIcon class="w-3 h-3" />
                Flete del viaje: ${{ fmtDinero(item.flete || 0) }}
                <PencilSquareIcon class="w-3 h-3" />
              </button>
            </div>
            <!-- Botones subir/bajar/quitar -->
            <div class="flex items-center gap-1 flex-shrink-0">
              <button
                @click="ordenEntregaDeParada(item, ruta.nombre_ruta)"
                title="Orden de entrega (vista previa y PDF)"
                aria-label="Orden de entrega"
                class="w-7 h-7 rounded-lg flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 transition-all"
              >
                <DocumentTextIcon class="w-4 h-4" />
              </button>
              <button @click="subirOrden(ruta, idx)" :disabled="idx === 0" class="w-7 h-7 rounded-lg flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 disabled:opacity-30 transition-all text-sm font-bold">↑</button>
              <button @click="bajarOrden(ruta, idx)" :disabled="idx >= ruta.items.length - 1" class="w-7 h-7 rounded-lg flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 disabled:opacity-30 transition-all text-sm font-bold">↓</button>
              <button
                @click="quitarOrden(ruta, item)"
                :disabled="quitandoItemId === item.id"
                class="w-7 h-7 rounded-lg flex items-center justify-center text-gray-400 hover:text-red-500 hover:bg-red-50 disabled:opacity-40 transition-all"
              >
                <IconoS v-if="quitandoItemId === item.id" class="w-3.5 h-3.5" />
                <XMarkIcon v-else class="w-3.5 h-3.5" />
              </button>
            </div>
            </div>
            <NotaParada
              class="mt-1 pl-9"
              :entrega-id="item.id"
              :model-value="item.nota ?? ''"
              @guardada="v => { item.nota = v }"
            />
          </div>

          <!-- Empty state -->
          <div v-if="!ruta.items?.length" class="px-4 py-4 text-center text-sm text-gray-400">
            Sin órdenes — agrega desde la cola
          </div>
        </div>

        <!-- Panel "Agregar orden" -->
        <div v-if="rutaAgregando === ruta.id" class="border-t border-gray-100 bg-gray-50 px-4 py-3 space-y-2 max-h-48 overflow-y-auto">
          <p class="text-xs font-semibold text-gray-500 uppercase">Órdenes disponibles en cola</p>
          <div v-if="colaDisponible(ruta).length === 0" class="text-xs text-gray-400 py-2 text-center">
            No hay órdenes disponibles en la cola.
          </div>
          <div
            v-for="orden in colaDisponible(ruta)"
            :key="orden.id"
            class="rounded-lg border bg-white transition-all"
            :class="ordenAbriendo === orden.id ? 'border-blue-400' : 'border-gray-200'"
          >
            <button
              type="button"
              @click="ordenAbriendo = ordenAbriendo === orden.id ? null : orden.id"
              class="w-full text-left px-3 py-2"
            >
              <p class="text-sm font-medium text-gray-800 flex items-center gap-1.5">
                {{ orden.cliente?.nombre }}
                <span v-if="orden.entrega?.parcial" class="text-[10px] font-semibold text-teal-700 bg-teal-50 px-1.5 rounded-full">parcial {{ orden.entrega.entregados }}/{{ orden.entrega.total }}</span>
                <span v-else-if="orden.estado !== 'listo_entrega'" class="text-[10px] font-semibold text-purple-700 bg-purple-50 px-1.5 rounded-full">parte en el taller</span>
              </p>
              <p class="text-xs text-gray-400 truncate">{{ orden.cliente?.direccion }}</p>
              <p class="text-xs text-orange-600 font-medium">Debe: ${{ fmtDinero(orden.saldo_pendiente) }}</p>
            </button>
            <div v-if="ordenAbriendo === orden.id" class="px-3 pb-2 space-y-2">
              <ProductosParaRuta :items="orden.items ?? []" :lineas="lineasDe(orden)" @update:lineas="v => { lineasPorOrden[orden.id] = v }" />
              <FleteDelViaje v-if="esViajeExtra(orden)" :model-value="fleteDe(orden)" @update:model-value="v => { fletePorOrden[orden.id] = v }" />
              <NotaParada :model-value="notaPorOrden[orden.id] ?? ''" @update:model-value="v => { notaPorOrden[orden.id] = v }" />
              <button
                @click="agregarOrden(ruta, orden)"
                :disabled="agregandoOrdenId !== null"
                class="w-full bg-blue-600 text-white rounded-lg py-1.5 text-xs font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="agregandoOrdenId === orden.id" class="w-3.5 h-3.5" />
                Agregar a la ruta
              </button>
            </div>
          </div>
        </div>

        <!-- Acciones. En dos filas: con los cuatro botones en una sola, a 390 px
             "Agregar orden" y "Cerrar y enviar" se partían en dos renglones. -->
        <div class="px-4 py-3 space-y-2 border-t border-gray-100">
          <div class="flex gap-2">
            <button
              @click="rutaAgregando = rutaAgregando === ruta.id ? null : ruta.id"
              class="flex-1 border border-blue-200 text-blue-600 rounded-lg py-2 text-xs font-semibold hover:bg-blue-50 transition-colors"
            >
              {{ rutaAgregando === ruta.id ? 'Cerrar lista' : '+ Agregar orden' }}
            </button>
            <button
              v-if="ruta.items?.length > 0"
              @click="rutaEnviando = ruta; camionEnvio = camionesList[0]?.id ?? ''; editNombreRuta = ruta.nombre_ruta ?? ''; editInstrucciones = ruta.instrucciones ?? ''"
              class="flex-1 bg-green-600 text-white rounded-lg py-2 text-xs font-semibold hover:bg-green-700 transition-colors"
            >
              🚛 Cerrar y enviar
            </button>
          </div>
          <div v-if="ruta.items?.length > 0" class="flex gap-2">
            <button
              @click="imprimirHojaRuta(ruta.id)"
              :disabled="imprimiendoRuta === ruta.id"
              title="Hoja de ruta para imprimir"
              class="flex-1 border border-gray-300 text-gray-700 rounded-lg py-2 text-xs font-semibold hover:bg-gray-50 disabled:opacity-50 transition-colors"
            >
              {{ imprimiendoRuta === ruta.id ? '…' : '🖨 Hoja de ruta' }}
            </button>
            <button
              @click="descargarOrdenesDeRuta(ruta.id, ruta.nombre_ruta)"
              :disabled="descargandoOrdenesRuta === ruta.id"
              title="Las órdenes de entrega de todas las paradas, una por hoja"
              class="flex-1 border border-gray-300 text-gray-700 rounded-lg py-2 text-xs font-semibold hover:bg-gray-50 disabled:opacity-50 transition-colors"
            >
              {{ descargandoOrdenesRuta === ruta.id ? '…' : '📄 Órdenes de entrega' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal "Cerrar y enviar" -->
    <div v-if="rutaEnviando" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center">
      <div class="fixed inset-0 bg-black/40" @click="rutaEnviando = null" />
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 z-10 space-y-4">
        <div class="flex items-center justify-between">
          <h3 class="text-base font-bold text-gray-900">Enviar ruta al conductor</h3>
          <button @click="rutaEnviando = null" class="text-gray-400 hover:text-gray-600">&times;</button>
        </div>
        <p class="text-xs text-gray-400">{{ rutaEnviando?.items?.length }} orden(es) · {{ fmtFechaCorta(rutaEnviando?.fecha_despacho) }}</p>

        <!-- Nombre editable -->
        <div>
          <label class="text-xs font-semibold text-gray-500 uppercase mb-1.5 block">Nombre de la ruta</label>
          <input
            v-model="editNombreRuta"
            type="text"
            placeholder="Nombre de la ruta"
            class="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
        </div>

        <!-- Instrucciones editables -->
        <div>
          <label class="text-xs font-semibold text-gray-500 uppercase mb-1.5 block">Instrucciones para el conductor</label>
          <textarea
            v-model="editInstrucciones"
            rows="2"
            placeholder="Instrucciones (opcional)"
            class="w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
          />
        </div>

        <div>
          <label class="text-xs font-semibold text-gray-500 uppercase mb-1.5 block">Asignar camión</label>
          <select
            v-model="camionEnvio"
            class="w-full rounded-xl border border-gray-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          >
            <option value="">Selecciona un camión</option>
            <option v-for="c in camionesList.filter(c => c.activo && c.conductor_id)" :key="c.id" :value="c.id">
              {{ c.nombre ?? `Camión ${c.id}` }} — {{ c.conductor?.nombre }}
            </option>
          </select>
          <p v-if="camionesList.filter(c => c.activo && c.conductor_id).length === 0" class="text-xs text-amber-600 mt-1">
            Ningún camión tiene conductor asignado. Ve a la pestaña Camiones.
          </p>
        </div>
        <div class="flex gap-2">
          <button @click="rutaEnviando = null" class="flex-1 border border-gray-200 text-gray-600 rounded-lg py-2.5 text-sm font-medium hover:bg-gray-50">
            Cancelar
          </button>
          <button
            @click="confirmarEnvioRuta"
            :disabled="!camionEnvio || enviandoRuta"
            class="flex-1 bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-50"
          >
            {{ enviandoRuta ? 'Enviando...' : '✓ Confirmar y enviar' }}
          </button>
        </div>
      </div>
    </div>

    <!-- Tab: Camiones -->
    <div v-if="tab === 'camiones'" class="rejilla">
      <div class="col-span-full flex items-center justify-between">
        <p class="text-xs text-gray-400">Toca el lápiz para editar nombre, placa o conductor.</p>
        <button
          @click="mostrarFormNuevo = !mostrarFormNuevo; editandoCamion = null"
          class="flex items-center gap-1.5 text-xs bg-blue-600 text-white px-3 py-1.5 rounded-lg hover:bg-blue-700 transition-colors"
        >
          + Nuevo camión
        </button>
      </div>

      <!-- Formulario nuevo camión -->
      <div v-if="mostrarFormNuevo" class="col-span-full bg-blue-50 border border-blue-200 rounded-xl p-4 space-y-3">
        <p class="text-xs font-semibold text-blue-700 uppercase">Nuevo camión</p>
        <input
          v-model="formNuevo.nombre"
          type="text"
          placeholder="Nombre (ej: Camión 3)"
          class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
        />
        <input
          v-model="formNuevo.placa"
          type="text"
          placeholder="Placa (opcional)"
          class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
        />
        <select
          v-model="formNuevo.conductor_id"
          class="w-full rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
        >
          <option value="">Sin conductor (asignar después)</option>
          <option v-for="cond in conductoresDisponibles" :key="cond.id" :value="cond.id">
            {{ cond.nombre }}
          </option>
        </select>
        <div class="flex gap-2">
          <button
            @click="mostrarFormNuevo = false"
            class="flex-1 border border-blue-200 text-blue-600 rounded-lg py-2 text-sm font-medium hover:bg-blue-100"
          >
            Cancelar
          </button>
          <button
            @click="crearNuevoCamion"
            :disabled="creandoCamion"
            class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
          >
            {{ creandoCamion ? 'Creando...' : 'Crear camión' }}
          </button>
        </div>
      </div>

      <div
        v-for="c in camionesList"
        :key="c.id"
        class="bg-white rounded-xl shadow-sm p-4 space-y-3"
      >
        <!-- Vista -->
        <template v-if="editandoCamion?.id !== c.id">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-blue-100 flex items-center justify-center flex-shrink-0">
              <TruckIcon class="w-6 h-6 text-blue-600" />
            </div>
            <div class="flex-1 min-w-0">
              <p class="font-semibold text-gray-800">{{ c.nombre ?? `Camión ${c.id}` }}</p>
              <p class="text-xs text-gray-400">
                {{ c.placa ? `Placa: ${c.placa}` : 'Sin placa' }} ·
                {{ c.conductor?.nombre ?? 'Sin conductor' }}
              </p>
            </div>
            <button @click="abrirEditCamion(c)" class="p-2 text-gray-400 hover:text-blue-600 transition-colors">
              <PencilSquareIcon class="w-4 h-4" />
            </button>
          </div>
        </template>

        <!-- Edición -->
        <template v-else>
          <p class="text-xs font-semibold text-gray-500 uppercase">Editar camión</p>
          <div class="space-y-2">
            <input
              v-model="editandoCamion.nombre"
              type="text"
              placeholder="Nombre (ej: Camión 1)"
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
            />
            <input
              v-model="editandoCamion.placa"
              type="text"
              placeholder="Placa (opcional)"
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
            />
            <select
              v-model="editandoCamion.conductor_id"
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400"
            >
              <option value="">Sin conductor asignado</option>
              <option v-for="cond in conductoresDisponibles" :key="cond.id" :value="cond.id">
                {{ cond.nombre }}
              </option>
            </select>
          </div>
          <div class="flex gap-2">
            <button
              @click="editandoCamion = null"
              class="flex-1 border border-gray-200 text-gray-600 rounded-lg py-2 text-sm font-medium hover:bg-gray-50"
            >
              Cancelar
            </button>
            <button
              @click="guardarCamion"
              :disabled="guardandoCamion"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-1.5"
            >
              <CheckIcon class="w-4 h-4" />
              {{ guardandoCamion ? 'Guardando...' : 'Guardar' }}
            </button>
          </div>
        </template>
      </div>
    </div>

    <!-- Tab: Asignados -->
    <div v-if="tab === 'asignados'" class="space-y-3">

      <!-- Filtros -->
      <div class="bg-white rounded-xl shadow-sm p-3 space-y-2">
        <select
          v-model="filtrosAsignados.camion_id"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option value="">Todos los camiones</option>
          <option v-for="c in camionesList" :key="c.id" :value="c.id">{{ c.nombre ?? `Camión ${c.id}` }}</option>
        </select>
        <div class="flex gap-2">
          <input
            v-model="filtrosAsignados.desde"
            type="date"
            class="flex-1 rounded-lg border border-gray-300 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <input
            v-model="filtrosAsignados.hasta"
            type="date"
            class="flex-1 rounded-lg border border-gray-300 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <button
            @click="cargarAsignadosFiltrados"
            class="bg-blue-600 text-white px-3 py-2 rounded-lg text-sm font-semibold hover:bg-blue-700"
          >
            Filtrar
          </button>
        </div>
        <button
          v-if="hayFiltrosAsignados"
          @click="limpiarFiltrosAsignados"
          class="text-xs text-gray-400 hover:text-gray-600 underline"
        >
          Limpiar filtros
        </button>
      </div>

      <div v-if="cargandoAsignados" class="flex justify-center py-8">
        <IconoS class="w-6 h-6 text-blue-500" />
      </div>

      <template v-else-if="asignadosFiltrados.length === 0">
        <EmptyState message="No hay despachos activos" />
      </template>

      <template v-else>
        <div
          v-for="grupo in asignadosFiltrados"
          :key="grupo[0]?.despacho_id"
          class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 space-y-2"
        >
          <!-- Badge atrasada -->
          <div v-if="esAtrasada(grupo)" class="flex items-center justify-between bg-red-50 border border-red-200 rounded-xl px-3 py-2 -mx-4 mx-0">
            <div class="flex items-center gap-2">
              <ExclamationTriangleIcon class="w-4 h-4 text-red-500 flex-shrink-0" />
              <p class="text-xs font-semibold text-red-700">Ruta atrasada — el conductor no ha salido</p>
            </div>
            <button
              @click="abrirReprogramar(grupo)"
              class="text-xs bg-red-600 text-white px-2.5 py-1 rounded-lg hover:bg-red-700 font-semibold flex-shrink-0 ml-2"
            >
              Reprogramar
            </button>
          </div>

          <div class="space-y-2">
            <div class="flex items-start justify-between gap-2">
              <div class="flex items-center gap-2 flex-1 min-w-0">
                <TruckIcon class="w-4 h-4 text-blue-500 flex-shrink-0" />
                <div class="min-w-0">
                  <p class="font-semibold text-gray-800 truncate">
                    {{ grupo[0]?.despacho?.camion?.nombre ?? 'Camión' }}
                    <span v-if="grupo[0]?.despacho?.camion?.placa" class="font-normal text-gray-400 text-xs">· {{ grupo[0]?.despacho?.camion?.placa }}</span>
                  </p>
                  <p class="text-xs text-gray-500">
                    {{ grupo[0]?.despacho?.conductor?.nombre }}
                    <span v-if="grupo[0]?.despacho?.fecha_despacho" class="ml-1 text-gray-400">
                      · {{ new Date(String(grupo[0].despacho.fecha_despacho).slice(0,10) + 'T12:00:00').toLocaleDateString('es-CO', { weekday: 'short', day: 'numeric', month: 'short' }) }}
                    </span>
                  </p>
                </div>
              </div>
              <BadgeEstado :estado="grupo[0]?.despacho?.estado" />
            </div>
            <!-- Nombre de ruta + total a cobrar -->
            <div class="flex items-center justify-between gap-2 flex-wrap">
              <span
                v-if="grupo[0]?.despacho?.nombre_ruta"
                class="text-xs font-semibold bg-blue-100 text-blue-700 px-2 py-0.5 rounded-full"
              >
                {{ grupo[0].despacho.nombre_ruta }}
              </span>
              <span class="flex items-center gap-1 text-xs font-semibold text-green-700 bg-green-50 px-2 py-0.5 rounded-full ml-auto">
                💵 ${{ grupo.reduce((s, i) => s + cobraHoy(i), 0).toLocaleString('es-CO') }}
              </span>
            </div>
          </div>

          <div class="space-y-1">
            <div v-for="item in grupo" :key="item.id">
            <div
              class="flex items-center gap-2 text-sm py-1.5 cursor-pointer hover:bg-gray-50 -mx-4 px-4 rounded-lg transition-colors"
              @click="verDetalle(item.orden_id)"
            >
              <span class="text-gray-400 text-xs w-5 text-right flex-shrink-0">#{{ item.posicion }}</span>
              <div class="flex-1 min-w-0">
                <p class="font-medium text-gray-800 truncate">{{ item.orden?.cliente?.nombre }}</p>
                <p v-if="item.orden?.cliente?.direccion" class="text-xs text-gray-400 truncate">{{ item.orden.cliente.direccion }}</p>
              </div>
              <BadgeEstado :estado="item.estado" />
              <button
                @click.stop="ordenEntregaDeParada(item, grupo[0]?.despacho?.nombre_ruta)"
                title="Orden de entrega (vista previa y PDF)"
                aria-label="Orden de entrega"
                class="w-7 h-7 rounded-lg flex items-center justify-center text-gray-400 hover:text-blue-600 hover:bg-blue-50 flex-shrink-0"
              >
                <DocumentTextIcon class="w-4 h-4" />
              </button>
              <ArrowTopRightOnSquareIcon class="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
            </div>
            <NotaParada
              v-if="item.estado === 'pendiente'"
              class="pl-7"
              :entrega-id="item.id"
              :model-value="item.nota ?? ''"
              @guardada="v => { item.nota = v }"
            />
            <NotaConductor v-else class="ml-7" :nota="item.nota" />
            </div>
          </div>

          <div
            @click="toggleDetalleAsignado(grupo)"
            class="flex items-center gap-2 cursor-pointer hover:bg-gray-50 transition-colors -mx-4 px-4 pb-2 pt-2 border-t border-gray-100 mt-2"
          >
            <span class="text-xs text-blue-600 font-medium flex-1 whitespace-nowrap">Ver detalle</span>
            <button
              @click.stop="imprimirHojaRuta(grupo[0]?.despacho_id)"
              :disabled="imprimiendoRuta === grupo[0]?.despacho_id"
              class="text-xs font-semibold text-gray-600 border border-gray-300 rounded-lg px-2.5 py-1 hover:bg-gray-100 disabled:opacity-50"
            >{{ imprimiendoRuta === grupo[0]?.despacho_id ? '…' : '🖨 Hoja de ruta' }}</button>
            <button
              @click.stop="descargarOrdenesDeRuta(grupo[0]?.despacho_id, grupo[0]?.despacho?.nombre_ruta)"
              :disabled="descargandoOrdenesRuta === grupo[0]?.despacho_id"
              title="Las órdenes de entrega de todas las paradas, una por hoja"
              class="text-xs font-semibold text-gray-600 border border-gray-300 rounded-lg px-2.5 py-1 hover:bg-gray-100 disabled:opacity-50"
            >{{ descargandoOrdenesRuta === grupo[0]?.despacho_id ? '…' : '📄 Órdenes' }}</button>
            <ChevronDownIcon
              class="w-4 h-4 text-gray-400 transition-transform"
              :class="detalleExpandidoAsignado?.id === grupo[0]?.despacho_id ? 'rotate-180' : ''"
            />
          </div>

          <!-- Expanded detail -->
          <div v-if="detalleExpandidoAsignado?.id === grupo[0]?.despacho_id" class="-mx-4 px-4 pb-4">
            <div v-if="cargandoDetalleAsignado" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>
            <template v-else>
              <div class="divide-y divide-gray-50 border-t border-gray-100">
                <div
                  v-for="item in detalleExpandidoAsignado?.items"
                  :key="item.id"
                  class="py-3 cursor-pointer hover:bg-gray-50 -mx-4 px-4 transition-colors"
                  @click="verDetalle(item.orden_id)"
                >
                  <div class="flex items-center gap-2 mb-1">
                    <span class="text-xs text-gray-400 w-5 text-right flex-shrink-0">#{{ item.posicion }}</span>
                    <div class="flex-1 min-w-0">
                      <p class="text-sm font-medium text-gray-800 truncate">{{ item.orden?.cliente?.nombre }}</p>
                      <p v-if="item.orden?.cliente?.direccion" class="text-xs text-gray-400 truncate">{{ item.orden.cliente.direccion }}</p>
                    </div>
                    <BadgeEstado :estado="item.estado" />
                    <ArrowTopRightOnSquareIcon class="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  </div>
                  <div v-if="item.orden?.total_pagado > 0" class="text-xs text-gray-500 ml-7">
                    Pagado: <MoneyDisplay :amount="item.orden?.total_pagado" />
                    <span v-if="item.orden?.saldo_pendiente > 0" class="text-orange-600 ml-2">
                      Saldo: <MoneyDisplay :amount="item.orden?.saldo_pendiente" />
                    </span>
                  </div>
                  <div v-if="item.foto_producto || item.foto_pago" class="flex flex-wrap gap-2 mt-2 ml-7" @click.stop>
                    <img
                      v-for="url in (item.fotos_producto?.length ? item.fotos_producto.map(f => f.url) : (item.foto_producto ? [item.foto_producto] : []))"
                      :key="url"
                      :src="cloudinaryOpt(fotoUrl(url), 200)"
                      class="w-16 h-16 object-cover rounded-lg border border-gray-200 cursor-pointer"
                      @click="abrirFoto(url)"
                      />
                    <img
                      v-if="item.foto_pago"
                      :src="cloudinaryOpt(fotoUrl(item.foto_pago), 200)"
                      class="w-16 h-16 object-cover rounded-lg border border-gray-200 cursor-pointer"
                      @click="abrirFoto(item.foto_pago)"
                    />
                  </div>
                </div>
              </div>
            </template>
          </div>
        </div>
      </template>
    </div>

    <!-- Tab: Historial -->
    <div v-if="tab === 'historial'" class="space-y-3">
      <!-- Filtros -->
      <div class="bg-white rounded-xl shadow-sm p-3 space-y-2">
        <select
          v-model="filtrosHistorial.camion_id"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option value="">Todos los camiones</option>
          <option v-for="c in camionesList" :key="c.id" :value="c.id">{{ c.nombre ?? `Camión ${c.id}` }}</option>
        </select>
        <Buscador
          v-model="filtrosHistorial.conductor" placeholder="Buscar por nombre de conductor..."
          :nombres="nombresConductores" @buscar="cargarHistorial()"
        />
        <div class="flex gap-2">
          <input
            v-model="filtrosHistorial.desde"
            type="date"
            class="flex-1 min-w-0 rounded-lg border border-gray-300 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <input
            v-model="filtrosHistorial.hasta"
            type="date"
            class="flex-1 min-w-0 rounded-lg border border-gray-300 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <button
            @click="cargarHistorial()"
            class="bg-blue-600 text-white px-3 py-2 rounded-lg text-sm font-semibold hover:bg-blue-700"
          >
            Filtrar
          </button>
        </div>
      </div>

      <AvisoFiltrosBusqueda
        :busqueda="conductorBuscado" :puestos="filtrosPuestos" :ampliada="ampliada" :hay="!cargandoHistorial && !!historial.length"
        donde="todo el historial" @quitar="quitarFiltrosHistorial"
      />

      <div v-if="cargandoHistorial" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>

      <template v-else-if="historial.length === 0">
        <EmptyState :message="conductorBuscado.trim() ? `No hay despachos completados de “${conductorBuscado.trim()}”.` : 'No hay despachos completados'" />
      </template>

      <template v-else>
        <div class="rejilla">
          <div
            v-for="d in historial"
            :key="d.id"
            class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden"
          >
            <!-- Card header -->
            <div
              @click="toggleDetalle(d.id)"
              class="p-4 flex items-center gap-3 cursor-pointer hover:bg-gray-50 transition-colors"
            >
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <TruckIcon class="w-4 h-4 text-blue-400 flex-shrink-0" />
                  <p class="font-semibold text-gray-800 text-sm">{{ d.camion?.nombre ?? 'Camión' }}</p>
                  <span class="text-xs bg-green-100 text-green-700 px-2 py-0.5 rounded-full font-medium">Completado</span>
                </div>
                <p class="text-xs text-gray-400 mt-0.5">
                  {{ d.conductor?.nombre }}
                  <span v-if="d.fecha_despacho"> · {{ new Date(String(d.fecha_despacho).slice(0,10) + 'T12:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' }) }}</span>
                  · {{ d.items?.length ?? 0 }} orden(es)
                </p>
              </div>
              <ChevronDownIcon
                class="w-5 h-5 text-gray-400 transition-transform"
                :class="detalleExpandido?.id === d.id ? 'rotate-180' : ''"
              />
            </div>

            <!-- Expanded detail -->
            <div v-if="detalleExpandido?.id === d.id" class="border-t border-gray-100">
              <div v-if="cargandoDetalle" class="p-4 text-center text-sm text-gray-400">Cargando detalle...</div>
              <template v-else>
                <!-- Items -->
                <div class="divide-y divide-gray-50">
                  <div
                    v-for="item in detalleExpandido?.items"
                    :key="item.id"
                    class="px-4 py-3 cursor-pointer hover:bg-gray-50 transition-colors"
                    @click="verDetalle(item.orden_id)"
                  >
                    <div class="flex items-center gap-2 mb-1">
                      <span class="text-xs text-gray-400 w-5 text-right flex-shrink-0">#{{ item.posicion }}</span>
                      <div class="flex-1 min-w-0">
                        <p class="text-sm font-medium text-gray-800 truncate">{{ item.orden?.cliente?.nombre }}</p>
                        <p v-if="item.orden?.cliente?.direccion" class="text-xs text-gray-400 truncate">{{ item.orden.cliente.direccion }}</p>
                      </div>
                      <BadgeEstado :estado="item.estado" />
                      <ArrowTopRightOnSquareIcon class="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                    </div>
                    <div v-if="item.orden?.total_pagado > 0" class="text-xs text-gray-500 ml-7">
                      Pagado: <MoneyDisplay :amount="item.orden?.total_pagado" />
                      <span v-if="item.orden?.saldo_pendiente > 0" class="text-orange-600 ml-2">
                        Saldo: <MoneyDisplay :amount="item.orden?.saldo_pendiente" />
                      </span>
                    </div>
                    <NotaConductor class="ml-7 mt-1" :nota="item.nota" />
                    <!-- Fotos -->
                    <div v-if="item.foto_producto || item.foto_pago" class="flex flex-wrap gap-2 mt-2 ml-7" @click.stop>
                      <img
                        v-for="url in (item.fotos_producto?.length ? item.fotos_producto.map(f => f.url) : (item.foto_producto ? [item.foto_producto] : []))"
                        :key="url"
                        :src="cloudinaryOpt(fotoUrl(url), 200)"
                        class="w-16 h-16 object-cover rounded-lg border border-gray-200 cursor-pointer"
                        @click="abrirFoto(url)"
                        />
                      <img
                        v-if="item.foto_pago"
                        :src="cloudinaryOpt(fotoUrl(item.foto_pago), 200)"
                        class="w-16 h-16 object-cover rounded-lg border border-gray-200 cursor-pointer"
                        @click="abrirFoto(item.foto_pago)"
                      />
                    </div>
                  </div>
                </div>
              </template>
            </div>
          </div>
        </div>

        <!-- Paginación -->
        <div v-if="historialPaginacion && historialPaginacion.last > 1" class="flex justify-center gap-2 pt-2">
          <button
            :disabled="!historialPaginacion.prev"
            @click="cargarPagina(historialPaginacion.current - 1)"
            class="px-3 py-1.5 rounded-lg text-sm font-medium disabled:opacity-30 bg-white border border-gray-300 text-gray-700"
          >
            Anterior
          </button>
          <span class="px-3 py-1.5 text-sm text-gray-500">
            {{ historialPaginacion.current }} / {{ historialPaginacion.last }}
          </span>
          <button
            :disabled="!historialPaginacion.next"
            @click="cargarPagina(historialPaginacion.current + 1)"
            class="px-3 py-1.5 rounded-lg text-sm font-medium disabled:opacity-30 bg-white border border-gray-300 text-gray-700"
          >
            Siguiente
          </button>
        </div>
      </template>
    </div>

    <!-- Modal de camiones -->
    <ColaCamionesModal
      v-if="mostrarModalCamion"
      :cantidad-ordenes="seleccionadas.size"
      :total-saldo="totalSaldoSeleccionado"
      @confirmar="confirmarAsignacion"
      @cerrar="mostrarModalCamion = false"
    />

    <!-- Devolver una pieza al taller antes de que suba al camión -->
    <RegresarAlTallerModal
      :abierto="retorno !== null"
      :produccion-id="retorno?.produccionId"
      :producto-nombre="retorno?.nombre"
      @cerrar="retorno = null"
      @devuelto="trasDevolverAlTaller"
    />

    <!-- Orden de entrega de una orden: vista previa y descarga -->
    <OrdenEntregaVistaPrevia
      v-if="vistaPrevia"
      :orden-id="vistaPrevia.ordenId"
      :entrega-id="vistaPrevia.entregaId"
      :lineas="vistaPrevia.lineas"
      :contexto="vistaPrevia.contexto"
      @cerrar="vistaPrevia = null"
    />

    <!-- Modal reprogramar ruta -->
    <div v-if="reprogramando" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center">
      <div class="fixed inset-0 bg-black/40" @click="reprogramando = null" />
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 z-10 space-y-4">
        <div class="flex items-center gap-2">
          <ExclamationTriangleIcon class="w-5 h-5 text-red-500 flex-shrink-0" />
          <h3 class="text-base font-bold text-gray-900">Reprogramar ruta</h3>
          <button @click="reprogramando = null" class="ml-auto text-gray-400 hover:text-gray-600">&times;</button>
        </div>
        <p class="text-sm text-gray-600">Selecciona la nueva fecha de salida. El conductor recibirá una notificación automáticamente.</p>
        <div>
          <label class="text-xs font-semibold text-gray-500 uppercase mb-1.5 block">Nueva fecha de salida</label>
          <input
            v-model="reprogramando.nueva_fecha"
            type="date"
            class="w-full rounded-xl border border-gray-200 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <AvisoDiaCerrado :fecha="reprogramando.nueva_fecha" que="La ruta" @usar="f => reprogramando.nueva_fecha = f" />
        </div>
        <div class="flex gap-2">
          <button @click="reprogramando = null" class="flex-1 border border-gray-200 text-gray-600 rounded-lg py-2.5 text-sm font-medium hover:bg-gray-50">
            Cancelar
          </button>
          <button
            @click="confirmarReprogramar"
            :disabled="!reprogramando.nueva_fecha || guardandoFecha"
            class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
          >
            {{ guardandoFecha ? 'Guardando...' : 'Confirmar fecha' }}
          </button>
        </div>
      </div>
    </div>

  </div>
</template>

<style scoped>
.slide-up-enter-active,
.slide-up-leave-active {
  transition: transform 0.2s ease, opacity 0.2s ease;
}
.slide-up-enter-from,
.slide-up-leave-to {
  transform: translateY(20px);
  opacity: 0;
}
</style>
