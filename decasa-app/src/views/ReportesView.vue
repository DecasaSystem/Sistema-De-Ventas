<script setup>
import Buscador from '@/components/common/Buscador.vue'
// Las cifras de comisión de los textos salen de las reglas (Comisiones → Reglas).
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useReglasComision } from '@/composables/useReglasComision'
import { fechaBogota } from '@/utils/fechas'
import { partePagada, laParte } from '@/utils/reglasComision'
const reglasCom = useReglasComision()
import IconoS from '@/components/common/IconoS.vue'
import { ref, onMounted, onBeforeUnmount, nextTick, computed, watch } from 'vue'
import { useRouter } from 'vue-router'
import { Chart } from 'chart.js/auto'

import {
  getPanel, getTendencia, getStatsVendedores,
  getStatsTiendas, getProductos, getProductosTipos, getCartera, getStatsCategorias, getInteresados,
  getStatsConductores,
} from '@/api/stats'
import api from '@/api'
import { ChevronRightIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import DesglosePorTipo from '@/components/reportes/DesglosePorTipo.vue'
import CarteraLista from '@/components/reportes/CarteraLista.vue'
import ProduccionAtrasos from '@/components/reportes/ProduccionAtrasos.vue'
import SaldosAFavorLista from '@/components/reportes/SaldosAFavorLista.vue'
import TableroReportes from '@/components/reportes/TableroReportes.vue'
import EntradasDePlata from '@/components/common/EntradasDePlata.vue'
import { formatPct } from '@/utils/descuentos'
import { tono } from '@/utils/tonoGrafica'
import { useAuthStore } from '@/stores/auth'
import { StarIcon } from '@heroicons/vue/24/solid'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const router = useRouter()
const auth = useAuthStore()

const esPrimeroDelMes = new Date().getDate() === 1

// ── Filtros globales ──────────────────────────────────────────────────────────
const presets = [
  { label: 'Hoy',      value: 'hoy' },
  { label: 'Semana',   value: 'semana' },
  { label: 'Mes',      value: 'mes' },
  { label: 'Mes ant.', value: 'mes_anterior' },
  { label: 'Año',      value: 'anio' },
]
const periodoActivo = ref('mes')
const modoCustom    = ref(false)
const desdeCustom   = ref('')
const hastaCustom   = ref('')
const tiendaFiltro  = ref('')
const tiendas       = ref([])

function paramsFiltro() {
  const p = modoCustom.value && desdeCustom.value && hastaCustom.value
    ? { desde: desdeCustom.value, hasta: hastaCustom.value }
    : { periodo: periodoActivo.value }
  if (tiendaFiltro.value) p.tienda_id = tiendaFiltro.value
  return p
}
// Lo que está aplicado de verdad: Entradas se pide sola cuando esto cambia, y
// con paramsFiltro() se pediría mientras se escriben las fechas a mano.
const filtroAplicado = ref(paramsFiltro())
function selPreset(v) { periodoActivo.value = v; modoCustom.value = false; cargarTodo() }
function aplicarCustom() { if (desdeCustom.value && hastaCustom.value) { modoCustom.value = true; cargarTodo() } }

// ── Tabs ──────────────────────────────────────────────────────────────────────
const todosTabs = [
  // Los números del negocio (antes en el Inicio, usuario 2026-12-23).
  { id: 'tablero',          label: 'Tablero' },
  { id: 'resumen',          label: 'Resumen' },
  // Lo que entra por cada medio, no solo el efectivo de Caja (usuario 2027-01-02).
  { id: 'entradas',         label: 'Entradas' },
  { id: 'vendedores',       label: 'Vendedores' },
  { id: 'tiendas',          label: 'Tiendas' },
  { id: 'productos',        label: 'Productos' },
  { id: 'cartera',          label: 'Cartera' },
  { id: 'produccion',       label: 'Producción' },
  { id: 'canales',           label: 'Canales' },
  { id: 'conductores',      label: 'Conductores' },
  { id: 'interesados',      label: 'Interesados' },
  ...(esPrimeroDelMes ? [{ id: 'resumen-mensual', label: 'Resumen mensual' }] : []),
]

const tabsVisibles = computed(() => {
  if (auth.puedeReportes) return todosTabs
  return todosTabs.filter(t => ['resumen', 'productos', 'cartera', 'produccion'].includes(t.id))
})
const tabActivo = ref(auth.puedeReportes ? 'tablero' : 'resumen')

async function switchTab(id) {
  tabActivo.value = id
  if (id === 'resumen-mensual') cargarResumenMensual()
  if (id === 'interesados' && !interesados.value) cargarInteresados()
  if (id === 'conductores') cargarConductores()
  if (id === 'canales') cargarCanales()
  await nextTick()
  rebuildCharts(id)
}

// ── Datos ─────────────────────────────────────────────────────────────────────
const loading    = ref(true)
const panel      = ref(null)
const tendencia  = ref(null)
const vendedores = ref([])
const tiendasData = ref([])
const productos  = ref([])
// Cómo se ordena el top: por la plata que dejó ('valor') o por cuántas
// unidades salieron ('cantidad'). Lo ordena el servidor: el top trae solo
// los primeros, y el más vendido en unidades puede no estar entre los
// primeros en plata.
const ordenProductos = ref('valor')
const categorias  = ref([])
const categoriaFiltro = ref('')
const busquedaProducto = ref('')
// Qué clase de producto: '' (todo), 'especiales' (todo lo que no es de
// catálogo) o una de CLASES_PRODUCTO. Lo personalizado y lo que no existe en
// el catálogo también se vende, y antes ni salía en esta pestaña.
const claseFiltro = ref('')
const tiposProductos = ref([])
const CLASES_PRODUCTO = {
  catalogo:        { label: 'Catálogo',      cls: 'bg-gray-100 text-gray-600' },
  personalizado:   { label: 'Personalizado', cls: 'bg-purple-100 text-purple-700' },
  diseno_especial: { label: 'Diseño nuevo',  cls: 'bg-amber-100 text-amber-700' },
  producto_unico:  { label: 'Mueble único',  cls: 'bg-emerald-100 text-emerald-700' },
  restauracion:    { label: 'Restauración',  cls: 'bg-indigo-100 text-indigo-700' },
}
const chipsClase = computed(() => {
  const por = Object.fromEntries(tiposProductos.value.map(t => [t.clase, t]))
  const total = tiposProductos.value.reduce((s, t) => s + Number(t.valor_total), 0)
  const especiales = tiposProductos.value
    .filter(t => t.clase !== 'catalogo')
    .reduce((s, t) => s + Number(t.valor_total), 0)
  return [
    { v: '', label: 'Todos', valor: total },
    { v: 'especiales', label: 'Todo lo especial', valor: especiales },
    ...Object.entries(CLASES_PRODUCTO)
      .filter(([k]) => por[k])
      .map(([k, c]) => ({ v: k, label: c.label, valor: Number(por[k].valor_total) })),
  ]
})
function paramsClase() {
  return claseFiltro.value ? { clase: claseFiltro.value } : {}
}
async function filtrarPorClase(c) {
  claseFiltro.value = c
  const p = { ...paramsFiltro(), ...paramsClase() }
  const [, catRes] = await Promise.all([buscarProducto(), getStatsCategorias(p)])
  categorias.value = catRes.data
  // La categoría elegida puede no existir en esta clase.
  if (categoriaFiltro.value && !categorias.value.some(c => c.categoria === categoriaFiltro.value)) {
    categoriaFiltro.value = ''
    await buscarProducto()
  }
  await nextTick()
  buildDona()
}
const cartera    = ref([])
const retrasos   = ref([])
const interesados = ref(null)

const tiendaFiltroNombre = computed(() => {
  if (!tiendaFiltro.value) return null
  return tiendas.value.find(t => String(t.id) === String(tiendaFiltro.value))?.nombre ?? null
})

// Cambiar entre "más plata" y "más unidades" vuelve a pedir la lista con lo
// que esté puesto: la búsqueda, la categoría o el top general.
async function cambiarOrdenProductos(tipo) {
  if (ordenProductos.value === tipo) return
  ordenProductos.value = tipo
  if (busquedaProducto.value.trim() || categoriaFiltro.value || claseFiltro.value) {
    await buscarProducto()
  } else {
    const { data } = await getProductos({ ...paramsFiltro(), limit: 10, tipo })
    productos.value = data
  }
}

let pedidoProductos = 0   // al escribir rápido, la respuesta vieja se bota
async function buscarProducto() {
  const mio = ++pedidoProductos
  const p = { ...paramsFiltro(), ...paramsClase() }
  if (categoriaFiltro.value) p.categoria = categoriaFiltro.value
  if (busquedaProducto.value.trim()) p.q = busquedaProducto.value.trim()
  const { data } = await getProductos({ ...p, limit: busquedaProducto.value.trim() ? 50 : 20, tipo: ordenProductos.value })
  if (mio === pedidoProductos) productos.value = data
}

// ── Resumen mensual (solo 1° de mes, supervisor) ──────────────────────────────
const resumenMensual    = ref(null)
const cargandoResumen   = ref(false)

async function cargarResumenMensual() {
  if (resumenMensual.value) return
  cargandoResumen.value = true
  try {
    const { data } = await api.get('/reportes/resumen-mensual')
    resumenMensual.value = data
  } catch {} finally {
    cargandoResumen.value = false
  }
}

const canalesData         = ref(null)
const cargandoCanales     = ref(false)

const CANAL_LABELS = {
  fisica:     'Física',
  whatsapp:   'WhatsApp',
  instagram:  'Instagram',
  facebook:   'Facebook',
  pagina:     'Página web',
  red_social: 'Red social',
  otro:       'Otro',
}
const CANAL_COLORS = {
  fisica:     '#2563eb',
  whatsapp:   tono('#114f83'),
  instagram:  tono('#1f3153'),
  facebook:   '#479bdc',
  pagina:     '#93c5fd',
  red_social: '#7890b6',
  otro:       '#94a1b3',
}

const conductores         = ref(null)
const cargandoConductores = ref(false)

async function cargarCanales() {
  cargandoCanales.value = true
  try {
    const p = paramsFiltro()
    const { data } = await api.get('/reportes/canales', { params: p })
    canalesData.value = data
  } catch {} finally {
    cargandoCanales.value = false
  }
}

async function cargarConductores() {
  cargandoConductores.value = true
  try {
    const p = paramsFiltro()
    const { data } = await getStatsConductores(p)
    conductores.value = data
  } catch {} finally {
    cargandoConductores.value = false
  }
}

const cargandoInteresados = ref(false)
async function cargarInteresados() {
  cargandoInteresados.value = true
  try {
    const f = resuelveFechas()
    const { data } = await getInteresados({
      tienda_id: tiendaFiltro.value || undefined,
      desde: f.desde,
      hasta: f.hasta,
    })
    interesados.value = data
  } catch {} finally {
    cargandoInteresados.value = false
  }
}

const exportandoResumen = ref(false)

async function exportarResumenMensual() {
  if (exportandoResumen.value) return
  exportandoResumen.value = true
  try {
    const res = await api.get('/reportes/resumen-mensual/exportar', { responseType: 'blob' })
    const url = window.URL.createObjectURL(new Blob([res.data]))
    const a   = document.createElement('a')
    a.href    = url
    a.download = `decasa_resumen_mensual_${resumenMensual.value?.desde ?? 'mes_anterior'}.xlsx`
    document.body.appendChild(a)
    a.click()
    a.remove()
    window.URL.revokeObjectURL(url)
  } catch (e) {
    console.error('Error al exportar resumen mensual:', e)
  } finally {
    exportandoResumen.value = false
  }
}

// ── Canvas refs + instancias ──────────────────────────────────────────────────
const lineCanvas  = ref(null)
const vendCanvas  = ref(null)
const tiendCanvas = ref(null)
const donaCanvas  = ref(null)
let lineChart = null
let vendChart = null
let tiendChart = null
let donaChart  = null

// ── Formateo ──────────────────────────────────────────────────────────────────
function cop(n) {
  return new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(n ?? 0)
}
function copCompact(v) {
  // Se trabaja sobre el valor absoluto y el signo se pone al final: con un
  // negativo ningún `>=` se cumplía y se devolvía el número crudo, así que
  // una cifra en rojo salía como "$-1500000", sin puntos ni abreviar.
  const n = Math.abs(Number(v) || 0)
  const signo = (Number(v) || 0) < 0 ? '-' : ''
  if (n >= 1_000_000) return `${signo}$${(n / 1_000_000).toFixed(1)}M`
  if (n >= 1_000)     return `${signo}$${(n / 1_000).toFixed(0)}K`
  // Por debajo de mil no hay nada que abreviar, pero sí que puntuar y
  // redondear: es lo que se ve en los ejes y en algún indicador.
  return `${signo}$${Math.round(n).toLocaleString('es-CO')}`
}
function varColor(pct) {
  if (pct === null || pct === undefined) return 'text-gray-400'
  return pct >= 0 ? 'text-green-600' : 'text-red-500'
}
function varLabel(pct) {
  if (pct === null || pct === undefined) return 'Sin datos anteriores'
  return (pct >= 0 ? '↑ ' : '↓ ') + formatPct(Math.abs(pct)) + '% vs período anterior'
}

// ── Carga de datos ────────────────────────────────────────────────────────────
async function cargarTodo() {
  loading.value = true
  filtroAplicado.value = paramsFiltro()
  categoriaFiltro.value = ''
  busquedaProducto.value = ''
  claseFiltro.value = ''
  interesados.value = null
  conductores.value = null
  canalesData.value = null
  if (tabActivo.value === 'interesados') cargandoInteresados.value = true
  if (tabActivo.value === 'conductores') cargarConductores()
  if (tabActivo.value === 'canales')    cargarCanales()
  try {
    const p = paramsFiltro()
    const promises = [
      getPanel(p),
      getTendencia(p),
      auth.puedeReportes ? getStatsVendedores(p) : Promise.resolve({ data: [] }),
      auth.puedeReportes ? getStatsTiendas(p) : Promise.resolve({ data: [] }),
      getProductos({ ...p, limit: 10, tipo: ordenProductos.value }),
      getCartera(p),
      api.get('/reportes/retrasos', { params: tiendaFiltro.value ? { tienda_id: tiendaFiltro.value } : {} }),
      getStatsCategorias(p),
      getProductosTipos(p),
    ]
    const [panelRes, tendRes, vendRes, tiendRes, prodRes, cartRes, retRes, catRes, tiposRes] = await Promise.all(promises)
    tiposProductos.value = tiposRes.data
    panel.value       = panelRes.data
    tendencia.value   = tendRes.data
    vendedores.value  = vendRes.data
    tiendasData.value = tiendRes.data
    productos.value   = prodRes.data
    cartera.value     = cartRes.data
    retrasos.value    = retRes.data
    categorias.value  = catRes.data
  } finally {
    loading.value = false
  }
  await nextTick()
  rebuildCharts(tabActivo.value)
  if (tabActivo.value === 'interesados') cargarInteresados()
}

// ── Hoja de una categoría ───────────────────────────────────────────────────
// Tocar una categoría abre sus productos en una hoja (usuario, 2026-12-01).
// Antes filtraba el "Top productos", que queda debajo de la gráfica, de todas
// las categorías y del buscador: no se veía que algo hubiera cambiado.
// Mientras está abierta, `productos` es el de la categoría; al cerrarla vuelve
// el top general.
const hojaCategoria      = ref(null)   // la categoría (fila de `categorias`)
const topProductosEl     = ref(null)
function verTopProductos() {
  topProductosEl.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
const cargandoCategoria  = ref(false)

async function abrirCategoria(cat) {
  hojaCategoria.value = cat
  cargandoCategoria.value = true
  try { await filtrarPorCategoria(cat.categoria) } finally { cargandoCategoria.value = false }
}
async function cerrarCategoria() {
  if (!hojaCategoria.value) return
  hojaCategoria.value = null
  await filtrarPorCategoria('')
}
async function ordenEnCategoria(tipo) {
  cargandoCategoria.value = true
  try { await cambiarOrdenProductos(tipo) } finally { cargandoCategoria.value = false }
}
function escHojaCategoria(e) { if (e.key === 'Escape') cerrarCategoria() }
watch(hojaCategoria, v => {
  document.body.style.overflow = v ? 'hidden' : ''
  if (v) window.addEventListener('keydown', escHojaCategoria)
  else window.removeEventListener('keydown', escHojaCategoria)
})
onBeforeUnmount(() => {
  document.body.style.overflow = ''
  window.removeEventListener('keydown', escHojaCategoria)
})

async function filtrarPorCategoria(cat) {
  categoriaFiltro.value = cat
  busquedaProducto.value = ''
  const p = { ...paramsFiltro(), ...paramsClase(), ...(cat ? { categoria: cat } : {}) }
  const { data } = await getProductos({ ...p, limit: 20, tipo: ordenProductos.value })
  productos.value = data
  await nextTick()
  buildDona()
}

function rebuildCharts(tab) {
  if (tab === 'resumen')    buildLine()
  if (tab === 'vendedores') buildVend()
  if (tab === 'tiendas')    buildTiend()
  if (tab === 'productos')  buildDona()
}

// ── Chart: línea tendencia (Resumen) ─────────────────────────────────────────
function buildLine() {
  if (lineChart) { lineChart.destroy(); lineChart = null }
  if (!lineCanvas.value || !tendencia.value) return
  const { labels, cobrado, ordenes_valor } = tendencia.value
  lineChart = new Chart(lineCanvas.value, {
    type: 'line',
    data: {
      labels,
      datasets: [
        { label: 'Cobrado', data: cobrado, borderColor: '#2563eb', backgroundColor: 'rgba(37,99,235,0.08)', fill: true, tension: 0.4, pointRadius: labels.length > 20 ? 0 : 3 },
        { label: 'Valor órdenes', data: ordenes_valor, borderColor: '#94a1b3', backgroundColor: 'rgba(148,161,179,0.10)', fill: true, tension: 0.4, pointRadius: labels.length > 20 ? 0 : 3 },
      ],
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } }, tooltip: { callbacks: { label: (c) => ` ${cop(c.raw)}` } } },
      scales: {
        x: { ticks: { font: { size: 10 }, maxTicksLimit: 8 }, grid: { display: false } },
        y: { ticks: { callback: copCompact, font: { size: 10 } }, grid: { color: '#f3f4f6' } },
      },
    },
  })
}

