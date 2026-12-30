<script setup>
import Buscador from '@/components/common/Buscador.vue'
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from 'vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useAuthStore } from '@/stores/auth'
import { useRouter, useRoute } from 'vue-router'
import { MapPinIcon, Cog6ToothIcon, UserGroupIcon, QueueListIcon } from '@heroicons/vue/24/outline'
import { MapPinIcon as MapPinSolid } from '@heroicons/vue/24/solid'
import {
  MagnifyingGlassIcon,
  FunnelIcon,
  CheckCircleIcon,
  ClockIcon,
  ExclamationTriangleIcon,
  XCircleIcon,
  NoSymbolIcon,
  CalendarDaysIcon,
  TableCellsIcon,
  ArchiveBoxIcon,
} from '@heroicons/vue/24/outline'
import { getProduccion, getPorPaso, updateProduccion, descancelarProduccion, quitarProduccionDeLaOrden, eliminarProduccion } from '@/api/produccion'
import { sinPerderElSitio, tamanoParaRecargar } from '@/utils/scroll'
import { formatoDuracion } from '@/utils/duracion'
import { exportarExcel } from '@/utils/exportarExcel'
import { useToast } from '@/composables/useToast'
import { getTiendas, fijarOrden, quitarFijada } from '@/api/ordenes'
import { useRealtime } from '@/composables/useRealtime'
import EmptyState from '@/components/common/EmptyState.vue'
import ProcesosModal from '@/components/produccion/ProcesosModal.vue'
import ProducirModal from '@/components/produccion/ProducirModal.vue'
import UsarPrefabricado from '@/components/produccion/UsarPrefabricado.vue'
import { quitarPasos, devolverPasos, datosPrefabricado } from '@/utils/pasosPrefabricado'
import DevolucionesPendientes from '@/components/produccion/DevolucionesPendientes.vue'
import GarantiasPendientes from '@/components/garantias/GarantiasPendientes.vue'
import RegresarAlTallerModal from '@/components/produccion/RegresarAlTallerModal.vue'
import OrdenProduccionHoja from '@/components/produccion/OrdenProduccionHoja.vue'
import SugeridoFabricar from '@/components/produccion/SugeridoFabricar.vue'
import ProgramacionTaller from '@/components/produccion/ProgramacionTaller.vue'
import { SPECS_TEMPLATES, resolverCategoria } from '@/constants/specsConfig'
import { tipoDeMueble, pasosDePlantilla } from '@/utils/plantillasTaller'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { fichaEnUnaLinea } from '@/utils/declaracionEspeciales'
import { confirmar } from '@/composables/useConfirmar'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const auth   = useAuthStore()
const router = useRouter()
const route  = useRoute()
const toast  = useToast()

const producciones = ref([])
const tiendas = ref([])
const loading = ref(true)
const loadingMore = ref(false)
const hasMore = ref(true)
const currentPage = ref(1)
const showFilters = ref(false)

// Ordenar por lo que se entrega antes, de lo más próximo a lo más lejano, sin
// agrupar por estado: agrupando, lo de mañana que ya está en proceso queda
// debajo de lo de dentro de un mes que sigue pendiente.
const porEntregar = ref(false)

function alternarPorEntregar() {
  porEntregar.value = !porEntregar.value
  fetchProduccion(1)
}
const busqueda = ref('')

const sentinel = ref(null)
let observer = null

const filtros = ref({
  estado: '',
  tienda_id: '',
  // En qué paso va (usuario, 2026-12-23: "saber cuáles están en ebanistería o
  // tapicería"). La clave del paso, o 'sin_arrancar'. Con un paso escogido,
  // 'ahora' = las que están ahí y 'despues' = las que todavía tienen que pasar.
  paso: '',
  paso_modo: 'ahora',
})

// Al volver de una orden (o entrar otra vez por el menú) siguen puestos.
useFiltrosRecordados('produccion', { filtros, busqueda, porEntregar })

// Desde Carga de trabajo se llega con el filtro en la dirección (?estado=,
// ?tienda_id=, ?paso=). Manda sobre lo recordado y se limpia de la dirección.
{
  const q = route.query
  if (q.estado || q.tienda_id || q.paso) {
    filtros.value = {
      estado: String(q.estado ?? ''), tienda_id: q.tienda_id ? Number(q.tienda_id) : '',
      paso: String(q.paso ?? ''), paso_modo: q.paso_modo === 'despues' ? 'despues' : 'ahora',
    }
    busqueda.value = ''
    router.replace({ query: {} })
  }
}

// Como ahora se quedan puestos, el botón avisa: si no, una lista corta parece
// que le faltan piezas.
const hayFiltros = computed(() => !!(filtros.value.estado || filtros.value.tienda_id))

// ── Filtro por paso ──────────────────────────────────────────────────────────
// Los pasos salen del servidor con su nombre, color y orden de hoy: se crean,
// se renombran y se apagan en Procesos, así que no se escriben aquí. Cada uno
// trae cuántas piezas están ahí ahora y cuántas lo tienen por delante.
const porPaso = ref(null)

async function cargarPorPaso() {
  try {
    const { data } = await getPorPaso(filtros.value.tienda_id ? { tienda_id: filtros.value.tienda_id } : {})
    porPaso.value = data
  } catch { /* sin conteos el filtro igual funciona con lo que ya tenía */ }
}

// Los botones: los pasos del servidor, más el escogido si ya no viene (se
// apagó o se quedó sin piezas), para que se vea qué filtro está puesto.
const botonesPaso = computed(() => {
  const lista = porPaso.value?.pasos ?? []
  const p = filtros.value.paso
  if (p && p !== 'sin_arrancar' && !lista.some(x => x.clave === p)) {
    return [...lista, { clave: p, nombre: nombreProceso(p), color: null, ahora: 0, despues: 0 }]
  }
  return lista
})
const pasoEscogido = computed(() => botonesPaso.value.find(x => x.clave === filtros.value.paso) ?? null)

// ── La búsqueda y los filtros ────────────────────────────────────────────────
// Los filtros se recuerdan al salir y volver, y la búsqueda miraba solo adentro
// de ellos: se recomendaba al cliente (sale de todo el taller) y al escogerlo no
// aparecía nada, porque la pieza iba en otro paso u otra tienda (usuario,
// 2026-12-29). Ahora, si ahí no está, se busca en todo Producción y se dice.
const ampliada = ref(false)

/** Los filtros puestos, en palabras: "Ebanistería", "El Edén"… */
const filtrosPuestos = computed(() => {
  const f = filtros.value
  const lista = []
  if (f.paso === 'sin_arrancar') lista.push('Sin arrancar')
  else if (f.paso) lista.push((f.paso_modo === 'despues' ? 'Le llegan después a ' : '') + (pasoEscogido.value?.nombre ?? nombreProceso(f.paso)))
  if (f.estado) lista.push('Estado: ' + (estadosOpts.find(e => e.value === f.estado)?.label ?? f.estado))
  if (f.tienda_id) lista.push(tiendas.value.find(t => t.id === f.tienda_id)?.nombre ?? 'Una tienda')
  if (porEntregar.value) lista.push('Por entregar')
  return lista
})

/** Lo que se le pide al servidor para lo que se está viendo (lista y Excel). */
function paramsDeLaLista(sinFiltros = false) {
  const params = {}
  if (busqueda.value.trim()) params.search = busqueda.value.trim()
  if (sinFiltros) return params
  const f = filtros.value
  if (f.estado) params.estado = f.estado
  if (f.tienda_id) params.tienda_id = f.tienda_id
  if (f.paso) {
    params.paso = f.paso
    if (f.paso_modo === 'despues') params.paso_modo = 'despues'
  }
  // Por lo que se entrega primero, sin agrupar por estado: la pregunta es
  // qué sale esta semana. El backend deja fuera lo ya entregado.
  if (porEntregar.value) params.orden = 'entrega'
  return params
}

/** Quita los filtros y deja lo que se está buscando. */
function buscarEnTodo() {
  filtros.value = { estado: '', tienda_id: '', paso: '', paso_modo: 'ahora' }
  porEntregar.value = false
  recargarConFiltros()
}

function recargarConFiltros() {
  currentPage.value = 1
  fetchProduccion(1, false)
  setupObserver()
}

function escogerPaso(clave) {
  filtros.value.paso = clave
  filtros.value.paso_modo = 'ahora'
  recargarConFiltros()
}

function escogerModoPaso(modo) {
  if (filtros.value.paso_modo === modo) return
  filtros.value.paso_modo = modo
  recargarConFiltros()
}

const mostrarModal = ref(false)
const produccionSeleccionada = ref(null)
const nuevoEstado = ref('')
const motivoRetraso = ref('')
const modalLoading = ref(false)

// La orden de producción de la pieza (OP-N, 2026-12-22): receta, pasos, lo gastado y el costo.
const opAbierta = ref(null)

// Cancelar una pieza de una orden: se pregunta qué pasa con el producto
// (usuario, 2026-11-17). "sale_de_la_orden" = el cliente ya no lo quiere, deja
// de cobrarse; "solo_fabricacion" = sigue en la orden (estaba en la tienda).
const quePasaAlCancelar = ref('')
const cancelaConOrden = computed(() =>
  nuevoEstado.value === 'cancelado'
  && produccionSeleccionada.value?.estado !== 'cancelado'
  && !!produccionSeleccionada.value?.orden_item_id
)