// ── Chart: barras horizontales vendedores ─────────────────────────────────────
// ── Orden y filtros de Vendedores y Tiendas ───────────────────────────────────
// Una sola barra manda en la gráfica y en el ranking (usuario, 2026-12-01).
// Antes el botón "Total vendido / Cobrado" estaba en la gráfica y también
// reordenaba la tabla sin avisar: con "Cobrado", la columna grande (vendido)
// quedaba desordenada y salían en medio vendedores con $0 vendido que solo
// cobraron abonos de órdenes viejas. Ahora se escoge por qué cifra, en qué
// sentido, y se pueden esconder los que no tienen nada en el período.
const CRITERIOS_VEND = [
  { v: 'total_vendido',     l: 'Vendido',  plata: true },
  { v: 'ingresos',          l: 'Cobrado',  plata: true },
  { v: 'ordenes_totales',   l: 'Órdenes',  plata: false },
  { v: 'ticket_promedio',   l: 'Ticket promedio', plata: true },
  { v: 'cartera_pendiente', l: 'Por cobrar', plata: true },
]
const CRITERIOS_TIEND = [
  { v: 'total_vendido',   l: 'Vendido',  plata: true },
  { v: 'ingresos',        l: 'Cobrado',  plata: true },
  { v: 'ordenes_totales', l: 'Órdenes',  plata: false },
  { v: 'ticket_promedio', l: 'Ticket promedio', plata: true },
  { v: 'meta',            l: '% de la meta', plata: false, pct: true },
]
const vendOrden     = ref('total_vendido')
const vendDesc      = ref(true)           // true = de mayor a menor
const vendSoloConMovimiento = ref(true)   // esconder a quien no tiene nada
const vendCuantos   = ref(8)              // cuántos en la gráfica (0 = todos)
const tiendOrden    = ref('total_vendido')
const tiendDesc     = ref(true)
const tiendSoloConVentas = ref(false)