// Una pieza ya cancelada: descancelar (el cliente la vuelve a querer) o, si se
// canceló antes de que se preguntara, sacarla de la orden para cerrarla.
const accionCancelada = ref(null) // id de la pieza mientras se guarda
function productoSigueEnLaOrden(p) {
  const item = p.orden_item
  return !!item && !item.devuelto_en && (item.cantidad_entregada ?? 0) < (item.cantidad ?? 0)
}
async function descancelarPieza(p) {
  if (!await confirmar('¿Descancelar? La pieza vuelve al taller como pendiente y, si había salido de la orden, vuelve a cobrarse.', { boton: 'Descancelar', tono: 'normal' })) return
  accionCancelada.value = p.id
  try {
    await descancelarProduccion(p.id)
    toast.success('Descancelada: vuelve al taller.')
    await fetchProduccion()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo descancelar.')
  } finally {
    accionCancelada.value = null
  }
}
// Se puede borrar del tablero si ya no la espera nadie: era para la Reserva,
// salió de la orden o ya se entregó, o la orden está cancelada. La misma regla
// que CancelarProductoDeLaOrden::eliminar en el servidor.
function sePuedeEliminar(p) {
  return !productoSigueEnLaOrden(p) || p.orden_item?.orden?.estado === 'cancelado'
}
async function eliminarPieza(p) {
  if (!await confirmar('¿Eliminar esta pieza cancelada de Producción? No mueve plata ni inventario, pero ya no se podrá descancelar.', { boton: 'Eliminar', tono: 'peligro' })) return
  accionCancelada.value = p.id
  try {
    await eliminarProduccion(p.id)
    toast.success('Pieza eliminada de Producción.')
    await fetchProduccion()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo eliminar.')
  } finally {
    accionCancelada.value = null
  }
}
async function quitarPiezaDeLaOrden(p) {
  if (!await confirmar('¿El cliente ya no lo quiere? Sale de la orden y deja de cobrarse; lo pagado de más queda a favor. Se puede descancelar después.', { boton: 'Sacar de la orden', tono: 'peligro' })) return
  accionCancelada.value = p.id
  try {
    await quitarProduccionDeLaOrden(p.id)
    toast.success('Quitado de la orden: ya no se cobra.')
    await fetchProduccion()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo quitar de la orden.')
  } finally {
    accionCancelada.value = null
  }
}

// Pasos de producción (para cuando se cambia a en_proceso)
// Los procesos los mantiene el taller desde el boton "Procesos"
const { tipos: tiposProceso, cargar: cargarTipos, nombre: nombreProceso, clases: clasesProceso, clasesDeColor, pasosPara } = useTiposProceso()
// Solo los pasos de las categorías de su tipo de pieza (Procesos → Categorías,
// 2026-12-21): una restauración ve los de restaurar y lo nuevo los de fabricar.
// Sin categorías para ese tipo, todos. Lo que la pieza ya tiene marcado se
// sigue viendo aunque no esté en la categoría, para poder quitarlo.
const PROCESOS_DISPONIBLES = computed(() => {
  const esRest = !!produccionSeleccionada.value?.orden_item?.es_restauracion
  const solo = pasosPara(esRest ? 'restauracion' : 'nuevo')
  const marcados = new Set(pasosSeleccionados.value.map(p => p.tipo_proceso))
  return [...tiposProceso.value]
    .filter(t => t.activo && (!solo || solo.has(t.clave) || marcados.has(t.clave)))
    .sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0))
    .map(t => ({ tipo: t.clave, label: t.nombre, desc: t.descripcion ?? '' }))
})
const showProcesos = ref(false)
const showProducir = ref(false)

// Programación del taller (2026-12-22): el plan por día o semana. Se abre con
// el botón, con un aviso (?programacion=<id> o =hoy) o desde una pieza que
// espera su día. "Agregar producto" abre Producir encima, ya en "Programar".
const showProgramacion = ref(false)
const enfocarProgramacion = ref(null)
const recargarProgramacion = ref(0)
const producirProgramar = ref(null)
function abrirProgramacion(id = null) {
  enfocarProgramacion.value = id
  showProgramacion.value = true
}
function programarDesde(datos) {
  producirInicial.value = null
  producirProgramar.value = datos
  showProducir.value = true
}
function abrirProducir() {
  producirInicial.value = null
  producirProgramar.value = null
  showProducir.value = true
}
function alCrearFabricacion() {
  recargarProgramacion.value++
  refrescarEnElSitio()
}
const veProgramacion = computed(() => auth.isSupervisor || auth.puedeProduccion || auth.gestionaProduccion)
// Una pieza programada que espera su día: sale con su fecha en la tarjeta.
const esperaSuDia = (p) => p.estado === 'pendiente' && !!p.programada_para && !!p.plan && !p.plan.arrancada_at
const MESES_CORTOS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
const DIAS_CORTOS = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb']
function diaCorto(s) {
  const [y, m, d] = String(s).slice(0, 10).split('-').map(Number)
  const f = new Date(y, m - 1, d)
  return `${DIAS_CORTOS[f.getDay()]} ${d} ${MESES_CORTOS[m - 1]}`
}
{
  const q = route.query.programacion
  if (q) {
    abrirProgramacion(q === 'hoy' ? 'hoy' : Number(q))
    router.replace({ query: {} })
  }
}
// Qué fabricar para la Reserva (Fase 2 paso 4): de la lista se abre Producir ya lleno.
const showSugerido     = ref(false)
const producirInicial  = ref(null)
function producirSugerido(p) {
  showSugerido.value = false
  producirProgramar.value = null
  producirInicial.value = { productos: [{ id: p.producto_id, nombre: p.producto, categoria: p.categoria }], cantidad: p.sugerido }
  showProducir.value = true
}
const pasosSeleccionados = ref([]) // [{tipo_proceso, orden}] en orden de selección
// Si los pasos marcados salieron de la plantilla del taller, de qué mueble.
const pasosDePlantillaDe = ref(null)
const ajustesSistema = useAjustesSistema()
const prefabElegido = ref(null) // prefabricado que se usa al arrancar (fase 2)
// Solo al arrancar una pieza que no ha empezado, de catálogo y que no es una
// restauración (el mueble del cliente no sale de un esqueleto).
const prefabProductoId = computed(() => {
  const p = produccionSeleccionada.value
  if (!p || p.prefabricado_id || (p.pasos ?? []).some(x => x.estado === 'completado')) return null
  if (!['pendiente', 'retrasado'].includes(p.estado) || p.orden_item?.es_restauracion) return null
  return p.orden_item?.producto_id ?? p.producto_id ?? null
})
const pasoSelectorRef   = ref(null)

watch(nuevoEstado, (val) => {
  if (val === 'en_proceso') {
    nextTick(() => pasoSelectorRef.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }))
  }
})

function togglePaso(tipo) {
  const idx = pasosSeleccionados.value.findIndex(p => p.tipo_proceso === tipo)
  if (idx !== -1) {
    pasosSeleccionados.value.splice(idx, 1)
    // Recalcular órdenes
    pasosSeleccionados.value = pasosSeleccionados.value.map((p, i) => ({ ...p, orden: i + 1 }))
  } else {
    pasosSeleccionados.value.push({ tipo_proceso: tipo, orden: pasosSeleccionados.value.length + 1 })
  }
}

function ordenDePaso(tipo) {
  return pasosSeleccionados.value.find(p => p.tipo_proceso === tipo)?.orden ?? null
}

const estadosOpts = [
  { value: '',                     label: 'Todos' },
  { value: 'pendiente',            label: 'Pendiente' },
  { value: 'en_proceso',           label: 'En proceso' },
  { value: 'pendiente_despachador',label: 'En despacho prod.' },
  { value: 'listo',                label: 'Listo' },
  { value: 'en_reserva',           label: 'En reserva' },
  { value: 'retrasado',            label: 'Retrasado' },
  { value: 'entregado',            label: 'Entregado' },
  { value: 'cancelado',            label: 'Cancelado' },
]

// Lo guardado con un nombre que la plantilla ya no tiene (una orden vieja con
// "Material" antes de partirlo en base y cubierta, 2026-12-12) también se ve.
const ETIQUETAS_VIEJAS = { material: 'Material', material_base: 'Base', material_cubierta: 'Cubierta', color_material: 'Color/acabado' }
function specsFueraDelTemplate(specs, template) {
  const delTemplate = new Set(template.campos.map(c => c.key))
  return Object.entries(specs)
    .filter(([k, v]) => !delTemplate.has(k) && k !== 'notas' && !k.startsWith('_') && !['retapizar', 'trabajo'].includes(k)
      && ((typeof v === 'string' && v.trim() !== '') || (typeof v === 'number' && Number.isFinite(v))))
    .map(([k, v]) => `${ETIQUETAS_VIEJAS[k] ?? k.replace(/_/g, ' ')}: ${v}`)
}

/** Las specs de un ítem de orden o, si es para la Reserva, las de la producción. */
function specsResumen(item) {
  const specs = item?.specs_personalizacion
  if (!specs) return ''
  const cat      = item.producto?.categoria || item.categoria_custom
  const template = SPECS_TEMPLATES[resolverCategoria(cat)] ?? SPECS_TEMPLATES['generico']
  const partes   = []
  for (const campo of template.campos) {
    const val = specs[campo.key]
    if (val === null || val === undefined || val === '') continue
    // Sin unidad: el valor guardado no siempre está en la unidad del template
    // (a veces se digita en metros aunque el campo se llame "_cm").
    partes.push(`${campo.label}: ${val}`)
  }
  partes.push(...specsFueraDelTemplate(specs, template))
  if (specs.notas) partes.push(`Notas: ${specs.notas}`)
  return partes.join(' · ')
}

function specsResumenReserva(p) {
  const specs = p?.specs
  if (!specs) return ''
  const cat      = p.producto?.categoria
  const template = SPECS_TEMPLATES[resolverCategoria(cat)] ?? SPECS_TEMPLATES['generico']
  const partes   = []
  for (const campo of template.campos) {
    const val = specs[campo.key]
    if (val === null || val === undefined || val === '') continue
    partes.push(`${campo.label}: ${val}`)
  }
  partes.push(...specsFueraDelTemplate(specs, template))
  if (specs.notas) partes.push(`Notas: ${specs.notas}`)
  return partes.join(' · ')
}

function pasoActualLabel(p) {
  if (!p.pasos || p.pasos.length === 0) return null
  const activo = p.pasos.find(x => x.estado === 'en_proceso')
  if (activo) return { label: labelProceso(activo.tipo_proceso), cls: 'bg-blue-100 text-blue-700' }
  const pendiente = p.pasos.find(x => x.estado === 'pendiente')
  if (pendiente) return { label: `Próx: ${labelProceso(pendiente.tipo_proceso)}`, cls: 'bg-gray-100 text-gray-500' }
  const todos = p.pasos.every(x => x.estado === 'completado')
  if (todos && p.estado !== 'listo') return { label: 'Todos los pasos listos', cls: 'bg-green-100 text-green-700' }
  return null
}

/** El paso que se está haciendo ahora, si hay alguno. */
function pasoEnCurso(p) {
  return (p.pasos ?? []).find(x => x.estado === 'en_proceso') ?? null
}

/**
 * Los nombres de quienes están (o estuvieron) en un paso.
 *
 * Los pasos viejos sólo tienen la lista de nombres escritos a mano; se
 * respetan para que una orden anterior al cambio no se quede sin nadie.
 */
function nombresDePaso(paso) {
  const reales = (paso?.participantes ?? []).map(x => x.usuario?.nombre ?? x.nombre).filter(Boolean)
  return reales.length ? reales : (paso?.trabajadores ?? [])
}

function horasDePaso(paso) {
  const con = (paso?.participantes ?? []).filter(x => x.horas != null)
  if (!con.length) return null
  return con.reduce((s, x) => s + Number(x.horas), 0)
}

function labelProceso(tipo) {
  const m = new Proxy({}, { get: (_, k) => nombreProceso(String(k)) })
  return m[tipo] ?? tipo
}

/**
 * De qué clase es la pieza, para verlo de un vistazo en la tarjeta:
 *  - Fabricación: lo que se manda a fabricar (de una orden o desde "Producir").
 *  - Personalizado: producto que existe pero con cambios.
 *  - Diseño especial: no existe en catálogo, se hace desde cero.
 *  - Restauración: el mueble del cliente.
 *  - Cambio de tela: un mueble que está en la tienda y se retapiza.
 */
function tipoProduccion(p) {
  if (p.destino === 'reserva') {
    return { label: '🏭 Fabricación', cls: 'bg-purple-100 text-purple-700' }
  }
  const t = p.orden_item?.tipo_item
  if (t === 'restauracion' || p.orden_item?.es_restauracion) {
    return { label: '🛠️ Restauración', cls: 'bg-amber-100 text-amber-700' }
  }
  if (t === 'diseno_especial') return { label: '🎨 Diseño especial', cls: 'bg-pink-100 text-pink-700' }
  if (t === 'personalizado')   return { label: '✏️ Personalizado',   cls: 'bg-indigo-100 text-indigo-700' }
  // El sofá ya existe y está en la tienda: hay que ir por él, no hacerlo.
  if (t === 'retapizar') {
    // Cambio de tela, de color o arreglo: todos son un mueble de la tienda.
    const trabajo = p.orden_item?.specs_personalizacion?.trabajo
    const icono   = { color: '🎨', arreglo: '🔧', modificacion: '🪚' }[trabajo] ?? '🧵'
    return { label: `${icono} ${p.orden_item?.trabajo_fabrica_label || 'Cambio de tela'}`, cls: 'bg-orange-100 text-orange-700' }
  }
  return { label: '🔨 Fabricación', cls: 'bg-blue-100 text-blue-700' }
}

/**
 * A dónde va una fabricación interna: se decide al cerrar el último paso del
 * taller, así que hasta entonces está por definir.
 */
function destinoFabricacion(p) {
  // Guardada a medio hacer (2026-12-11): mismo estado que la Reserva, pero no es stock para vender.
  if (p.prefabricado_id) return 'Prefabricados'
  if (p.estado === 'en_reserva' || p.depositado_at) return 'Reserva de Fábrica'
  if (p.estado === 'pendiente_despachador' || p.pasos?.some(x => x.tipo_proceso === 'despacho')) return 'Despacho'
  if (p.estado === 'listo' || p.estado === 'entregado') return 'Despacho'
  return 'Se elige al terminar (Reserva, Despacho o Prefabricados)'
}

function badgeInfo(p) {
  if (p.estado === 'cancelado') {
    return { label: 'Cancelado', cls: 'bg-gray-100 text-gray-500' }
  }
  if (p.estado === 'pendiente') {
    return { label: 'Pendiente', cls: 'bg-yellow-100 text-yellow-700' }
  }
  if (p.estado === 'en_reserva' && p.prefabricado_id) {
    return { label: 'En prefabricados', cls: 'bg-amber-100 text-amber-700' }
  }
  if (p.estado === 'pendiente_despachador') {
    return { label: 'En despacho prod.', cls: 'bg-purple-100 text-purple-700' }
  }
  if (p.estado === 'retrasado' || (p.estado === 'en_proceso' && p.dias_restantes !== null && p.dias_restantes < 0)) {
    return { label: 'Retrasado', cls: 'bg-red-100 text-red-700' }
  }
  const labels = {
    en_proceso: { label: 'En proceso',       cls: 'bg-green-100 text-green-700' },
    listo:      { label: 'Listo p/ entrega', cls: 'bg-blue-100 text-blue-700' },
    en_reserva: { label: 'En reserva',       cls: 'bg-purple-100 text-purple-700' },
    entregado:  { label: 'Entregado',        cls: 'bg-gray-100 text-gray-500' },
  }
  return labels[p.estado] || { label: p.estado, cls: 'bg-gray-100 text-gray-500' }
}

function estadoIcon(p) {
  if (p.estado === 'cancelado') return NoSymbolIcon
  if (p.estado === 'entregado' || p.estado === 'listo' || p.estado === 'en_reserva') return CheckCircleIcon
  if (p.estado === 'retrasado' || (p.estado === 'en_proceso' && p.dias_restantes !== null && p.dias_restantes < 0)) return ExclamationTriangleIcon
  return ClockIcon
}

async function loadTiendas() {
  try {
    const { data } = await getTiendas()
    tiendas.value = data
  } catch {}
}

/**
 * Fijar la ORDEN de este paso, no el paso: en el taller uno dice "esta orden
 * primero" y asi suben juntas todas sus piezas. Se vuelve a pedir la lista
 * porque viene paginada y la fijada puede estar en otra pagina.
 */
async function toggleFijada(p) {
  const ordenId = p.orden_item?.orden?.id
  if (!ordenId) return
  const antes = !!p.fijada
  p.fijada = !antes
  try {
    if (antes) await quitarFijada(ordenId)
    else       await fijarOrden(ordenId)
    await refrescarEnElSitio()
  } catch {
    p.fijada = antes
    toast.error('No se pudo cambiar la fijacion.')
  }
}

let pedidoLista = 0   // al escribir rápido, la respuesta vieja se bota

/**
 * @param {number}  page     Página a pedir.
 * @param {boolean} append   Sumar al final (scroll infinito) o reemplazar.
 * @param {number}  porPagina  Cuántos traer; más de 20 sirve para rehacer de
 *   una sola vez lo que el usuario ya había bajado.
 */