/** La cifra por la que se ordena (en tiendas, "meta" es el % de la meta del mes). */
function cifra(fila, criterio) {
  if (criterio === 'meta') return Number(fila.meta_mes?.pct ?? -1)
  return Number(fila[criterio] ?? 0)
}
/** Ordena con desempate por lo vendido y el nombre, para que el orden no salte. */
function ordenar(lista, criterio, desc) {
  const s = desc ? -1 : 1
  return [...lista].sort((a, b) =>
    (cifra(a, criterio) - cifra(b, criterio)) * s
    || (Number(b.total_vendido ?? 0) - Number(a.total_vendido ?? 0))
    || String(a.nombre).localeCompare(String(b.nombre), 'es'))
}
const sinMovimiento = v => !Number(v.total_vendido) && !Number(v.ingresos) && !Number(v.ordenes_totales)

const vendedoresOrdenados = computed(() => ordenar(
  vendSoloConMovimiento.value ? vendedores.value.filter(v => !sinMovimiento(v)) : vendedores.value,
  vendOrden.value, vendDesc.value))
const vendOcultos = computed(() => vendSoloConMovimiento.value ? vendedores.value.filter(sinMovimiento).length : 0)
const vendedoresGrafica = computed(() => vendCuantos.value ? vendedoresOrdenados.value.slice(0, vendCuantos.value) : vendedoresOrdenados.value)
const criterioVend = computed(() => CRITERIOS_VEND.find(c => c.v === vendOrden.value))

/** Las columnas de cifras del ranking: la que manda primero. El ticket solo sale si se ordena por él. */
const COLUMNAS_VEND = [
  { v: 'total_vendido',     l: 'Vendido',  color: 'text-green-700' },
  { v: 'ingresos',          l: 'Cobrado',  color: 'text-blue-600' },
  { v: 'ordenes_totales',   l: 'Órdenes',  color: 'text-gray-700' },
  { v: 'ticket_promedio',   l: 'Ticket',   color: 'text-gray-700' },
  { v: 'cartera_pendiente', l: 'Por cobrar', color: 'text-red-500' },
]
const columnasVend = computed(() => {
  const cols = COLUMNAS_VEND.filter(c => c.v !== 'ticket_promedio' || vendOrden.value === 'ticket_promedio')
  const i = cols.findIndex(c => c.v === vendOrden.value)
  return i > 0 ? [cols[i], ...cols.slice(0, i), ...cols.slice(i + 1)] : cols
})

const tiendasOrdenadas = computed(() => ordenar(
  tiendSoloConVentas.value ? tiendasData.value.filter(t => Number(t.total_vendido) > 0) : tiendasData.value,
  tiendOrden.value, tiendDesc.value))
const criterioTiend = computed(() => CRITERIOS_TIEND.find(c => c.v === tiendOrden.value))

/** Cómo se escribe la cifra en la gráfica según el criterio. */
function formatoCifra(criterio, n) {
  if (criterio.pct) return `${formatPct(n)}%`
  return criterio.plata ? cop(n) : String(n)
}
function formatoEje(criterio) {
  return v => criterio.pct ? `${v}%` : criterio.plata ? copCompact(v) : v
}

function buildVend() {
  if (vendChart) { vendChart.destroy(); vendChart = null }
  if (!vendCanvas.value || !vendedoresGrafica.value.length) return
  const top = vendedoresGrafica.value
  const c = criterioVend.value
  vendChart = new Chart(vendCanvas.value, {
    type: 'bar',
    data: {
      labels: top.map(v => v.nombre.length > 18 ? v.nombre.slice(0, 16) + '…' : v.nombre),
      datasets: [{ label: c.l, data: top.map(v => cifra(v, c.v)), backgroundColor: c.v === 'ingresos' ? '#2563eb' : c.v === 'cartera_pendiente' ? '#d42c20' : tono('#1f3153'), borderRadius: 4 }],
    },
    options: {
      indexAxis: 'y', responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: (x) => ` ${formatoCifra(c, x.raw)}` } } },
      scales: { x: { ticks: { callback: formatoEje(c), font: { size: 10 } }, grid: { color: '#f3f4f6' } }, y: { ticks: { font: { size: 11 } }, grid: { display: false } } },
    },
  })
}

watch([vendOrden, vendDesc, vendSoloConMovimiento, vendCuantos], () => nextTick(buildVend))

// ── Chart: barras por tienda ──────────────────────────────────────────────────
const TIENDA_COLORS = ['#2563eb', tono('#1f3153'), '#479bdc', '#94a1b3', '#93c5fd', tono('#114f83')]

function buildTiend() {
  if (tiendChart) { tiendChart.destroy(); tiendChart = null }
  if (!tiendasOrdenadas.value.length) return
  if (!tiendCanvas.value) return
  const c = criterioTiend.value
  tiendChart = new Chart(tiendCanvas.value, {
    type: 'bar',
    data: {
      labels: tiendasOrdenadas.value.map(t => t.nombre),
      datasets: [{ label: c.l, data: tiendasOrdenadas.value.map(t => Math.max(0, cifra(t, c.v))), backgroundColor: tiendasOrdenadas.value.map((_, i) => TIENDA_COLORS[i % TIENDA_COLORS.length]), borderRadius: 6 }],
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: (x) => ` ${formatoCifra(c, x.raw)}` } } },
      scales: { x: { ticks: { font: { size: 11 } }, grid: { display: false } }, y: { ticks: { callback: formatoEje(c), font: { size: 10 } }, grid: { color: '#f3f4f6' } } },
    },
  })
}

watch([tiendOrden, tiendDesc, tiendSoloConVentas], () => nextTick(buildTiend))

// ── Chart: dona por categoría (Productos) ─────────────────────────────────────
function buildDona() {
  if (donaChart) { donaChart.destroy(); donaChart = null }
  const src = categorias.value.length ? categorias.value : productos.value
  if (!donaCanvas.value || !src.length) return
  const labels = src.map(c => c.categoria || 'Sin categoría')
  const data   = src.map(c => Number(c.valor_total))
  donaChart = new Chart(donaCanvas.value, {
    type: 'doughnut',
    data: {
      labels,
      datasets: [{ data, backgroundColor: TIENDA_COLORS.slice(0, labels.length), borderWidth: 2 }],
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } }, tooltip: { callbacks: { label: (c) => ` ${cop(c.raw)}` } } },
    },
  })
}

// ── Exportar ──────────────────────────────────────────────────────────────────
function resuelveFechas() {
  if (modoCustom.value && desdeCustom.value && hastaCustom.value) {
    return { desde: desdeCustom.value, hasta: hastaCustom.value }
  }
  const hoy = new Date()
  let desde
  switch (periodoActivo.value) {
    case 'hoy':
      desde = new Date(hoy)
      break
    case 'semana': {
      // Lunes como inicio de semana (igual que Carbon::startOfWeek en el backend)
      const diaSemana = hoy.getDay() === 0 ? 7 : hoy.getDay() // 1=Lun ... 7=Dom
      desde = new Date(hoy)
      desde.setDate(hoy.getDate() - (diaSemana - 1))
      break
    }
    case 'mes':
      desde = new Date(hoy.getFullYear(), hoy.getMonth(), 1)
      break
    case 'mes_anterior': {
      const primerDiaMesAnt = new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1)
      const ultimoDiaMesAnt = new Date(hoy.getFullYear(), hoy.getMonth(), 0)
      return {
        desde: fechaBogota(primerDiaMesAnt),
        hasta: fechaBogota(ultimoDiaMesAnt),
      }
    }
    case 'anio':
      desde = new Date(hoy.getFullYear(), 0, 1)
      break
    default:
      desde = new Date(hoy)
      desde.setDate(hoy.getDate() - 30)
  }
  return { desde: fechaBogota(desde), hasta: fechaBogota(hoy) }
}

// Guarda qué reporte se está exportando: hay cinco botones "Exportar" en la
// pantalla y el aviso tiene que salir solo en el que se tocó. Armar el Excel
// tarda, y sin señal la gente lo toca tres veces.
const exportandoTipo = ref(null)

async function exportar(tipo) {
  if (exportandoTipo.value) return
  exportandoTipo.value = tipo
  const f = resuelveFechas()
  const params = new URLSearchParams({
    tipo,
    desde: f.desde,
    hasta: f.hasta,
    ...(tiendaFiltro.value ? { tienda_id: tiendaFiltro.value } : {}),
    ...(tipo === 'productos-top' ? paramsClase() : {}),
  })
  try {
    const res = await api.get(`/reportes/exportar?${params}`, {
      responseType: 'blob',
    })
    const url = window.URL.createObjectURL(new Blob([res.data]))
    const a = document.createElement('a')
    a.href = url
    a.download = `decasa_reporte_${tipo}_${f.desde}_${f.hasta}.xlsx`
    document.body.appendChild(a)
    a.click()
    a.remove()
    window.URL.revokeObjectURL(url)
  } catch (e) {
    console.error('Error al exportar:', e)
  } finally {
    exportandoTipo.value = null
  }
}

onMounted(() => {
  // Las tiendas son para el filtro: los reportes no las esperan.
  api.get('/tiendas').then(({ data }) => { tiendas.value = data }).catch(() => {})
  cargarTodo()
})
onBeforeUnmount(() => {
  lineChart?.destroy(); vendChart?.destroy(); tiendChart?.destroy(); donaChart?.destroy()
})
</script>

<template>
  <div class="p-4 pantalla space-y-4 pb-8">

    <!-- Header -->
    <div class="flex items-center gap-2">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800">Reportes</h2>
    </div>

    <!-- Filtros globales (el Tablero no los usa: es "cómo va hoy") -->
    <div v-show="tabActivo !== 'tablero'" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <!-- Período -->
      <div class="flex gap-1.5 flex-wrap">
        <button v-for="p in presets" :key="p.value"
          @click="selPreset(p.value)"
          :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
            !modoCustom && periodoActivo === p.value
              ? 'bg-blue-600 text-white border-blue-600'
              : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400']"
        >{{ p.label }}</button>
        <button @click="modoCustom = !modoCustom"
          :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
            modoCustom ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300']"
        >Personalizado</button>
      </div>
      <!-- Fechas a mano: Desde y Hasta en dos columnas y Aplicar debajo. En una
           sola fila, a 390 px, "Aplicar" se salía de la tarjeta (los campos de
           fecha del celular no se encogen). -->
      <div v-if="modoCustom" class="space-y-2">
        <div class="grid grid-cols-2 gap-2">
          <label class="min-w-0">
            <span class="block text-[11px] text-gray-500 mb-0.5">Desde</span>
            <input v-model="desdeCustom" type="date" class="w-full min-w-0 rounded-lg border border-gray-300 px-2 py-1.5 text-xs bg-white focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </label>
          <label class="min-w-0">
            <span class="block text-[11px] text-gray-500 mb-0.5">Hasta</span>
            <input v-model="hastaCustom" type="date" class="w-full min-w-0 rounded-lg border border-gray-300 px-2 py-1.5 text-xs bg-white focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </label>
        </div>
        <button
          @click="aplicarCustom"
          :disabled="!desdeCustom || !hastaCustom"
          class="w-full bg-blue-600 text-white text-xs py-2 rounded-lg font-semibold disabled:opacity-40"
        >Aplicar</button>
      </div>
      <!-- Tienda (solo supervisor) -->
      <select v-if="auth.puedeReportes" v-model="tiendaFiltro" @change="cargarTodo"
        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
        <option value="">Todas las tiendas</option>
        <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
      </select>
    </div>

    <!-- Tabs -->
    <FilaDesliza class="flex gap-1 overflow-x-auto pb-1">
      <button v-for="tab in tabsVisibles" :key="tab.id"
        @click="switchTab(tab.id)"
        :class="['px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-colors flex-shrink-0',
          tabActivo === tab.id ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 shadow-sm hover:bg-gray-50']"
      >{{ tab.label }}</button>
    </FilaDesliza>

    <TableroReportes v-if="tabActivo === 'tablero'" />
    <EntradasDePlata v-if="tabActivo === 'entradas' && auth.puedeReportes" ruta="/reportes/entradas" :params="filtroAplicado" />

    <!-- Loading (con el Tablero o Entradas a la vista, lo demás carga por detrás) -->
    <div v-if="loading" v-show="!['tablero', 'entradas'].includes(tabActivo)"><AppSpinner /></div>

    <template v-else>

      <!-- ══════ TAB: RESUMEN ══════ -->
      <div v-show="tabActivo === 'resumen'" class="space-y-4">

        <!-- KPI cards -->
        <div v-if="panel" class="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <div class="bg-white rounded-xl shadow-sm p-4 col-span-2">
            <p class="text-xs text-gray-400 mb-1">Total vendido</p>
            <p class="text-2xl font-bold text-green-600">{{ cop(panel.total_vendido) }}</p>
            <div class="flex items-center justify-between mt-2 pt-2 border-t border-gray-100">
              <div>
                <p class="text-[11px] text-gray-400">Cobrado</p>
                <p class="text-sm font-semibold text-blue-600">{{ cop(panel.ingresos_totales) }}</p>
              </div>
              <div class="text-right">
                <p class="text-[11px] text-gray-400">Por cobrar</p>
                <p class="text-sm font-semibold text-red-500">{{ cop(panel.cartera_pendiente) }}</p>
              </div>
            </div>
            <p class="text-[11px] text-gray-400 mt-1">Cobrado y por cobrar son de lo vendido en este rango. El dinero que entró en el mes (incluidas órdenes anteriores) está en “Cobranza del período”.</p>
            <p :class="['text-xs mt-2', varColor(panel.comparativa?.variacion_pct)]">
              {{ varLabel(panel.comparativa?.variacion_pct) }}
            </p>

            <!-- De qué tipo de orden viene lo vendido. Los tres suman el
                 número grande de arriba. -->
            <DesglosePorTipo
              v-if="panel.por_tipo"
              :datos="panel.por_tipo"
              titulo="De qué es lo vendido"
              class="mt-3"
            />
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4 col-span-2">
            <p class="text-xs text-gray-400 mb-1">Cobranza del período</p>
            <p class="text-xl font-bold text-blue-600 leading-tight">{{ cop(panel.cobranza_periodo) }}</p>
            <p class="text-[11px] text-gray-400 mt-1">Todo el dinero que entró en el rango, incluidos abonos a órdenes de meses anteriores. Por eso puede ser mayor que lo vendido.</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <p class="text-xs text-gray-400 mb-1">Órdenes totales</p>
            <p class="text-xl font-bold text-gray-800">{{ panel.ordenes_totales }}</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <p class="text-xs text-gray-400 mb-1">Entregadas</p>
            <p class="text-xl font-bold text-green-600">{{ panel.ordenes_entregadas }}</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <p class="text-xs text-gray-400 mb-1">Ticket promedio</p>
            <p class="text-lg font-bold text-gray-800 leading-tight">{{ cop(panel.ticket_promedio) }}</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <p class="text-xs text-gray-400 mb-1">Por cobrar del período</p>
            <p class="text-lg font-bold text-red-500 leading-tight">{{ cop(panel.cartera_pendiente) }}</p>
            <p class="text-[11px] text-gray-400 mt-1">Saldo de lo vendido en el rango. La deuda total a hoy está en la pestaña Cartera.</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <p class="text-xs text-gray-400 mb-1">Pendientes</p>
            <p class="text-xl font-bold text-amber-500">{{ panel.ordenes_pendientes }}</p>
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <p class="text-xs text-gray-400 mb-1">Canceladas</p>
            <p class="text-xl font-bold text-gray-400">{{ panel.ordenes_canceladas }}</p>
          </div>
        </div>

        <!-- Gráfica línea -->
        <div class="bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-center justify-between mb-3">
            <p class="text-sm font-semibold text-gray-700">Tendencia del período</p>
            <button
              @click="exportar('ventas')"
              :disabled="exportandoTipo !== null"
              class="text-xs text-blue-600 font-medium hover:underline disabled:opacity-50 disabled:no-underline"
            >{{ exportandoTipo === 'ventas' ? 'Exportando...' : 'Exportar' }}</button>
          </div>
          <div class="h-52">
            <canvas ref="lineCanvas"></canvas>
          </div>
        </div>
      </div>

      <!-- ══════ TAB: VENDEDORES ══════ -->
      <div v-show="tabActivo === 'vendedores' && auth.puedeReportes" class="space-y-4">

        <!-- Orden y filtros: mandan en la gráfica y en el ranking -->
        <div class="bg-white rounded-xl shadow-sm p-3 space-y-2">
          <div class="flex items-center gap-2">
            <label class="flex-1 min-w-0">
              <span class="sr-only">Ordenar por</span>
              <select v-model="vendOrden" class="w-full text-xs border border-gray-200 rounded-lg px-2 py-2 bg-white focus:ring-2 focus:ring-blue-500">
                <option v-for="c in CRITERIOS_VEND" :key="c.v" :value="c.v">Ordenar por: {{ c.l }}</option>
              </select>
            </label>
            <button type="button" @click="vendDesc = !vendDesc"
                    class="shrink-0 text-xs font-semibold border border-gray-200 rounded-lg px-2.5 py-2 bg-white text-gray-700 hover:bg-gray-50">
              {{ vendDesc ? 'Mayor a menor ↓' : 'Menor a mayor ↑' }}
            </button>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <label class="flex items-center gap-1.5 text-xs text-gray-700">
              <input type="checkbox" v-model="vendSoloConMovimiento" class="w-4 h-4 rounded border-gray-300 text-blue-600" />
              Esconder a quien no tiene nada
              <span v-if="vendOcultos" class="text-gray-400">({{ vendOcultos }})</span>
            </label>
            <label class="flex items-center gap-1.5 text-xs text-gray-500">
              Gráfica
              <select v-model.number="vendCuantos" class="text-xs border border-gray-200 rounded-lg px-1.5 py-1 bg-white">
                <option :value="5">Top 5</option>
                <option :value="8">Top 8</option>
                <option :value="10">Top 10</option>
                <option :value="0">Todos</option>
              </select>
            </label>
          </div>
        </div>

        <!-- Gráfica horizontal -->
        <div v-if="vendedoresGrafica.length" class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-sm font-semibold text-gray-700 mb-3">
            {{ criterioVend.l }} por vendedor
            <span class="font-normal text-gray-400">· {{ vendCuantos ? `top ${Math.min(vendCuantos, vendedoresOrdenados.length)}` : 'todos' }}</span>
          </p>
          <div :style="{ height: `${vendedoresGrafica.length * 44 + 20}px` }">
            <canvas ref="vendCanvas"></canvas>
          </div>
        </div>

        <!-- Tabla ranking -->
        <div class="bg-white rounded-xl shadow-sm overflow-hidden">
          <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <p class="text-sm font-semibold text-gray-700">
              Ranking por {{ criterioVend.l.toLowerCase() }}
              <span class="font-normal text-gray-400">· {{ vendDesc ? 'mayor a menor' : 'menor a mayor' }}</span>
            </p>
            <button
              @click="exportar('vendedores')"
              :disabled="exportandoTipo !== null"
              class="text-xs text-blue-600 font-medium hover:underline disabled:opacity-50 disabled:no-underline"
            >{{ exportandoTipo === 'vendedores' ? 'Exportando...' : 'Exportar' }}</button>
          </div>
          <!-- Qué significa cada color de las barritas de "Cobrado". Va una
               sola vez: repetirla por fila sería ruido. -->
          <div class="flex flex-wrap items-center gap-3 px-3 pb-2 text-[11px] text-gray-500">
            <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-sm" style="background:#2a78d6" /> Ventas</span>
            <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-sm" style="background:#eb6834" /> Restauraciones</span>
            <span class="flex items-center gap-1"><span class="w-2 h-2 rounded-sm" style="background:#1baf7a" /> FV2</span>
          </div>
          <FilaDesliza tabla class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="bg-gray-50 text-xs text-gray-500">
                <tr>
                  <th class="px-3 py-2 text-left">#</th>
                  <th class="px-3 py-2 text-left">Nombre</th>
                  <!-- Tocar un encabezado ordena por esa columna; tocarlo otra vez la invierte.
                       La columna que manda va primero (al lado del nombre, así en el
                       celular no queda escondida a la derecha) y en azul con su flecha. -->
                  <th v-for="h in columnasVend" :key="h.v"
                      class="px-3 py-2 text-right whitespace-nowrap">
                    <button type="button"
                            @click="vendOrden === h.v ? (vendDesc = !vendDesc) : (vendOrden = h.v, vendDesc = true)"
                            :class="vendOrden === h.v ? 'text-blue-700 font-bold' : 'hover:text-gray-700'">
                      {{ h.l }}<span v-if="vendOrden === h.v"> {{ vendDesc ? '↓' : '↑' }}</span>
                    </button>
                  </th>
                  <th class="px-3 py-2 text-left">Tienda</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="(v, i) in vendedoresOrdenados" :key="v.id"
                  class="hover:bg-gray-50 cursor-pointer"
                  @click="router.push({ name: 'stats-vendedor', params: { id: v.id } })">
                  <td class="px-3 py-2.5">
                    <span :class="['w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold',
                      i === 0 ? 'bg-yellow-100 text-yellow-700' :
                      i === 1 ? 'bg-gray-100 text-gray-600' :
                      i === 2 ? 'bg-orange-100 text-orange-700' : 'text-gray-400']">
                      {{ i + 1 }}
                    </span>
                  </td>
                  <td class="px-3 py-2.5 font-medium text-gray-800">
                    {{ v.nombre }}
                    <span v-if="v.rol === 'supervisor'" class="ml-1 text-xs bg-purple-100 text-purple-700 px-1.5 py-0.5 rounded-full font-semibold">Sup</span>
                    <span v-if="v.rol === 'ebanista'" class="ml-1 text-xs bg-orange-100 text-orange-700 px-1.5 py-0.5 rounded-full font-semibold">Eba</span>
                  </td>
                  <!-- La columna que manda va primero y en negrita; las demás, normales. -->
                  <td v-for="col in columnasVend" :key="col.v"
                      :class="['px-3 py-2.5 text-right whitespace-nowrap', col.color,
                        vendOrden === col.v ? 'font-bold' : 'font-normal text-xs']">
                    <template v-if="col.v === 'ordenes_totales'">{{ v.ordenes_totales }}</template>
                    <template v-else>{{ cop(v[col.v]) }}</template>
                    <!-- De qué es lo que cobró. La leyenda está encima de la
                         tabla; aquí el detalle va en el tooltip para no
                         ensanchar la fila. -->
                    <DesglosePorTipo v-if="col.v === 'ingresos' && v.ingresos_por_tipo" :datos="v.ingresos_por_tipo" solo-barra />
                  </td>
                  <td class="px-3 py-2.5 text-gray-500 text-xs whitespace-nowrap">{{ v.tienda }}</td>
                </tr>
              </tbody>
            </table>
          </FilaDesliza>
        </div>
      </div>

      <!-- ══════ TAB: TIENDAS ══════ -->
      <div v-show="tabActivo === 'tiendas' && auth.puedeReportes" class="space-y-4">

        <!-- Esta pestaña es para comparar unas tiendas con otras, así que sale
             siempre completa. Si hay una tienda elegida arriba se dice, porque
             si no parece que el filtro dejó de funcionar. -->
        <p v-if="tiendaFiltroNombre" class="text-xs text-gray-400 bg-gray-50 rounded-lg px-3 py-2">
          Salen todas para poder compararlas — el filtro de "{{ tiendaFiltroNombre }}" aplica en las demás pestañas.
        </p>

        <!-- Orden y filtros: mandan en la gráfica y en las tarjetas -->
        <div class="bg-white rounded-xl shadow-sm p-3 space-y-2">
          <div class="flex items-center gap-2">
            <label class="flex-1 min-w-0">
              <span class="sr-only">Ordenar por</span>
              <select v-model="tiendOrden" class="w-full text-xs border border-gray-200 rounded-lg px-2 py-2 bg-white focus:ring-2 focus:ring-blue-500">
                <option v-for="c in CRITERIOS_TIEND" :key="c.v" :value="c.v">Ordenar por: {{ c.l }}</option>
              </select>
            </label>
            <button type="button" @click="tiendDesc = !tiendDesc"
                    class="shrink-0 text-xs font-semibold border border-gray-200 rounded-lg px-2.5 py-2 bg-white text-gray-700 hover:bg-gray-50">
              {{ tiendDesc ? 'Mayor a menor ↓' : 'Menor a mayor ↑' }}
            </button>
          </div>
          <label class="flex items-center gap-1.5 text-xs text-gray-700">
            <input type="checkbox" v-model="tiendSoloConVentas" class="w-4 h-4 rounded border-gray-300 text-blue-600" />
            Esconder las que no vendieron en el período
          </label>
        </div>

        <!-- Gráfica barras -->
        <div v-if="tiendasOrdenadas.length" class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-sm font-semibold text-gray-700 mb-3">
            {{ criterioTiend.l }} por tienda
            <span class="font-normal text-gray-400">· {{ tiendDesc ? 'mayor a menor' : 'menor a mayor' }}</span>
          </p>
          <div class="h-48">
            <canvas ref="tiendCanvas"></canvas>
          </div>
        </div>

        <!-- Cards por tienda -->
        <div class="grid grid-cols-1 gap-3">
          <div v-for="(t, i) in tiendasOrdenadas" :key="t.tienda_id ?? `ind-${t.usuario_id}`"
            class="bg-white rounded-xl shadow-sm p-4 border-l-4"
            :style="{ borderColor: TIENDA_COLORS[i % TIENDA_COLORS.length] }">
            <div class="flex justify-between items-start mb-3">
              <div>
                <p class="font-semibold text-gray-800">{{ t.nombre }}</p>
                <p v-if="t.ciudad" class="text-xs text-gray-400">{{ t.ciudad }}</p>
              </div>
              <div class="text-right">
                <p class="text-[10px] uppercase tracking-wide text-gray-400">Vendido en el período</p>
                <p class="text-lg font-bold text-green-700">{{ cop(t.total_vendido) }}</p>
                <!-- Las dos partes del total: lo que ya entró y lo que falta.
                     Antes decía "Cobrado · Cartera" sin decir que eran
                     pedazos del mismo número. -->
                <p class="text-xs text-gray-400">
                  = cobrado <span class="text-gray-600 font-medium">{{ cop(t.ingresos) }}</span>
                  + por cobrar <span class="text-red-500 font-medium">{{ cop(t.cartera_pendiente) }}</span>
                </p>
              </div>
            </div>
            <div class="grid grid-cols-3 gap-2 text-center text-xs">
              <div class="bg-gray-50 rounded-lg py-1.5">
                <p class="font-semibold text-gray-800">{{ t.ordenes_totales }}</p>
                <p class="text-gray-400">Órdenes</p>
              </div>
              <div class="bg-gray-50 rounded-lg py-1.5">
                <p class="font-semibold text-green-600">{{ t.ordenes_entregadas }}</p>
                <p class="text-gray-400">Entregadas</p>
              </div>
              <div class="bg-gray-50 rounded-lg py-1.5">
                <p class="font-semibold text-gray-800">{{ cop(t.ticket_promedio) }}</p>
                <p class="text-gray-400">Ticket</p>
              </div>
            </div>

            <!-- De qué es lo VENDIDO (suma el total de arriba). El reparto de
                 lo cobrado va debajo, más chico: antes solo se mostraba ese y
                 parecía que faltaba plata, porque no suma el total sino lo
                 que ya entró. -->
            <DesglosePorTipo
              v-if="t.vendido_por_tipo"
              :datos="t.vendido_por_tipo"
              titulo="De qué es lo vendido"
              class="mt-3"
            />
            <div v-if="t.ingresos_por_tipo && t.ingresos > 0" class="mt-2 text-[11px] text-gray-400">
              De eso ya se cobró {{ cop(t.ingresos) }}:
              <span v-if="t.ingresos_por_tipo.venta > 0">ventas {{ cop(t.ingresos_por_tipo.venta) }}</span>
              <span v-if="t.ingresos_por_tipo.restauracion > 0"> · restauraciones {{ cop(t.ingresos_por_tipo.restauracion) }}</span>
              <span v-if="t.ingresos_por_tipo.fv2 > 0"> · FV2 {{ cop(t.ingresos_por_tipo.fv2) }}</span>
            </div>
            <p v-if="t.cobranza_periodo != null" class="mt-1 text-[11px] text-gray-400">
              Caja del período <span class="text-gray-600 font-medium">{{ cop(t.cobranza_periodo) }}</span>
              <span class="text-gray-300">— todo lo que entró en estas fechas, también abonos de órdenes de meses anteriores</span>
            </p>

            <!-- Las restauraciones que un independiente compartió con esta
                 tienda. Solo informativo: ya suman en la tarjeta de quien las
                 subió, y ponerlas también aquí las contaría dos veces. -->
            <div v-if="t.restauraciones_compartidas?.ordenes"
                 class="mt-2 rounded-lg bg-orange-50 border border-orange-100 px-2.5 py-1.5 text-[11px]">
              <p class="text-orange-800">
                <span class="font-semibold">Restauraciones compartidas con la tienda:</span>
                {{ t.restauraciones_compartidas.ordenes }}
                {{ t.restauraciones_compartidas.ordenes === 1 ? 'orden' : 'órdenes' }} ·
                <span class="font-semibold">{{ cop(t.restauraciones_compartidas.valor) }}</span>
                <span class="text-orange-600">(cobrado {{ cop(t.restauraciones_compartidas.cobrado) }})</span>
              </p>
              <p class="text-orange-600/80 text-[10px] leading-snug">
                No se suman al total de ventas de arriba: las sube el independiente y ya cuentan en su tarjeta.
              </p>
            </div>

            <!-- Barra meta mensual -->
            <div v-if="t.meta_mes?.meta" class="mt-3 pt-3 border-t border-gray-100">
              <div class="flex items-center justify-between mb-1">
                <p class="text-xs font-semibold text-gray-600">Meta {{ t.meta_mes.mes }}</p>
                <span :class="['text-xs font-bold px-2 py-0.5 rounded-full',
                  t.meta_mes.pct >= 100 ? 'bg-green-100 text-green-700' :
                  t.meta_mes.pct >= 80  ? 'bg-blue-100 text-blue-700' :
                  t.meta_mes.pct >= 50  ? 'bg-yellow-100 text-yellow-700' :
                  'bg-gray-100 text-gray-500']">
                  {{ formatPct(t.meta_mes.pct) }}%
                </span>
              </div>
              <div class="h-2 bg-gray-100 rounded-full overflow-hidden mb-1.5">
                <div class="h-full rounded-full transition-all duration-700"
                  :class="[
                    t.meta_mes.pct >= 100 ? 'bg-green-500' :
                    t.meta_mes.pct >= 80  ? 'bg-blue-500' :
                    t.meta_mes.pct >= 50  ? 'bg-yellow-400' : 'bg-gray-300'
                  ]"
                  :style="{ width: `${Math.min(t.meta_mes.pct, 100)}%` }"
                />
              </div>
              <div class="flex items-center justify-between text-[11px] text-gray-400">
                <span>Cuenta para la meta: <span class="font-semibold text-gray-600">{{ cop(t.meta_mes.total_tienda) }}</span></span>
                <span>Meta: <span class="font-semibold text-gray-600">{{ cop(t.meta_mes.meta) }}</span></span>
              </div>
              <!-- Lo vendido sin el 50% pagado sigue siendo venta, pero no le
                   suma a la meta hasta que el cliente pague la mitad. -->
              <p v-if="t.meta_mes.sin_mitad > 0" class="mt-1 text-[11px] text-amber-700">
                + {{ cop(t.meta_mes.sin_mitad) }} vendido sin {{ partePagada(reglasCom.meta_req_pagado_pct) }} (todavía no cuenta)
              </p>
              <!-- No es el "vendido" de arriba: la meta se mide como en
                   Bonificaciones (mes calendario, con el 50% pagado, sin
                   restauraciones ni cancelados, con la mitad que abonan los
                   independientes y sin la bonificación del datáfono), y el período
                   de arriba puede ser otro. -->
              <p class="mt-1 text-[10px] text-gray-300 leading-snug">
                Es lo del mes calendario que cuenta en Bonificaciones: solo ventas con {{ partePagada(reglasCom.meta_req_pagado_pct) }} (sin restauraciones ni canceladas),
                más {{ laParte(reglasCom.almacen_fraccion_meta) }} que le abonan los independientes, y a lo pagado con tarjeta se le quita la bonificación del datáfono.
              </p>
              <p v-if="t.meta_mes.cumplida" class="mt-1 text-[11px] font-semibold text-green-600">✓ ¡Meta alcanzada!</p>
              <p v-else class="mt-1 text-[11px] text-gray-400">
                Faltan <span class="font-semibold text-gray-600">{{ cop(t.meta_mes.meta - t.meta_mes.total_tienda) }}</span>
              </p>
            </div>

            <div v-if="t.vendedor_destacado" class="mt-3 text-xs text-gray-500 flex items-center gap-1">
              <StarIcon class="w-4 h-4 text-yellow-500 inline-block" />
              <span>{{ t.vendedor_destacado.nombre }}</span>
              <span class="text-gray-400">— {{ cop(t.vendedor_destacado.ingresos) }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- ══════ TAB: PRODUCTOS ══════ -->
      <div v-show="tabActivo === 'productos'" class="space-y-4">

        <!-- Por clase: catálogo, personalizado, diseño nuevo, único, restauración -->
        <FilaDesliza v-if="tiposProductos.length" class="flex gap-2 overflow-x-auto pb-1 -mx-1 px-1">
          <button
            v-for="c in chipsClase" :key="c.v"
            type="button"
            @click="filtrarPorClase(c.v)"
            :class="['shrink-0 rounded-xl border px-3 py-1.5 text-left transition-colors',
              claseFiltro === c.v ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white border-gray-200 text-gray-700 hover:border-blue-300']"
          >
            <span class="block text-xs font-semibold whitespace-nowrap">{{ c.label }}</span>
            <span :class="['block text-[11px] whitespace-nowrap', claseFiltro === c.v ? 'text-blue-100' : 'text-gray-400']">{{ copCompact(c.valor) }}</span>
          </button>
        </FilaDesliza>
        <!-- Escoger una clase cambia la gráfica, las categorías y el top de abajo:
             se dice aquí, junto a lo que se tocó, con un atajo al top
             (usuario, 2026-12-01: no se enteraba de que algo había cambiado). -->
        <div v-if="claseFiltro" class="-mt-2 flex items-center justify-between gap-2 rounded-xl border border-blue-200 bg-white px-3 py-2">
          <p class="text-xs text-gray-700 min-w-0">
            Mostrando solo <span class="font-semibold">{{ chipsClase.find(c => c.v === claseFiltro)?.label }}</span>
          </p>
          <div class="flex items-center gap-3 shrink-0">
            <button type="button" @click="verTopProductos" class="text-xs font-semibold text-blue-600">Ver productos ↓</button>
            <button type="button" @click="filtrarPorClase('')" class="text-xs text-gray-500 underline">Quitar</button>
          </div>
        </div>

        <!-- Stats por categoría -->
        <div v-if="categorias.length" class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-sm font-semibold text-gray-700 mb-3">Ventas por categoría</p>

          <!-- Dona chart -->
          <div class="h-52 mb-4">
            <canvas ref="donaCanvas"></canvas>
          </div>

          <!-- Category cards: cada una abre sus productos en una hoja -->
          <p class="text-xs text-gray-500 mb-2">Toca una categoría para ver sus productos.</p>
          <div class="space-y-2">
            <button
              v-for="cat in categorias" :key="cat.categoria"
              type="button"
              @click="abrirCategoria(cat)"
              class="w-full flex items-center gap-3 rounded-xl px-3 py-2.5 text-left border border-gray-100 bg-gray-50 hover:border-blue-200 transition-colors"
            >
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800 truncate">{{ cat.categoria }}</p>
                <p class="text-xs text-gray-500">{{ cat.num_productos }} producto{{ cat.num_productos !== 1 ? 's' : '' }} · {{ cat.cantidad }} uds. vendidas</p>
              </div>
              <MoneyDisplay :amount="cat.valor_total" class="text-sm font-bold flex-shrink-0 text-blue-600" />
              <ChevronRightIcon class="w-4 h-4 text-gray-400 shrink-0" />
            </button>
          </div>
        </div>

        <!-- Buscar producto -->
        <Buscador
          v-model="busquedaProducto" placeholder="Buscar producto por nombre..." fuente="productos"
          :sin-resultados="!productos.length" @buscar="buscarProducto()"
        />

        <!-- Tabla top productos -->
        <div ref="topProductosEl" class="bg-white rounded-xl shadow-sm overflow-hidden scroll-mt-4">
          <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <p class="text-sm font-semibold text-gray-700">
              <template v-if="busquedaProducto">Resultados: "{{ busquedaProducto }}"</template>
              <template v-else-if="categoriaFiltro">Top productos — {{ categoriaFiltro }}</template>
              <template v-else-if="claseFiltro">Top — {{ chipsClase.find(c => c.v === claseFiltro)?.label }}</template>
              <template v-else>Top 10 productos</template>
            </p>
            <!-- Por plata o por unidades -->
            <div class="flex gap-0.5 bg-gray-100 rounded-lg p-0.5 ml-auto mr-3">
              <button
                v-for="o in [{ v: 'valor', l: 'Por $' }, { v: 'cantidad', l: 'Por unidades' }]"
                :key="o.v"
                type="button"
                @click="cambiarOrdenProductos(o.v)"
                :class="['text-xs font-semibold px-2 py-1 rounded-md transition-colors',
                  ordenProductos === o.v ? 'bg-white shadow-sm text-blue-700' : 'text-gray-500 hover:text-gray-700']"
              >{{ o.l }}</button>
            </div>
            <button
              @click="exportar('productos-top')"
              :disabled="exportandoTipo !== null"
              class="text-xs text-blue-600 font-medium hover:underline disabled:opacity-50 disabled:no-underline"
            >{{ exportandoTipo === 'productos-top' ? 'Exportando...' : 'Exportar' }}</button>
          </div>
          <ul class="divide-y divide-gray-100">
            <li v-for="(p, i) in productos" :key="`${p.clase}-${p.producto_id ?? p.nombre}`"
              class="flex items-center gap-3 px-4 py-3">
              <span class="w-6 h-6 rounded-full bg-blue-50 text-blue-600 text-xs font-bold flex items-center justify-center flex-shrink-0">{{ i + 1 }}</span>
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800 flex items-center gap-1.5 min-w-0">
                  <span class="truncate">{{ p.nombre }}</span>
                  <span
                    v-if="p.clase && p.clase !== 'catalogo'"
                    :class="['shrink-0 text-[10px] font-semibold rounded-full px-1.5 py-0.5', CLASES_PRODUCTO[p.clase]?.cls]"
                  >{{ CLASES_PRODUCTO[p.clase]?.label }}</span>
                </p>
                <p class="text-xs text-gray-400">{{ p.categoria }} · x{{ p.cantidad }} uds.</p>
              </div>
              <MoneyDisplay :amount="p.valor_total" class="text-sm font-semibold flex-shrink-0" />
            </li>
          </ul>
          <p v-if="!productos.length" class="text-center py-6 text-sm text-gray-400">Sin ventas en este período.</p>
        </div>
      </div>

      <!-- Hoja de una categoría: sus productos más vendidos, a la vista apenas
           se toca la categoría (antes había que bajar a buscar el top). -->
      <Teleport to="body">
        <Transition name="hoja-cat">
          <div
            v-if="hojaCategoria"
            class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center sm:p-4"
            @click.self="cerrarCategoria"
          >
            <div class="hoja-cat-panel bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl h-[85vh] sm:h-[78vh] flex flex-col shadow-xl overflow-hidden"
                 role="dialog" aria-modal="true" :aria-label="hojaCategoria.categoria">
              <div class="shrink-0 px-4 pt-2 pb-3 border-b border-gray-100">
                <div class="sm:hidden mx-auto mb-2 h-1 w-10 rounded-full bg-gray-200"></div>
                <div class="flex items-start justify-between gap-2">
                  <div class="min-w-0">
                    <h3 class="text-base font-bold text-gray-800 truncate">{{ hojaCategoria.categoria }}</h3>
                    <p class="text-xs text-gray-500">
                      {{ hojaCategoria.num_productos }} producto{{ hojaCategoria.num_productos !== 1 ? 's' : '' }} ·
                      {{ hojaCategoria.cantidad }} uds. vendidas
                    </p>
                  </div>
                  <div class="flex items-center gap-1 shrink-0">
                    <MoneyDisplay :amount="hojaCategoria.valor_total" class="text-base font-bold text-blue-600" />
                    <button type="button" @click="cerrarCategoria"
                            class="w-8 h-8 -mr-1 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-600 hover:bg-gray-100"
                            aria-label="Cerrar">
                      <XMarkIcon class="w-5 h-5" />
                    </button>
                  </div>
                </div>
                <div class="mt-3 flex items-center justify-between gap-2">
                  <p class="text-xs font-semibold text-gray-600">
                    {{ productos.length >= 20 ? 'Los 20 más vendidos' : 'Más vendidos' }}
                  </p>
                  <div class="flex gap-0.5 bg-gray-100 rounded-lg p-0.5">
                    <button
                      v-for="o in [{ v: 'valor', l: 'Por $' }, { v: 'cantidad', l: 'Por unidades' }]"
                      :key="o.v"
                      type="button"
                      @click="ordenEnCategoria(o.v)"
                      :class="['text-xs font-semibold px-2 py-1 rounded-md transition-colors',
                        ordenProductos === o.v ? 'bg-white shadow-sm text-blue-700' : 'text-gray-500 hover:text-gray-700']"
                    >{{ o.l }}</button>
                  </div>
                </div>
              </div>

              <div class="flex-1 overflow-y-auto overscroll-contain">
                <div v-if="cargandoCategoria" class="flex justify-center py-12">
                  <IconoS class="w-8 h-8 text-blue-500" />
                </div>
                <template v-else>
                  <ul class="divide-y divide-gray-100">
                    <li v-for="(p, i) in productos" :key="`${p.clase}-${p.producto_id ?? p.nombre}`"
                      class="flex items-center gap-3 px-4 py-3">
                      <span class="w-6 h-6 rounded-full bg-gray-100 text-gray-700 text-xs font-bold flex items-center justify-center flex-shrink-0">{{ i + 1 }}</span>
                      <div class="flex-1 min-w-0">
                        <p class="text-sm font-medium text-gray-800 flex items-center gap-1.5 min-w-0">
                          <span class="truncate">{{ p.nombre }}</span>
                          <span
                            v-if="p.clase && p.clase !== 'catalogo'"
                            :class="['shrink-0 text-[11px] font-semibold rounded-full px-1.5 py-0.5', CLASES_PRODUCTO[p.clase]?.cls]"
                          >{{ CLASES_PRODUCTO[p.clase]?.label }}</span>
                        </p>
                        <p class="text-xs text-gray-500">x{{ p.cantidad }} uds.</p>
                      </div>
                      <MoneyDisplay :amount="p.valor_total" class="text-sm font-semibold flex-shrink-0" />
                    </li>
                  </ul>
                  <p v-if="!productos.length" class="text-center py-10 text-sm text-gray-400">Sin ventas de esta categoría en el período.</p>
                </template>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>

      <!-- ══════ TAB: CARTERA ══════ -->
      <!-- La tienda elegida arriba manda: la lista y el Excel salen de ella. -->
      <div v-show="tabActivo === 'cartera'" class="space-y-3">
        <SaldosAFavorLista v-if="auth.puedeReportes || auth.isFacturador" :tienda-id="tiendaFiltro" />
        <CarteraLista :ordenes="cartera" :tienda-id="tiendaFiltro" />
      </div>

      <!-- ══════ TAB: PRODUCCIÓN ══════ -->
      <!-- Lo que está atrasado AHORA, no lo que se atrasó en el período. La tienda de arriba sí manda. -->
      <div v-show="tabActivo === 'produccion'">
        <ProduccionAtrasos :atrasos="retrasos" :tienda-id="tiendaFiltro" />
      </div>

      <!-- ══════ TAB: CANALES ══════ -->
      <div v-show="tabActivo === 'canales' && auth.puedeReportes" class="space-y-4">

        <div v-if="cargandoCanales" class="flex justify-center py-10">
          <IconoS class="w-6 h-6 text-blue-500" />
        </div>

        <template v-else-if="canalesData">

          <!-- KPI total -->
          <div class="grid grid-cols-2 gap-3">
            <div class="bg-white rounded-xl shadow-sm p-4">
              <p class="text-xs text-gray-400 mb-1">Total órdenes</p>
              <p class="text-2xl font-bold text-gray-800">{{ canalesData.total_ordenes }}</p>
            </div>
            <div class="bg-white rounded-xl shadow-sm p-4">
              <p class="text-xs text-gray-400 mb-1">Valor bruto</p>
              <p class="text-xl font-bold text-blue-600">{{ cop(canalesData.total_valor) }}</p>
            </div>
          </div>

          <!-- Lista por canal -->
          <div class="bg-white rounded-xl shadow-sm overflow-hidden">
            <div class="px-4 py-3 border-b border-gray-100">
              <p class="text-sm font-semibold text-gray-700">Ventas por canal</p>
            </div>
            <div class="divide-y divide-gray-50">
              <div
                v-for="c in canalesData.por_canal"
                :key="c.canal"
                class="px-4 py-3.5"
              >
                <div class="flex items-center justify-between mb-2">
                  <div class="flex items-center gap-2">
                    <span
                      class="w-2.5 h-2.5 rounded-full flex-shrink-0"
                      :style="{ background: CANAL_COLORS[c.canal] ?? '#94a1b3' }"
                    />
                    <span class="text-sm font-semibold text-gray-800">
                      {{ CANAL_LABELS[c.canal] ?? c.canal }}
                    </span>
                  </div>
                  <div class="text-right">
                    <p class="text-sm font-bold text-blue-600">{{ cop(c.valor_bruto) }}</p>
                    <p class="text-xs text-gray-400">{{ c.total_ordenes }} orden{{ c.total_ordenes !== 1 ? 'es' : '' }}</p>
                  </div>
                </div>
                <!-- Barra de progreso -->
                <div class="h-1.5 bg-gray-100 rounded-full overflow-hidden">
                  <div
                    class="h-full rounded-full transition-all"
                    :style="{
                      width: c.pct_valor + '%',
                      background: CANAL_COLORS[c.canal] ?? '#94a1b3',
                    }"
                  />
                </div>
                <div class="flex justify-between text-[11px] text-gray-400 mt-1">
                  <span>{{ formatPct(c.pct_ordenes) }}% de órdenes</span>
                  <span>{{ formatPct(c.pct_valor) }}% del valor</span>
                </div>
              </div>
            </div>
            <p v-if="!canalesData.por_canal.length" class="text-center py-8 text-sm text-gray-400">
              Sin órdenes en este período.
            </p>
          </div>

        </template>

        <div v-else-if="!cargandoCanales" class="text-center py-12 text-gray-400 text-sm">
          Haz clic en el tab para cargar los datos de canales.
        </div>
      </div>

      <!-- ══════ TAB: CONDUCTORES ══════ -->
      <div v-show="tabActivo === 'conductores' && auth.puedeReportes" class="space-y-3">

        <div v-if="cargandoConductores" class="flex justify-center py-10">
          <IconoS class="w-6 h-6 text-blue-500" />
        </div>

        <template v-else-if="conductores">
          <p class="text-sm text-gray-500">{{ conductores.length }} conductor{{ conductores.length !== 1 ? 'es' : '' }} activo{{ conductores.length !== 1 ? 's' : '' }}</p>

          <div v-if="!conductores.length" class="text-center py-10 text-gray-400 text-sm">
            No hay conductores activos registrados.
          </div>

          <div v-else class="rejilla">
            <div
              v-for="(c, i) in conductores"
              :key="c.id"
              class="bg-white rounded-xl shadow-sm p-4 border-l-4"
              :style="{ borderColor: TIENDA_COLORS[i % TIENDA_COLORS.length] }"
            >
              <div class="flex items-center justify-between mb-3">
                <div class="flex items-center gap-2">
                  <span :class="['w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold',
                    i === 0 ? 'bg-yellow-100 text-yellow-700' :
                    i === 1 ? 'bg-gray-100 text-gray-600' :
                    i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-blue-50 text-blue-600']">
                    {{ i + 1 }}
                  </span>
                  <p class="font-semibold text-gray-800 text-sm">{{ c.nombre }}</p>
                </div>
                <span v-if="c.pendientes > 0" class="text-xs bg-amber-100 text-amber-700 font-semibold px-2 py-0.5 rounded-full">
                  {{ c.pendientes }} pendiente{{ c.pendientes !== 1 ? 's' : '' }}
                </span>
              </div>

              <div class="grid grid-cols-3 gap-2 text-center text-xs">
                <div class="bg-gray-50 rounded-lg py-2">
                  <p class="text-lg font-bold text-gray-800">{{ c.entregas }}</p>
                  <p class="text-gray-400 mt-0.5">Entregas</p>
                </div>
                <div class="bg-green-50 rounded-lg py-2 col-span-2">
                  <p class="text-lg font-bold text-green-600">{{ cop(c.cobrado) }}</p>
                  <p class="text-gray-400 mt-0.5">Cobrado en ruta</p>
                </div>
              </div>
            </div>
          </div>
        </template>

        <div v-else class="text-center py-12 text-gray-400 text-sm">
          Haz clic en el tab para cargar los datos de conductores.
        </div>
      </div>

      <!-- ══════ TAB: INTERESADOS ══════ -->
      <div v-show="tabActivo === 'interesados'" class="space-y-4">

        <div v-if="cargandoInteresados" class="flex justify-center py-10">
          <IconoS class="w-6 h-6 text-amber-500" />
        </div>

        <template v-else-if="interesados">

          <!-- KPIs -->
          <div class="grid grid-cols-2 gap-3">
            <div class="bg-white rounded-xl shadow-sm p-4 col-span-2">
              <p v-if="tiendaFiltroNombre" class="text-xs font-semibold text-amber-600 mb-2">
                Tienda: {{ tiendaFiltroNombre }}
              </p>
              <div class="flex items-center gap-4">
                <div class="flex-1">
                  <p class="text-xs text-gray-400 mb-1">Leads activos</p>
                  <p class="text-2xl font-bold text-amber-600">{{ interesados.total }}</p>
                </div>
                <div class="flex-1 border-l border-gray-100 pl-4">
                  <p class="text-xs text-gray-400 mb-1">Nuevos en el período</p>
                  <p class="text-2xl font-bold text-gray-800">{{ interesados.nuevos_periodo }}</p>
                </div>
              </div>
            </div>
          </div>

          <!-- Top categorías de interés -->
          <div class="bg-white rounded-xl shadow-sm overflow-hidden">
            <div class="px-4 py-3 border-b border-gray-100">
              <p class="text-sm font-semibold text-gray-700">Lo que más preguntan</p>
              <p class="text-xs text-gray-400 mt-0.5">Categorías de interés registradas al guardar el prospecto</p>
            </div>
            <div v-if="interesados.top_categorias.length" class="divide-y divide-gray-50">
              <div
                v-for="(cat, i) in interesados.top_categorias"
                :key="cat.categoria"
                class="flex items-center gap-3 px-4 py-3"
              >
                <span :class="['w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold flex-shrink-0',
                  i === 0 ? 'bg-amber-100 text-amber-700' :
                  i === 1 ? 'bg-gray-100 text-gray-600' :
                  i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-gray-50 text-gray-400']">
                  {{ i + 1 }}
                </span>
                <div class="flex-1 min-w-0">
                  <p class="text-sm font-medium text-gray-800 capitalize">{{ cat.categoria.replace(/_/g, ' ') }}</p>
                  <div class="mt-1 h-1.5 bg-gray-100 rounded-full overflow-hidden">
                    <div
                      class="h-full bg-amber-400 rounded-full"
                      :style="{ width: `${Math.round((cat.total / interesados.top_categorias[0].total) * 100)}%` }"
                    />
                  </div>
                </div>
                <span class="text-sm font-bold text-gray-700 flex-shrink-0">{{ cat.total }}</span>
              </div>
            </div>
            <p v-else class="text-center py-8 text-sm text-gray-400">
              Ningún interesado tiene categorías registradas aún.
            </p>
          </div>

          <!-- Por tienda -->
          <div v-if="interesados.por_tienda.length" class="rejilla">
            <p class="col-span-full text-sm font-semibold text-gray-700">Por tienda</p>
            <div
              v-for="(t, i) in interesados.por_tienda"
              :key="t.tienda_id"
              class="bg-white rounded-xl shadow-sm p-4 border-l-4"
              :style="{ borderColor: TIENDA_COLORS[i % TIENDA_COLORS.length] }"
            >
              <div class="flex items-center justify-between mb-2">
                <p class="font-semibold text-gray-800 text-sm">{{ t.tienda }}</p>
                <span class="text-sm font-bold text-amber-600">{{ t.total }} {{ t.total === 1 ? 'persona' : 'personas' }}</span>
              </div>
              <div v-if="t.top_categorias.length" class="flex flex-wrap gap-1.5">
                <span
                  v-for="cat in t.top_categorias"
                  :key="cat.categoria"
                  class="inline-flex items-center gap-1 text-xs bg-amber-50 text-amber-800 border border-amber-200 px-2.5 py-1 rounded-full font-medium"
                >
                  {{ cat.categoria }}
                  <span class="bg-amber-200 text-amber-900 text-[10px] font-bold px-1.5 py-0.5 rounded-full leading-none">{{ cat.total }}</span>
                </span>
              </div>
              <p v-else class="text-xs text-gray-400 italic">Sin categorías registradas</p>
            </div>
          </div>

          <!-- Interesados sin tienda asignada -->
          <p
            v-if="interesados.total > 0 && !interesados.por_tienda.length"
            class="text-xs text-center text-gray-400 py-2"
          >
            Los interesados existentes no tienen tienda asignada. Los nuevos se asignarán automáticamente.
          </p>

        </template>

        <div v-else-if="!cargandoInteresados" class="text-center py-12 text-gray-400 text-sm">
          Haz clic en el tab para cargar los datos de interesados.
        </div>

      </div>

      <!-- ══════ TAB: RESUMEN MENSUAL ══════ -->
      <div v-show="tabActivo === 'resumen-mensual'" class="space-y-4">

        <!-- Loading -->
        <div v-if="cargandoResumen" class="flex justify-center py-10">
          <IconoS class="w-6 h-6 text-blue-500" />
        </div>

        <template v-else-if="resumenMensual">

          <!-- Header + export -->
          <div class="bg-blue-50 border border-blue-200 rounded-xl p-4 flex items-center justify-between gap-3">
            <div>
              <p class="text-sm font-bold text-blue-800">Resumen mensual — {{ resumenMensual.mes }}</p>
              <p class="text-xs text-blue-600 mt-0.5">Del {{ resumenMensual.desde }} al {{ resumenMensual.hasta }}</p>
            </div>
            <button
              @click="exportarResumenMensual"
              :disabled="exportandoResumen"
              class="flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold px-3 py-2 rounded-lg hover:bg-blue-700 disabled:opacity-60 transition-colors flex-shrink-0"
            >
              <IconoS v-if="exportandoResumen" class="w-4 h-4" />
              <svg v-else class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
              </svg>
              {{ exportandoResumen ? 'Exportando...' : 'Exportar Excel' }}
            </button>
          </div>

          <!-- Top 20 general -->
          <div class="bg-white rounded-xl shadow-sm overflow-hidden">
            <div class="px-4 py-3 border-b border-gray-100">
              <p class="text-sm font-semibold text-gray-700">Top 20 productos — General</p>
            </div>
            <ul class="divide-y divide-gray-100">
              <li
                v-for="(p, i) in resumenMensual.general"
                :key="p.producto_id"
                class="flex items-center gap-3 px-4 py-3"
              >
                <span :class="['w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold flex-shrink-0',
                  i === 0 ? 'bg-yellow-100 text-yellow-700' :
                  i === 1 ? 'bg-gray-200 text-gray-600' :
                  i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-blue-50 text-blue-500']">
                  {{ i + 1 }}
                </span>
                <div class="flex-1 min-w-0">
                  <p class="text-sm font-medium text-gray-800 truncate">{{ p.nombre }}</p>
                  <p class="text-xs text-gray-400">{{ p.categoria }} · {{ p.total_unidades }} uds. vendidas</p>
                </div>
                <MoneyDisplay :amount="p.total_valor" class="text-sm font-semibold flex-shrink-0" />
              </li>
            </ul>
            <p v-if="!resumenMensual.general.length" class="text-center py-6 text-sm text-gray-400">
              Sin ventas registradas el mes anterior.
            </p>
          </div>

          <!-- Top 10 por tienda -->
          <div v-if="resumenMensual.por_tienda.length" class="rejilla">
            <p class="col-span-full text-sm font-semibold text-gray-700">Top 10 por tienda</p>
            <div
              v-for="t in resumenMensual.por_tienda"
              :key="t.tienda_id"
              class="bg-white rounded-xl shadow-sm overflow-hidden"
            >
              <div class="px-4 py-2.5 bg-gray-50 border-b border-gray-100">
                <p class="text-sm font-semibold text-gray-700">{{ t.tienda_nombre }}</p>
              </div>
              <ul class="divide-y divide-gray-100">
                <li
                  v-for="(p, i) in t.top"
                  :key="p.producto_id"
                  class="flex items-center gap-3 px-4 py-2.5"
                >
                  <span :class="['w-5 h-5 rounded-full flex items-center justify-center text-[10px] font-bold flex-shrink-0',
                    i === 0 ? 'bg-yellow-100 text-yellow-700' :
                    i === 1 ? 'bg-gray-200 text-gray-600' :
                    i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-blue-50 text-blue-500']">
                    {{ i + 1 }}
                  </span>
                  <div class="flex-1 min-w-0">
                    <p class="text-xs font-medium text-gray-800 truncate">{{ p.nombre }}</p>
                    <p class="text-[10px] text-gray-400">{{ p.categoria }} · {{ p.total_unidades }} uds.</p>
                  </div>
                  <MoneyDisplay :amount="p.total_valor" class="text-xs font-semibold flex-shrink-0" />
                </li>
              </ul>
            </div>
          </div>

        </template>
      </div>

    </template>
  </div>
</template>

<style scoped>
/* Hoja de una categoría: sube desde abajo en el celular; en el PC aparece al centro. */
.hoja-cat-enter-active,
.hoja-cat-leave-active { transition: opacity .2s ease; }
.hoja-cat-enter-active .hoja-cat-panel,
.hoja-cat-leave-active .hoja-cat-panel { transition: transform .25s cubic-bezier(.32, .72, 0, 1); }
.hoja-cat-enter-from,
.hoja-cat-leave-to { opacity: 0; }
.hoja-cat-enter-from .hoja-cat-panel,
.hoja-cat-leave-to .hoja-cat-panel { transform: translateY(100%); }
@media (min-width: 640px) {
  .hoja-cat-enter-from .hoja-cat-panel,
  .hoja-cat-leave-to .hoja-cat-panel { transform: translateY(16px) scale(.98); }
}
@media (prefers-reduced-motion: reduce) {
  .hoja-cat-enter-active .hoja-cat-panel,
  .hoja-cat-leave-active .hoja-cat-panel { transition: none; }
}
</style>