async function fetchProduccion(page = 1, append = false, porPagina = 20) {
  const mio = append ? pedidoLista : ++pedidoLista
  // El spinner de pantalla completa solo cuando no hay nada que mostrar. Si
  // se pusiera siempre, la lista desaparecería un instante, la página se
  // quedaría sin altura y el navegador devolvería el scroll a cero: es lo que
  // te sacaba del sitio cada vez que guardabas algo.
  if (page === 1 && ! producciones.value.length) {
    loading.value = true
  } else if (page > 1) {
    loadingMore.value = true
  }

  try {
    const pagina = { page }
    if (porPagina !== 20) pagina.per_page = porPagina

    // Los números del filtro por paso, al día con la lista (no frena la lista).
    if (page === 1) cargarPorPaso()

    // Las páginas que siguen salen de donde salió la primera.
    let enTodo = append && ampliada.value
    let { data } = await getProduccion({ ...pagina, ...paramsDeLaLista(enTodo) })
    if (mio !== pedidoLista) return

    // Con los filtros puestos no está: se busca en todo Producción.
    if (!append && !data.data?.length && busqueda.value.trim() && filtrosPuestos.value.length) {
      const otra = await getProduccion({ ...pagina, ...paramsDeLaLista(true) })
      if (mio !== pedidoLista) return
      if (otra.data.data?.length) { data = otra.data; enTodo = true }
    }
    ampliada.value = enTodo

    const list = data.data ?? []
    if (append) {
      producciones.value = [...producciones.value, ...list]
    } else {
      producciones.value = list
    }

    hasMore.value = data.current_page < data.last_page
    // Al pedir varias páginas de golpe, la "página actual" pasa a ser la
    // última que ya se tiene; si no, el scroll infinito volvería a pedir las
    // que acaba de traer.
    currentPage.value = Math.ceil(producciones.value.length / 20) || 1
  } catch {
    if (page === 1 && ! producciones.value.length) producciones.value = []
  } finally {
    if (mio === pedidoLista) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

/**
 * Volver a pedir la lista dejando la pantalla donde estaba.
 *
 * Se piden de una vez todas las páginas que el usuario ya había bajado: si se
 * le devolvieran solo las primeras 20, el sitio donde iba dejaría de existir.
 */
async function refrescarEnElSitio() {
  await sinPerderElSitio(() =>
    fetchProduccion(1, false, tamanoParaRecargar(currentPage.value))
  )
  setupObserver()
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

async function loadMore() {
  if (loadingMore.value || !hasMore.value) return
  await fetchProduccion(currentPage.value + 1, true)
}

// ── Devolver al taller lo que ya salió de él ───────────────────────────────
// La pieza está esperando el camión y aparece el problema. Vuelve al paso que
// se elija, y solo se rehacen los pasos que hagan falta.
const retorno = ref(null)   // { produccionId, nombre }

/** Las piezas que ya salieron del taller y todavía no se entregan. */
function sePuedeDevolver(p) {
  return ['pendiente_despachador', 'listo'].includes(p.estado)
}

function abrirRetorno(p) {
  retorno.value = {
    produccionId: p.id,
    nombre: p.orden_item?.producto?.nombre || p.orden_item?.nombre_custom || p.producto?.nombre || 'Producto',
  }
}

/**
 * Marcada "entregado" a mano pero el cliente no la ha recibido: pasó con
 * varias piezas que seguían en ebanistería. Se deja cambiar para ponerla en
 * "listo", que cierra sus pasos y la deja para el camión.
 */
function entregadoSinSalir(p) {
  const item = p.orden_item
  return p.estado === 'entregado' && !!item && !item.devuelto_en
    && (item.cantidad_entregada ?? 0) < (item.cantidad ?? 0)
}

function openModal(p) {
  produccionSeleccionada.value = p
  nuevoEstado.value = p.estado
  motivoRetraso.value = ''
  quePasaAlCancelar.value = ''
  pasosSeleccionados.value = []
  prefabElegido.value = null
  pasosDePlantillaDe.value = null
  // Si ya tiene pasos, pre-cargarlos
  if (p.pasos && p.pasos.length > 0) {
    pasosSeleccionados.value = p.pasos
      .filter(x => x.estado !== 'completado')
      .map(x => ({ tipo_proceso: x.tipo_proceso, orden: x.orden }))
      .sort((a, b) => a.orden - b.orden)
  } else if (p.plan?.pasos?.length) {
    // Programada (2026-12-22): los pasos que se escogieron al programarla.
    pasosSeleccionados.value = [...p.plan.pasos]
      .sort((a, b) => a.orden - b.orden)
      .map((x, i) => ({ tipo_proceso: x.tipo_proceso, orden: i + 1 }))
  } else if (!p.orden_item?.es_restauracion) {
    // Sin pasos todavía: los de la plantilla de su tipo de mueble (Gestión →
    // Ajustes → Taller). Se pueden cambiar antes de guardar.
    const item = p.orden_item
    const tipo = tipoDeMueble(
      item?.producto?.categoria || item?.categoria_custom || p.producto?.categoria,
      item?.producto?.nombre || item?.nombre_custom || p.producto?.nombre,
    )
    const deP = pasosDePlantilla(ajustesSistema.value.plantillas_taller, tipo, tiposProceso.value,
      p.destino === 'reserva' ? ['despacho'] : [])
    if (deP) {
      pasosSeleccionados.value = deP.pasos
      pasosDePlantillaDe.value = deP.titulo
    }
  }
  mostrarModal.value = true
}

async function guardarEstado() {
  if (!nuevoEstado.value) return
  if (nuevoEstado.value === 'retrasado' && !motivoRetraso.value.trim()) {
    toast.error('Debes indicar el motivo del retraso.')
    return
  }
  if (nuevoEstado.value === 'en_proceso' && pasosSeleccionados.value.length === 0) {
    toast.error('Debes seleccionar al menos un proceso de producción.')
    return
  }
  if (cancelaConOrden.value && !quePasaAlCancelar.value) {
    toast.error('Escoge qué pasa con el producto en la orden.')
    return
  }

  modalLoading.value = true
  try {
    const data = { estado: nuevoEstado.value }
    if (cancelaConOrden.value) data.que_pasa = quePasaAlCancelar.value
    if (motivoRetraso.value.trim()) {
      data.motivo_retraso = motivoRetraso.value.trim()
    }
    if (nuevoEstado.value === 'en_proceso') {
      data.pasos = pasosSeleccionados.value
      if (prefabProductoId.value) Object.assign(data, datosPrefabricado(prefabElegido.value, pasosSeleccionados.value))
    }
    const { data: actualizada } = await updateProduccion(produccionSeleccionada.value.id, data)
    mostrarModal.value = false

    // Se retoca la fila en su sitio en vez de recargar la lista entera. Antes
    // se volvía a pedir todo, y quien había bajado a buscar una pieza acababa
    // arriba del todo y tenía que volver a bajar. Solo se copia lo que el
    // guardado pudo cambiar: el resto de la tarjeta —el vendedor, la marca de
    // fijada— no viene en esta respuesta y se perdería.
    const fila = producciones.value.find(p => p.id === produccionSeleccionada.value.id)
    if (fila && actualizada) {
      Object.assign(fila, {
        estado:          actualizada.estado,
        pasos:           actualizada.pasos ?? fila.pasos,
        fecha_real:      actualizada.fecha_real,
        motivo_retraso:  actualizada.motivo_retraso,
        dias_restantes:  actualizada.dias_restantes ?? fila.dias_restantes,
      })
    } else {
      await refrescarEnElSitio()
    }
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al actualizar el estado.')
  } finally {
    modalLoading.value = false
  }
}

function diasInfo(p) {
  const d = p.dias_restantes
  if (d === null || d === undefined) return null

  const inicio = new Date(String(p.fecha_inicio).substring(0, 10) + 'T00:00:00')
  const fin    = new Date(String(p.fecha_compromiso).substring(0, 10) + 'T00:00:00')
  const total  = Math.max(1, Math.round((fin - inicio) / 86400000))
  const mitad  = total / 2

  let cls, texto
  if (d <= 0) {
    cls   = 'bg-red-100 text-red-700'
    texto = d === 0 ? 'Vence hoy' : `${Math.abs(d)} día${Math.abs(d) !== 1 ? 's' : ''} de retraso`
  } else if (d <= 5) {
    cls   = 'bg-red-100 text-red-700'
    texto = `${d} día${d !== 1 ? 's' : ''} restante${d !== 1 ? 's' : ''}`
  } else if (d < mitad) {
    cls   = 'bg-yellow-100 text-yellow-700'
    texto = `${d} días restantes`
  } else {
    cls   = 'bg-green-100 text-green-700'
    texto = `${d} días restantes`
  }

  return { cls, texto }
}

function formatFecha(dateStr) {
  if (!dateStr) return '—'
  const d = new Date(String(dateStr).substring(0, 10) + 'T00:00:00')
  return d.toLocaleDateString('es-CO', { day: '2-digit', month: 'short', year: 'numeric' })
}

function applyFilters() {
  showFilters.value = false
  currentPage.value = 1
  fetchProduccion(1, false)
  setupObserver()
}

function clearFilters() {
  filtros.value = { estado: '', tienda_id: '', paso: '', paso_modo: 'ahora' }
  busqueda.value = ''
  showFilters.value = false
  currentPage.value = 1
  fetchProduccion(1, false)
  setupObserver()
}

function buscar() {
  currentPage.value = 1
  fetchProduccion(1, false)
  setupObserver()
}

// ── Hoja para la fábrica ──────────────────────────────────────────────────────
//
// El taller trabaja en papel: alguien imprime lo que hay que sacar y lo pega en
// la pared. Por eso se puede escoger a mano cuáles van —"estas cinco son las de
// esta semana"— o sacar de un golpe todo lo que está en el taller ahora.

const exportando  = ref(false)
const modoElegir  = ref(false)
/** Lo marcado, por id. Se guarda la pieza entera: la lista se recarga sola
 *  (realtime, scroll) y perder lo elegido a mitad de camino enfurece. */
const elegidas    = ref(new Map())
const mostrarExportar = ref(false)

function toggleElegida(p) {
  if (elegidas.value.has(p.id)) elegidas.value.delete(p.id)
  else elegidas.value.set(p.id, p)
}

function elegirTodasVisibles() {
  for (const p of producciones.value) elegidas.value.set(p.id, p)
}

function limpiarEleccion() {
  elegidas.value.clear()
}

function empezarAElegir() {
  mostrarExportar.value = false
  modoElegir.value = true
}

function salirDeElegir() {
  modoElegir.value = false
  limpiarEleccion()
}

/** En modo elegir la tarjeta marca; si no, abre la orden como siempre. */
function clickTarjeta(p) {
  if (modoElegir.value) return toggleElegida(p)
  const id = p.orden_item?.orden?.id
  if (id) router.push({ name: 'orden-detalle', params: { id } })
}

/** En qué va la pieza, dicho para alguien que la va a leer en un papel. */
function pasoTextoExcel(p) {
  const pasos = p.pasos ?? []
  if (!pasos.length) return 'Sin pasos definidos'

  const enCurso = pasos.find(x => x.estado === 'en_proceso')
  if (enCurso) return labelProceso(enCurso.tipo_proceso)

  const pendiente = pasos.find(x => x.estado === 'pendiente')
  if (pendiente) return `Por empezar: ${labelProceso(pendiente.tipo_proceso)}`

  return pasos.every(x => x.estado === 'completado') ? 'Todos los pasos listos' : '—'
}

function avanceTexto(p) {
  const pasos = p.pasos ?? []
  if (!pasos.length) return ''
  const hechos = pasos.filter(x => x.estado === 'completado').length
  return `${hechos} de ${pasos.length}`
}

function fechaCorta(dateStr) {
  if (!dateStr) return ''
  return new Date(String(dateStr).substring(0, 10) + 'T00:00:00').toLocaleDateString('es-CO')
}

function filaExcel(p) {
  const esReserva = p.destino === 'reserva'
  return {
    'Orden':            esReserva ? 'Fabricación interna' : (p.orden_item?.orden?.referencia ?? ('#' + (p.orden_item?.orden?.numero_orden ?? p.orden_item?.orden?.id ?? ''))),
    'Tipo':             tipoProduccion(p).label.replace(/^\S+\s/, ''),
    'Cliente':          esReserva ? '' : (p.orden_item?.orden?.cliente?.nombre ?? ''),
    'Producto':         p.orden_item?.producto?.nombre || p.orden_item?.nombre_custom || p.producto?.nombre || '',
    // La medida o la tela que se vendió: "CAMA MIAMI" sola no se puede fabricar.
    'Variante':         p.orden_item?.variante_texto ?? p.variante_detalle ?? '',
    'Cantidad':         Number(p.orden_item?.cantidad ?? p.cantidad) || 1,
    'Paso actual':      pasoTextoExcel(p),
    'Avance':           avanceTexto(p),
    'Fecha de entrega': fechaCorta(p.fecha_compromiso),
    'Estado':           badgeInfo(p).label,
    'Tienda':           esReserva ? 'Fábrica' : (p.orden_item?.orden?.tienda?.nombre ?? ''),
    // Medidas y acabados: sin esto el papel no sirve para fabricar.
    'Detalle':          specsResumen(p.orden_item) || specsResumenReserva(p),
  }
}

/** Lo que sale primero va arriba: es el orden en que se trabaja. */
function porFechaDeEntrega(a, b) {
  const fa = a.fecha_compromiso ?? '9999-12-31'
  const fb = b.fecha_compromiso ?? '9999-12-31'
  return String(fa).localeCompare(String(fb))
}

function bajarExcel(lista) {
  if (!lista.length) {
    toast.error('No hay piezas para poner en la hoja.')
    return false
  }
  exportarExcel([...lista].sort(porFechaDeEntrega).map(filaExcel), {
    nombreArchivo: 'produccion_fabrica',
    hoja: 'Producción',
  })
  return true
}

/** Todas las páginas de un filtro, no sólo lo que alcanzó a cargar la pantalla. */
async function traerTodo(params) {
  const todas = []
  let page = 1
  let lastPage = 1
  do {
    const { data } = await getProduccion({ ...params, page })
    todas.push(...(data.data ?? []))
    lastPage = data.last_page ?? 1
    page++
  } while (page <= lastPage)
  return todas
}

/**
 * Lo que está en el taller ahora: arrancado y todavía adentro. Se piden los dos
 * estados por separado —y no todo sin filtro— porque "todo" arrastra el
 * histórico entero de piezas ya entregadas.
 */
async function excelDelTaller() {
  if (exportando.value) return
  exportando.value = true
  try {
    const base = {}
    if (filtros.value.tienda_id) base.tienda_id = filtros.value.tienda_id
    if (busqueda.value)          base.search    = busqueda.value

    const [enProceso, retrasadas] = await Promise.all([
      traerTodo({ ...base, estado: 'en_proceso' }),
      traerTodo({ ...base, estado: 'retrasado' }),
    ])

    if (bajarExcel([...enProceso, ...retrasadas])) mostrarExportar.value = false
  } catch {
    toast.error('No se pudo generar el Excel. Intenta de nuevo.')
  } finally {
    exportando.value = false
  }
}

/** Lo mismo que se está viendo en pantalla, con sus filtros y todas sus páginas. */
async function excelConFiltros() {
  if (exportando.value) return
  exportando.value = true
  try {
    if (bajarExcel(await traerTodo(paramsDeLaLista(ampliada.value)))) mostrarExportar.value = false
  } catch {
    toast.error('No se pudo generar el Excel. Intenta de nuevo.')
  } finally {
    exportando.value = false
  }
}

/** Sólo las marcadas a mano, con lo último que se sepa de cada una. */
function excelDeLoElegido() {
  const lista = [...elegidas.value.entries()].map(
    ([id, guardada]) => producciones.value.find(x => x.id === id) ?? guardada
  )
  if (bajarExcel(lista)) salirDeElegir()
}

const { listen } = useRealtime()

onMounted(async () => {
  cargarTipos()   // nombres y colores de los procesos
  loadTiendas()     // para el filtro: la lista no la espera
  await fetchProduccion(1, false)
  setupObserver()

  // Un cambio de otra persona no puede sacarte de donde estabas mirando: se
  // refresca por debajo y la pantalla se queda donde está.
  listen('produccion', 'produccion.actualizada', () => refrescarEnElSitio())
})

onUnmounted(() => {
  if (observer) observer.disconnect()
})
</script>

<template>
  <div class="p-4 pantalla space-y-3 pb-8">
    <!-- Header. Envuelve porque en un teléfono no caben los cuatro botones. -->
    <div class="flex items-center flex-wrap gap-2">
      <div class="flex items-center gap-2 flex-1">
        <BotonAtras />
        <h2 class="text-lg font-bold text-gray-800">Producción</h2>
      </div>
      <button
        v-if="auth.isSupervisor || auth.puedeProduccion"
        @click="router.push({ name: 'carga-trabajo' })"
        class="text-sm text-gray-600 font-medium px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 transition-colors flex items-center gap-1"
        title="Cuántas piezas hay, cuáles no han arrancado y cuántas le esperan a cada paso"
      >
        <QueueListIcon class="w-4 h-4" />
        Carga
      </button>
      <!-- Piezas a medio hacer guardadas en la fábrica (2026-12-11) -->
      <button
        v-if="auth.isSupervisor || auth.puedeProduccion || auth.puedeReserva"
        @click="router.push({ name: 'reserva', query: { vista: 'prefabricados' } })"
        class="text-sm text-gray-600 font-medium px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 transition-colors"
        title="Esqueletos y piezas a medio hacer guardadas en la fábrica"
      >
        Prefabricados
      </button>
      <button
        @click="alternarPorEntregar"
        :title="porEntregar ? 'Volver al orden por estado' : 'Ver primero lo que se entrega antes'"
        :class="['text-sm font-medium px-3 py-1.5 rounded-lg border transition-colors flex items-center gap-1',
          porEntregar
            ? 'bg-amber-500 text-white border-amber-500 hover:bg-amber-600'
            : 'text-amber-700 border-amber-200 hover:bg-amber-50']"
      >
        <CalendarDaysIcon class="w-4 h-4" />
        Por entregar
      </button>
      <button
        @click="mostrarExportar = true"
        class="text-sm text-green-700 font-medium px-3 py-1.5 rounded-lg border border-green-200 hover:bg-green-50 transition-colors flex items-center gap-1"
        title="Sacar la hoja de trabajo para la fábrica"
      >
        <TableCellsIcon class="w-4 h-4" />
        Excel
      </button>
      <button
        @click="showFilters = !showFilters"
        class="relative text-sm text-blue-600 font-medium px-3 py-1.5 rounded-lg border border-blue-200 hover:bg-blue-50 transition-colors flex items-center gap-1"
      >
        <FunnelIcon class="w-4 h-4" />
        {{ showFilters ? 'Cerrar' : 'Filtros' }}
        <span v-if="hayFiltros" class="absolute -top-1 -right-1 w-2.5 h-2.5 rounded-full bg-blue-600 ring-2 ring-white" title="Hay filtros puestos"></span>
      </button>
      <button
        v-if="auth.gestionaProduccion"
        @click="showProcesos = true"
        class="text-sm text-gray-600 font-medium px-3 py-1.5 rounded-lg border border-gray-200 hover:bg-gray-50 transition-colors flex items-center gap-1"
        title="Crear o cambiar los procesos del taller"
      >
        <Cog6ToothIcon class="w-4 h-4" />
        Procesos
      </button>
      <!-- El plan del taller por día o semana (2026-12-22) -->
      <button
        v-if="veProgramacion"
        @click="abrirProgramacion('hoy')"
        class="text-sm text-indigo-700 font-medium px-3 py-1.5 rounded-lg border border-indigo-200 hover:bg-indigo-50 transition-colors flex items-center gap-1"
        title="Qué se fabrica cada día o semana, cuántos y quién lo hace"
      >
        <CalendarDaysIcon class="w-4 h-4" />
        Programación
      </button>
      <button
        v-if="auth.gestionaProduccion"
        @click="showSugerido = true"
        class="text-sm text-purple-700 font-medium px-3 py-1.5 rounded-lg border border-purple-200 hover:bg-purple-50 transition-colors flex items-center gap-1"
        title="Lo que se vende y no alcanza, y lo que está bajo el mínimo de la Reserva"
      >
        Qué fabricar
      </button>
      <button
        v-if="auth.gestionaProduccion"
        @click="abrirProducir"
        class="text-sm text-white font-medium px-3 py-1.5 rounded-lg bg-purple-600 hover:bg-purple-700 transition-colors flex items-center gap-1"
        title="Fabricación interna sin orden: al terminar va a la Reserva o a despacho"
      >
        <ArchiveBoxIcon class="w-4 h-4" />
        Producir
      </button>
    </div>

    <!-- Buscador -->
    <Buscador
      v-model="busqueda"
      placeholder="Cliente, producto o número de orden..."
      fuente="produccion" :sin-resultados="!loading && !producciones.length" @buscar="buscar"
    />

    <!-- Lo que volvió del camión y espera decisión. Va arriba de todo: mientras
         nadie resuelva, hay un mueble parado y un cliente esperando. Al
         resolverla, la pieza que vuelve al taller aparece en la lista de abajo,
         así que se recarga. -->
    <div v-show="!busqueda.trim()" class="empty:hidden"><DevolucionesPendientes @resuelta="fetchProduccion(1)" /></div>

    <!-- Garantías: lo que se dañó después de entregado y espera dictamen, que
         lo recojan o la visita a domicilio. Hay un plazo legal corriendo. -->
    <div v-show="!busqueda.trim()" class="empty:hidden"><GarantiasPendientes @resuelta="fetchProduccion(1)" /></div>

    <p v-if="!auth.gestionaProduccion" class="text-[11px] text-gray-500 bg-gray-50 border border-gray-200 rounded-lg px-2.5 py-1.5">
      Estás viendo en qué va el taller. Para arrancar procesos o cambiarle el estado a
      una pieza hace falta el permiso de gestionar producción.
    </p>

    <!-- En qué paso va. Los pasos son los de Procesos (se crean y se
         renombran allá); cada uno dice cuántas piezas están ahí ahora. -->
    <div v-if="porPaso" class="space-y-2">
      <FilaDesliza class="flex gap-1.5 overflow-x-auto pb-1 -mx-4 px-4 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
        <button
          type="button"
          @click="escogerPaso('')"
          :class="!filtros.paso ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-200'"
          class="shrink-0 rounded-full border px-3 py-1.5 text-xs font-semibold"
        >Todos</button>
        <button
          v-if="porPaso.sin_arrancar || filtros.paso === 'sin_arrancar'"
          type="button"
          @click="escogerPaso('sin_arrancar')"
          :class="filtros.paso === 'sin_arrancar' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-200'"
          class="shrink-0 rounded-full border px-3 py-1.5 text-xs font-semibold flex items-center gap-1.5"
        >
          Sin arrancar
          <span :class="filtros.paso === 'sin_arrancar' ? 'bg-white/25 text-white' : 'bg-gray-100 text-gray-600'" class="rounded-full px-1.5 min-w-5 text-center">{{ porPaso.sin_arrancar }}</span>
        </button>
        <button
          v-for="p in botonesPaso"
          :key="p.clave"
          type="button"
          @click="escogerPaso(p.clave)"
          :class="filtros.paso === p.clave
            ? 'bg-blue-600 text-white border-blue-600'
            : (p.ahora || p.despues ? 'bg-white text-gray-700 border-gray-200' : 'bg-white text-gray-400 border-gray-200')"
          class="shrink-0 rounded-full border px-3 py-1.5 text-xs font-semibold flex items-center gap-1.5"
          :title="`${p.ahora} ahí ahora · ${p.despues} le llegan después`"
        >
          {{ p.nombre }}
          <span
            :class="filtros.paso === p.clave ? 'bg-white/25 text-white' : (p.ahora ? clasesDeColor(p.color) : 'bg-gray-100 text-gray-500')"
            class="rounded-full px-1.5 min-w-5 text-center"
          >{{ p.ahora }}</span>
        </button>
      </FilaDesliza>

      <template v-if="pasoEscogido">
        <div class="flex bg-gray-100 rounded-xl p-1 text-xs font-semibold">
          <button
            type="button"
            @click="escogerModoPaso('ahora')"
            :class="filtros.paso_modo !== 'despues' ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500'"
            class="flex-1 rounded-lg py-1.5"
          >Están ahí ahora · {{ pasoEscogido.ahora }}</button>
          <button
            type="button"
            @click="escogerModoPaso('despues')"
            :class="filtros.paso_modo === 'despues' ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500'"
            class="flex-1 rounded-lg py-1.5"
          >Le llegan después · {{ pasoEscogido.despues }}</button>
        </div>
        <p class="text-[11px] text-gray-500 px-1">
          <template v-if="filtros.paso_modo === 'despues'">
            Piezas que todavía tienen que pasar por {{ pasoEscogido.nombre }}: hoy van en un paso anterior.
          </template>
          <template v-else>
            Piezas que están en {{ pasoEscogido.nombre }} en este momento.
          </template>
        </p>
      </template>
      <p v-else-if="filtros.paso === 'sin_arrancar'" class="text-[11px] text-gray-500 px-1">
        Piezas que nadie ha mandado al taller todavía (incluye lo programado que espera su día).
      </p>
    </div>

    <!-- Filtros -->
    <div v-if="showFilters" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Estado</label>
        <select v-model="filtros.estado" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option v-for="e in estadosOpts" :key="e.value" :value="e.value">{{ e.label }}</option>
        </select>
      </div>
      <div v-if="auth.isSupervisor">
        <label class="block text-xs font-medium text-gray-500 mb-1">Tienda</label>
        <select v-model="filtros.tienda_id" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option value="">Todas</option>
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
        </select>
      </div>
      <div class="flex gap-2">
        <button @click="clearFilters" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2 text-sm font-semibold hover:bg-gray-200">Limpiar</button>
        <button @click="applyFilters" class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700">Aplicar</button>
      </div>
    </div>

    <!-- Elegir a mano cuáles van en la hoja. Va pegado arriba: se marca
         bajando por la lista y el botón de generar tiene que seguir a la vista. -->
    <div v-if="modoElegir" class="sticky top-0 z-20 bg-green-700 text-white rounded-xl px-3 py-2.5 shadow-md space-y-2">
      <div class="flex items-center gap-2">
        <p class="text-sm font-semibold flex-1">
          {{ elegidas.size }} pieza{{ elegidas.size === 1 ? '' : 's' }} para la hoja
        </p>
        <button @click="elegirTodasVisibles" class="text-xs bg-white/15 hover:bg-white/25 rounded-lg px-2 py-1">Toda la lista</button>
        <button @click="limpiarEleccion" class="text-xs bg-white/15 hover:bg-white/25 rounded-lg px-2 py-1">Ninguna</button>
      </div>
      <div class="flex gap-2">
        <button @click="salirDeElegir" class="flex-1 text-sm bg-white/15 hover:bg-white/25 rounded-lg py-1.5 font-medium">
          Cancelar
        </button>
        <button
          @click="excelDeLoElegido"
          :disabled="!elegidas.size"
          class="flex-[2] text-sm bg-white text-green-700 rounded-lg py-1.5 font-bold disabled:opacity-50"
        >
          Generar Excel
        </button>
      </div>
      <p class="text-[11px] text-white/70">Toca las piezas de la lista para marcarlas.</p>
    </div>

    <!-- Buscar con filtros puestos: se dice dónde se está buscando. Sin esto,
         "no aparece" se lee como "no está en el taller". -->
    <div
      v-if="busqueda.trim() && filtrosPuestos.length && !loading"
      class="flex items-center gap-3 bg-white rounded-xl shadow-sm px-3 py-2.5"
    >
      <p class="flex-1 min-w-0 text-xs text-gray-600">
        <template v-if="ampliada">
          No está en <b class="text-gray-800">{{ filtrosPuestos.join(' · ') }}</b>. Esto es lo que hay en todo Producción.
        </template>
        <template v-else>
          Buscando solo en <b class="text-gray-800">{{ filtrosPuestos.join(' · ') }}</b>.
        </template>
      </p>
      <button
        type="button" @click="buscarEnTodo"
        class="shrink-0 bg-blue-600 text-white rounded-lg px-3 py-1.5 text-xs font-semibold hover:bg-blue-700"
      >{{ ampliada ? 'Quitar filtros' : 'Buscar en todo' }}</button>
    </div>

    <!-- Loading -->
    <AppSpinner v-if="loading" />

    <!-- Empty -->
    <EmptyState
      v-else-if="producciones.length === 0"
      :message="busqueda ? 'No se encontraron pedidos.' : 'No hay pedidos en producción.'"
    />

    <!-- Lista -->
    <template v-else>
      <ul class="rejilla">
        <li
          v-for="p in producciones"
          :key="p.id"
          :class="['rounded-xl shadow-sm p-4 space-y-2 cursor-pointer active:scale-[0.99] transition-transform',
            modoElegir && elegidas.has(p.id) ? 'bg-green-50 ring-2 ring-green-500'
              : p.fijada ? 'bg-amber-50 border-l-4 border-amber-400' : 'bg-white']"
          @click="clickTarjeta(p)"
        >
          <!-- Producto + badge de estado -->
          <div class="flex justify-between items-start">
            <div class="flex-1 min-w-0">
              <p class="font-medium text-sm text-gray-800 truncate flex items-center gap-1.5">
                <span
                  v-if="modoElegir"
                  :class="['w-5 h-5 rounded-md border-2 flex-shrink-0 flex items-center justify-center',
                    elegidas.has(p.id) ? 'bg-green-600 border-green-600 text-white' : 'border-gray-300']"
                >
                  <CheckCircleIcon v-if="elegidas.has(p.id)" class="w-4 h-4" />
                </span>
                <button
                  v-else
                  type="button"
                  @click.stop="toggleFijada(p)"
                  :class="['flex-shrink-0 transition-colors', p.fijada ? 'text-amber-500' : 'text-gray-300 hover:text-amber-400']"
                  :title="p.fijada ? 'Quitar de arriba' : 'Fijar arriba'"
                >
                  <MapPinSolid v-if="p.fijada" class="w-4 h-4" />
                  <MapPinIcon v-else class="w-4 h-4" />
                </button>
                {{ p.orden_item?.producto?.nombre || p.orden_item?.nombre_custom || p.producto?.nombre }}
              </p>
              <p class="text-xs text-gray-400 flex items-center gap-1.5 flex-wrap">
                {{ p.orden_item?.producto?.categoria || p.orden_item?.categoria_custom || p.producto?.categoria }}
                <!-- Qué clase de pieza es (fabricación, personalizado, diseño
                     especial, restauración): en el taller no se trabaja igual
                     una cosa que otra, y tiene que verse de entrada. -->
                <span :class="['inline-block text-[11px] font-bold px-2 py-0.5 rounded-full', tipoProduccion(p).cls]">
                  {{ tipoProduccion(p).label }}{{ p.destino === 'reserva' && p.cantidad > 1 ? ` · x${p.cantidad}` : '' }}
                </span>
                <span v-if="p.destino === 'reserva'" class="text-[11px] text-purple-600">sin orden</span>
              </p>
              <p v-if="p.destino === 'reserva' && p.variante_detalle" class="text-xs text-purple-700 mt-0.5 truncate">{{ p.variante_detalle }}</p>
              <!-- El sofá no se hace: se recoge en la tienda donde está y se
                   le cambia la tela. Sin esto el taller no sabe ni cuál ir a
                   buscar ni de qué color a qué color. -->
              <p v-if="p.orden_item?.tipo_item === 'retapizar'" class="text-xs text-orange-700 mt-0.5">
                Recoger en <span class="font-semibold">{{ p.orden_item?.tienda_origen?.nombre || p.orden_item?.orden?.tienda?.nombre }}</span>
                <span v-if="p.orden_item?.variante_texto"> · {{ p.orden_item.variante_texto }}</span>
              </p>
              <p v-if="specsResumen(p.orden_item) || specsResumenReserva(p)" class="text-xs text-indigo-600 mt-0.5 truncate">
                {{ specsResumen(p.orden_item) || specsResumenReserva(p) }}
              </p>
              <!-- Lo que el cliente aprobó y firmó (declaración de diseños especiales) -->
              <p v-if="fichaEnUnaLinea(p.orden_item?.ficha_especial)" class="text-xs text-blue-700 mt-0.5 truncate">
                Aprobado por el cliente: {{ fichaEnUnaLinea(p.orden_item.ficha_especial) }}
              </p>
            </div>
            <span
              :class="['inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium flex-shrink-0 ml-2', badgeInfo(p).cls]"
            >
              <component :is="estadoIcon(p)" class="w-3.5 h-3.5" />
              {{ badgeInfo(p).label }}
            </span>
          </div>

          <!-- Paso actual de producción -->
          <div v-if="pasoActualLabel(p)" class="flex items-center gap-1.5">
            <span class="text-xs text-gray-400">Paso:</span>
            <span :class="['text-xs font-medium px-2 py-0.5 rounded-full', pasoActualLabel(p).cls]">
              {{ pasoActualLabel(p).label }}
            </span>
            <!-- Mini progreso de pasos -->
            <div v-if="p.pasos && p.pasos.length > 0" class="flex gap-1 ml-auto">
              <span
                v-for="paso in p.pasos"
                :key="paso.id"
                :class="[
                  'inline-block w-5 h-1.5 rounded-full',
                  paso.estado === 'completado' ? 'bg-blue-800' :
                  paso.estado === 'en_proceso'  ? 'bg-blue-400' :
                  paso.estado === 'cancelado'   ? 'bg-red-200' :
                  'bg-gray-200'
                ]"
                :title="labelProceso(paso.tipo_proceso)
                  + (paso.estado === 'cancelado' ? ' (cancelado)' : '')
                  + (paso.trabajadores?.length ? ': ' + paso.trabajadores.join(', ') : '')"
              />
            </div>
          </div>

          <!-- Programada: arranca sola el día que le toca (2026-12-22) -->
          <button
            v-if="esperaSuDia(p)"
            type="button"
            @click.stop="abrirProgramacion(p.programacion_id)"
            class="w-full flex items-center gap-1.5 text-xs bg-indigo-50 border border-indigo-100 rounded-lg px-2 py-1 text-left"
          >
            <CalendarDaysIcon class="w-3.5 h-3.5 text-indigo-500 shrink-0" />
            <span class="text-indigo-800 font-semibold">Programada: arranca el {{ diaCorto(p.programada_para) }}</span>
            <span class="ml-auto text-indigo-600 shrink-0">Ver programación</span>
          </button>

          <!-- Quién está haciendo el paso ahora mismo -->
          <div
            v-if="pasoEnCurso(p) && nombresDePaso(pasoEnCurso(p)).length"
            class="flex items-center gap-1.5 text-xs bg-blue-50 border border-blue-100 rounded-lg px-2 py-1"
          >
            <UserGroupIcon class="w-3.5 h-3.5 text-blue-500 shrink-0" />
            <span class="text-blue-500">Trabajando ahora:</span>
            <span class="text-blue-800 font-semibold truncate">{{ nombresDePaso(pasoEnCurso(p)).join(', ') }}</span>
          </div>

          <!-- Responsables de pasos completados -->
          <div
            v-if="p.pasos?.some(paso => paso.estado === 'completado' && nombresDePaso(paso).length)"
            class="space-y-0.5"
          >
            <template v-for="paso in p.pasos.filter(x => x.estado === 'completado' && nombresDePaso(x).length)" :key="paso.id">
              <div class="flex items-center gap-1.5 text-xs">
                <span class="text-gray-400">{{ labelProceso(paso.tipo_proceso) }}:</span>
                <span class="text-gray-600 font-medium">{{ nombresDePaso(paso).join(', ') }}</span>
                <span v-if="horasDePaso(paso) != null" class="text-gray-400">· {{ formatoDuracion(horasDePaso(paso)) }}</span>
              </div>
            </template>
          </div>

          <!-- Info: para una venta, quién la pidió; para la Reserva, quién la mandó producir. -->
          <div v-if="p.destino !== 'reserva'" class="grid grid-cols-2 gap-2 text-xs text-gray-500">
            <div>
              <p class="text-gray-400">Cliente</p>
              <p class="font-medium text-gray-700">{{ p.orden_item?.orden?.cliente?.nombre }}</p>
            </div>
            <div>
              <p class="text-gray-400">Teléfono</p>
              <p class="font-medium text-gray-700">{{ p.orden_item?.orden?.cliente?.telefono }}</p>
            </div>
            <div>
              <p class="text-gray-400">Vendedor</p>
              <p class="font-medium text-gray-700">{{ p.orden_item?.orden?.vendedor?.nombre }}</p>
            </div>
            <div>
              <p class="text-gray-400">Tienda</p>
              <p class="font-medium text-gray-700">{{ p.orden_item?.orden?.tienda?.nombre }}</p>
            </div>
          </div>
          <div v-else class="grid grid-cols-2 gap-2 text-xs text-gray-500">
            <div>
              <p class="text-gray-400">Pedido por</p>
              <p class="font-medium text-gray-700">{{ p.creador?.nombre ?? '—' }}</p>
            </div>
            <div>
              <p class="text-gray-400">Destino</p>
              <p class="font-medium text-purple-700">{{ destinoFabricacion(p) }}</p>
            </div>
          </div>

          <!-- Fechas + días restantes -->
          <div class="flex justify-between items-center gap-2 text-xs pt-1 border-t border-gray-100">
            <button v-if="!modoElegir" @click.stop="opAbierta = p.id" title="Orden de producción: receta, pasos y lo que se gastó"
              class="shrink-0 rounded-full bg-gray-100 px-2 py-0.5 font-semibold text-gray-700 hover:bg-gray-200">OP-{{ p.id }}</button>
            <span class="text-gray-400 mr-auto">Compromiso: <span class="font-medium text-gray-600">{{ formatFecha(p.fecha_compromiso) }}</span></span>
            <!-- Separado (2026-12-11): pagó sin fecha; el cliente avisa cuándo empezar. -->
            <span
              v-if="!p.fecha_compromiso && p.orden_item?.orden?.es_separado"
              class="inline-block px-2 py-0.5 rounded-full font-semibold bg-violet-100 text-violet-700"
              title="El cliente pagó y todavía no dice para cuándo: avisa cuándo empezar"
            >Separado: esperar fecha</span>
            <span
              v-if="p.estado !== 'entregado' && diasInfo(p)"
              :class="['inline-block px-2 py-0.5 rounded-full font-semibold', diasInfo(p).cls]"
            >{{ diasInfo(p).texto }}</span>
            <span v-else-if="p.estado === 'entregado'" class="text-gray-400 italic">Entregado</span>
          </div>
          <!-- Pieza cancelada: si salió de la orden se dice, y se puede
               descancelar o, si sigue esperándose, sacarla de la orden. -->
          <template v-if="p.estado === 'cancelado' && (auth.isSupervisor || auth.gestionaProduccion) && !modoElegir">
            <p v-if="p.orden_item?.cantidad_cancelada > 0" class="mt-2 text-xs text-gray-500 bg-gray-50 rounded-lg px-2 py-1">
              Salió de la orden: ya no se cobra.
            </p>
            <div class="flex gap-1.5 mt-2">
              <button
                @click.stop="descancelarPieza(p)"
                :disabled="accionCancelada === p.id"
                class="flex-1 text-blue-600 text-xs font-medium text-center py-1.5 rounded-lg border border-blue-200 hover:bg-blue-50 transition-colors disabled:opacity-50"
              >
                Descancelar
              </button>
              <button
                v-if="productoSigueEnLaOrden(p) && !(p.orden_item?.cantidad_cancelada > 0) && p.orden_item?.orden?.estado !== 'cancelado'"
                @click.stop="quitarPiezaDeLaOrden(p)"
                :disabled="accionCancelada === p.id"
                class="flex-1 text-red-600 text-xs font-medium text-center py-1.5 rounded-lg border border-red-200 hover:bg-red-50 transition-colors disabled:opacity-50"
              >
                Quitar de la orden
              </button>
              <button
                v-if="sePuedeEliminar(p)"
                @click.stop="eliminarPieza(p)"
                :disabled="accionCancelada === p.id"
                class="flex-1 text-red-600 text-xs font-medium text-center py-1.5 rounded-lg border border-red-200 hover:bg-red-50 transition-colors disabled:opacity-50"
              >
                Eliminar
              </button>
            </div>
          </template>
          <button
            v-if="auth.gestionaProduccion && !modoElegir && (!['entregado', 'cancelado', 'en_reserva'].includes(p.estado) || entregadoSinSalir(p))"
            @click.stop="openModal(p)"
            class="w-full mt-2 text-blue-600 text-xs font-medium text-center py-1.5 rounded-lg border border-blue-200 hover:bg-blue-50 transition-colors"
          >
            Cambiar estado
          </button>
          <!--
            La pieza ya salió del taller y todavía no se entrega: si le falta
            algo o llegó mal, vuelve al paso que se elija sin rehacerlo todo.
          -->
          <button
            v-if="auth.gestionaProduccion && !modoElegir && sePuedeDevolver(p)"
            @click.stop="abrirRetorno(p)"
            class="w-full mt-1.5 text-amber-700 text-xs font-medium text-center py-1.5 rounded-lg border border-amber-200 hover:bg-amber-50 transition-colors"
          >
            Devolver al taller
          </button>
        </li>
      </ul>

      <!-- Sentinel para scroll infinito -->
      <div ref="sentinel" class="py-4 text-center">
        <div v-if="loadingMore" class="text-sm text-gray-400">Cargando más...</div>
        <div v-else-if="!hasMore && producciones.length > 0" class="text-xs text-gray-300">No hay más pedidos.</div>
      </div>
    </template>

    <!-- Modal: la hoja que se lleva a la fábrica -->
    <Transition name="fade">
      <div v-if="mostrarExportar" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarExportar = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-lg font-bold text-gray-800">Hoja para la fábrica</h3>
            <button @click="mostrarExportar = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <p class="text-xs text-gray-500">
            Sale un Excel con la orden, el cliente, el producto, la cantidad, en qué paso
            va, la fecha de entrega y el detalle de cada pieza.
          </p>

          <div class="space-y-2">
            <button
              @click="excelDelTaller"
              :disabled="exportando"
              class="w-full text-left rounded-xl border-2 border-green-200 hover:border-green-400 px-3 py-3 transition-colors disabled:opacity-50"
            >
              <p class="text-sm font-bold text-gray-800">Lo que está en el taller ahora</p>
              <p class="text-xs text-gray-500">Todo lo que ya arrancó y sigue adentro, incluido lo retrasado.</p>
            </button>

            <button
              @click="excelConFiltros"
              :disabled="exportando"
              class="w-full text-left rounded-xl border-2 border-gray-200 hover:border-gray-300 px-3 py-3 transition-colors disabled:opacity-50"
            >
              <p class="text-sm font-bold text-gray-800">Lo que se está viendo</p>
              <p class="text-xs text-gray-500">Con los filtros y la búsqueda de la pantalla, todas las páginas.</p>
            </button>

            <button
              @click="empezarAElegir"
              :disabled="exportando"
              class="w-full text-left rounded-xl border-2 border-gray-200 hover:border-gray-300 px-3 py-3 transition-colors disabled:opacity-50"
            >
              <p class="text-sm font-bold text-gray-800">Elegir a mano cuáles</p>
              <p class="text-xs text-gray-500">Se marcan una por una en la lista y sólo esas van a la hoja.</p>
            </button>
          </div>

          <p v-if="exportando" class="text-xs text-gray-500 text-center">Armando la hoja...</p>
        </div>
      </div>
    </Transition>

    <OrdenProduccionHoja v-if="opAbierta" :key="opAbierta" :produccion-id="opAbierta" @cerrar="opAbierta = null" />

    <!-- Devolver al taller una pieza que ya salió de él -->
    <RegresarAlTallerModal
      :abierto="retorno !== null"
      :produccion-id="retorno?.produccionId"
      :producto-nombre="retorno?.nombre"
      @cerrar="retorno = null"
      @devuelto="refrescarEnElSitio"
    />

    <!-- Modal cambiar estado -->
    <Transition name="fade">
      <div v-if="mostrarModal" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarModal = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto pb-8">
          <div class="flex items-center justify-between">
            <h3 class="text-lg font-bold text-gray-800">Cambiar estado</h3>
            <button @click="mostrarModal = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>

          <p class="text-sm text-gray-600">
            {{ produccionSeleccionada?.orden_item?.producto?.nombre || produccionSeleccionada?.orden_item?.nombre_custom || produccionSeleccionada?.producto?.nombre }}
          </p>
          <p class="text-xs text-gray-400">Estado actual: <span class="font-medium text-gray-600">{{ produccionSeleccionada?.estado }}</span></p>

          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Nuevo estado</label>
            <select v-model="nuevoEstado" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
              <option value="pendiente">Pendiente (no iniciado)</option>
              <option value="en_proceso">En proceso</option>
              <option value="listo">Listo para entrega</option>
              <option value="retrasado">Retrasado</option>
              <option value="entregado">Entregado</option>
              <option value="cancelado">Cancelado</option>
            </select>
          </div>

          <!-- Cancelar una pieza de una orden: ¿qué pasa con el producto? -->
          <div v-if="cancelaConOrden" class="space-y-2">
            <p class="text-sm font-medium text-gray-700">¿Qué pasa con el producto en la orden? <span class="text-red-500">*</span></p>
            <button
              type="button"
              @click="quePasaAlCancelar = 'sale_de_la_orden'"
              :class="['w-full text-left px-3 py-2.5 rounded-xl border-2 transition-all',
                quePasaAlCancelar === 'sale_de_la_orden' ? 'border-blue-500 bg-white' : 'border-gray-200 bg-white hover:border-gray-300']"
            >
              <p class="text-sm font-semibold text-gray-800">El cliente ya no lo quiere</p>
              <p class="text-xs text-gray-500">Sale de la orden y deja de cobrarse. Lo pagado de más queda a favor. Lo demás se entrega y la orden se cierra.</p>
            </button>
            <button
              type="button"
              @click="quePasaAlCancelar = 'solo_fabricacion'"
              :class="['w-full text-left px-3 py-2.5 rounded-xl border-2 transition-all',
                quePasaAlCancelar === 'solo_fabricacion' ? 'border-blue-500 bg-white' : 'border-gray-200 bg-white hover:border-gray-300']"
            >
              <p class="text-sm font-semibold text-gray-800">Solo se cancela la fabricación</p>
              <p class="text-xs text-gray-500">El producto sigue en la orden y se sigue cobrando (por ejemplo, estaba en la tienda: cámbialo en Editar orden).</p>
            </button>
          </div>

          <!-- Selector de pasos (solo cuando se elige "en_proceso") -->
          <div v-if="nuevoEstado === 'en_proceso'" ref="pasoSelectorRef" class="space-y-3">
            <UsarPrefabricado
              v-if="prefabProductoId"
              v-model="prefabElegido"
              :producto-id="prefabProductoId"
              :cantidad-max="Number(produccionSeleccionada?.cantidad) || 1"
              @elegido="e => pasosSeleccionados = quitarPasos(pasosSeleccionados, e.sugeridos)"
              @quitado="e => pasosSeleccionados = devolverPasos(pasosSeleccionados, e.sugeridos)"
            />
            <div>
              <p class="text-sm font-semibold text-gray-800 mb-1">
                Selecciona los pasos de producción
                <span class="text-red-500">*</span>
              </p>
              <p v-if="pasosDePlantillaDe" class="text-xs text-blue-700 bg-blue-50 rounded-lg px-3 py-2 mb-2">
                Vienen marcados los pasos de {{ pasosDePlantillaDe }} (Gestión → Ajustes → Taller). Cámbialos si esta pieza lleva otros.
              </p>
              <p class="text-xs text-gray-400 mb-3">
                Toca los procesos en el orden en que se deben realizar. El número indica la secuencia.
                <template v-if="produccionSeleccionada?.destino === 'reserva'">
                  Al cerrar el último paso se elige si la pieza va a la Reserva o a despacho.
                </template>
              </p>
              <div class="rejilla">
                <button
                  v-for="proc in PROCESOS_DISPONIBLES.filter(x => produccionSeleccionada?.destino !== 'reserva' || x.tipo !== 'despacho')"
                  :key="proc.tipo"
                  type="button"
                  @click="togglePaso(proc.tipo)"
                  :class="[
                    'w-full flex items-center gap-3 px-3 py-3 rounded-xl border-2 transition-all text-left',
                    ordenDePaso(proc.tipo)
                      ? 'border-blue-500 bg-blue-50'
                      : 'border-gray-200 bg-white hover:border-gray-300'
                  ]"
                >
                  <span
                    :class="[
                      'w-7 h-7 rounded-full flex items-center justify-center text-sm font-bold flex-shrink-0',
                      ordenDePaso(proc.tipo) ? 'bg-blue-500 text-white' : 'bg-gray-100 text-gray-400'
                    ]"
                  >
                    {{ ordenDePaso(proc.tipo) ?? '+' }}
                  </span>
                  <div>
                    <p class="text-sm font-semibold text-gray-800">{{ proc.label }}</p>
                    <p class="text-xs text-gray-500">{{ proc.desc }}</p>
                  </div>
                </button>
              </div>
              <p v-if="pasosSeleccionados.length > 0" class="text-xs text-blue-600 mt-2">
                Orden seleccionado: {{ pasosSeleccionados.map(p => labelProceso(p.tipo_proceso)).join(' → ') }}
              </p>
            </div>
          </div>

          <div v-if="nuevoEstado === 'retrasado'">
            <label class="block text-sm font-medium text-gray-700 mb-1">Motivo del retraso *</label>
            <textarea
              v-model="motivoRetraso"
              rows="3"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
              placeholder="Explica por qué se retrasó este pedido..."
            />
          </div>

          <div class="flex gap-3">
            <button @click="mostrarModal = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button
              @click="guardarEstado"
              :disabled="modalLoading"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
            >
              {{ modalLoading ? 'Guardando...' : 'Guardar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </div>

  <ProcesosModal
    :show="showProcesos"
    @close="showProcesos = false"
    @cambiado="cargarTipos(true)"
  />

  <SugeridoFabricar v-if="showSugerido" @cerrar="showSugerido = false" @producir="producirSugerido" />

  <!-- Programación del taller (2026-12-22). Antes que Producir: "Agregar producto" lo abre encima. -->
  <ProgramacionTaller
    :abierta="showProgramacion"
    :enfocar="enfocarProgramacion"
    :puede-cambiar="!!auth.gestionaProduccion"
    :recargar="recargarProgramacion"
    @cerrar="showProgramacion = false"
    @agregar="programarDesde"
    @cambio="refrescarEnElSitio"
  />

  <ProducirModal
    :show="showProducir"
    :inicial="producirInicial"
    :programar="producirProgramar"
    @close="showProducir = false"
    @creada="alCrearFabricacion"
  />
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
