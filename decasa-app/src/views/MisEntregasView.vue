<script setup>
/** Qué productos van en esta entrega: los cargados en la ruta, o lo que falte. */
function nombresDeEntrega(item) {
  const items = item.orden?.items ?? []
  const nombre = i => i.producto?.nombre || i.nombre_custom
  const cargados = (item.lineas ?? []).filter(l => l.resultado !== 'devuelto').map(l => l.orden_item_id)
  const base = cargados.length
    ? items.filter(i => cargados.includes(i.id))
    : items.filter(i => (Number(i.cantidad_entregada) || 0) < i.cantidad)
  const lista = (base.length ? base : items).map(nombre).filter(Boolean).join(', ')
  return cargados.length && cargados.length < items.filter(i => !i.devuelto_en).length
    ? `${lista} (${cargados.length} de ${items.filter(i => !i.devuelto_en).length})`
    : lista
}
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { hoyBogota } from '@/utils/fechas'
import { useDespachoSocket } from '@/composables/useDespachoSocket'
import { useToast } from '@/composables/useToast'
import { misEntregas, historialMisEntregas, iniciarRuta as apiIniciarRuta } from '@/api/despacho'
import EntregaDetalleModal from '@/components/despacho/EntregaDetalleModal.vue'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import ComoLlegar from '@/components/despacho/ComoLlegar.vue'
import NotaConductor from '@/components/despacho/NotaConductor.vue'
import { useDespachoStore } from '@/stores/despacho'
import { textoPagada } from '@/utils/formasDePago'
import { getMiEfectivoDeEntregas } from '@/api/caja'
import { TruckIcon, BanknotesIcon, CheckCircleIcon, ClockIcon, MapPinIcon, ChevronRightIcon, ArrowLeftIcon, PlayIcon } from '@heroicons/vue/24/outline'

const socket = useDespachoSocket()
const toast  = useToast()

const tab        = ref('activas')
const entregas   = ref([])
const cargando   = ref(true)
const error      = ref('')
const itemActivo = ref(null)

// Ruta seleccionada para ver sus entregas (null = vista de tarjetas)
const rutaSeleccionada = ref(null)
const iniciando        = ref(false)

const historial        = ref([])
const loadingHistorial = ref(false)
const historialPage    = ref(1)
const historialHasMore = ref(true)

// Caja del conductor (apagada de fábrica, Gestión → Ajustes): el efectivo que
// lleva de sus entregas y que tiene que entregar en una tienda.
const miEfectivo = ref(null)
async function cargarMiEfectivo() {
  try {
    const { data } = await getMiEfectivoDeEntregas()
    miEfectivo.value = data?.activo ? data : null
  } catch {
    miEfectivo.value = null
  }
}

// Una nota puede llegar con la ruta ya en marcha. El aviso recarga el store
// (App.vue) y la lista se pone al día sola; también al volver a la app, porque
// en segundo plano el celular corta el tiempo real.
const despacho = useDespachoStore()
watch(() => despacho.misEntregasArr, aplicar)
function alVolver() {
  if (document.visibilityState === 'visible') despacho.cargarMisEntregas()
}

onMounted(async () => {
  document.addEventListener('visibilitychange', alVolver)
  cargarMiEfectivo()
  await cargar({ primeraVez: true })
  socket.conectar()
})

onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', alVolver)
  socket.desconectar()
})

async function cargar({ primeraVez = false } = {}) {
  cargando.value = true
  error.value = ''
  try {
    const { data } = await misEntregas()
    aplicar(data)

    // Con una sola ruta se entra directo, pero solo al abrir la pantalla: si
    // se hiciera después de cada entrega, al terminar una ruta lo metería solo
    // en la siguiente y parecería que lo que acaba de registrar no quedó.
    if (primeraVez && ! rutaSeleccionada.value && rutasOrdenadas.value.length === 1) {
      rutaSeleccionada.value = rutasOrdenadas.value[0].despacho_id
    }
  } catch (e) {
    error.value = e.response?.data?.message || 'Error al cargar las entregas'
  } finally {
    cargando.value = false
  }
}

function aplicar(data) {
    entregas.value = data

    // La ruta que se estaba viendo puede haber desaparecido: el servidor solo
    // manda las entregas pendientes, así que al registrar la última de la ruta
    // ya no vuelve ninguna suya. Quedarse dentro dejaba la pantalla mostrando
    // una ruta que ya no existe y el botón "Empezar ruta" reventaba al
    // preguntarle el estado. Se vuelve a la lista, que es donde el conductor
    // ve que esa ruta terminó y cuáles le quedan.
    if (rutaSeleccionada.value
        && ! rutasAgrupadas.value.some(g => g.despacho_id === rutaSeleccionada.value)) {
      rutaSeleccionada.value = null
    }
}

// Agrupar entregas por despacho
const rutasAgrupadas = computed(() => {
  const grupos = new Map()
  for (const item of entregas.value) {
    const key = item.despacho_id
    if (!grupos.has(key)) {
      grupos.set(key, { despacho_id: key, despacho: item.despacho, items: [] })
    }
    grupos.get(key).items.push(item)
  }
  return [...grupos.values()]
})

// En proceso (en_ruta) primero, luego pendientes (asignado) más recientes primero
const rutasEnProceso = computed(() =>
  rutasAgrupadas.value.filter(g => g.despacho?.estado === 'en_ruta')
)
const rutasPendientes = computed(() =>
  rutasAgrupadas.value
    .filter(g => g.despacho?.estado === 'asignado')
    .sort((a, b) => (b.despacho?.fecha_despacho ?? '').localeCompare(a.despacho?.fecha_despacho ?? ''))
)
const rutasOrdenadas = computed(() => [...rutasEnProceso.value, ...rutasPendientes.value])

// ¿Puede iniciar hoy?
// Con `grupo?`: la ruta que se está viendo puede haberse acabado de entregar y
// ya no existir. Sin esto, la pantalla entera se caía en blanco al registrar
// la última entrega de una ruta.
function puedeIniciar(grupo) {
  if (grupo?.despacho?.estado !== 'asignado') return false
  const fecha = grupo.despacho?.fecha_despacho
  if (!fecha) return true
  const hoy = hoyBogota()
  return String(fecha).slice(0, 10) <= hoy
}

async function iniciarRuta(grupo) {
  iniciando.value = true
  try {
    await apiIniciarRuta(grupo.despacho_id)
    // Actualizar estado local sin recargar todo
    if (grupo.despacho) grupo.despacho.estado = 'en_ruta'
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo iniciar la ruta')
  } finally {
    iniciando.value = false
  }
}

const itemsRutaActiva = computed(() =>
  rutaSeleccionada.value
    ? (rutasAgrupadas.value.find(g => g.despacho_id === rutaSeleccionada.value)?.items ?? [])
    : []
)

const infoRutaActiva = computed(() =>
  rutasAgrupadas.value.find(g => g.despacho_id === rutaSeleccionada.value)
)

function entrarRuta(grupo) {
  rutaSeleccionada.value = grupo.despacho_id
}

function volverARutas() {
  rutaSeleccionada.value = null
}

async function cargarHistorial(page = 1, append = false) {
  loadingHistorial.value = true
  try {
    const { data } = await historialMisEntregas({ page })
    const items = data.data ?? []
    historial.value = append ? [...historial.value, ...items] : items
    historialPage.value     = data.current_page
    historialHasMore.value  = data.current_page < data.last_page
  } catch {} finally {
    loadingHistorial.value = false
  }
}

async function switchTab(t) {
  tab.value = t
  if (t === 'historial' && historial.value.length === 0) {
    await cargarHistorial(1, false)
  }
  if (t === 'activas') rutaSeleccionada.value = null
}

async function cargarMas() {
  if (!historialHasMore.value || loadingHistorial.value) return
  await cargarHistorial(historialPage.value + 1, true)
}

function abrirDetalle(item) {
  if (infoRutaActiva.value?.despacho?.estado !== 'en_ruta') return
  itemActivo.value = item
}
function cerrarDetalle()    { itemActivo.value = null  }

async function trasEntregar() {
  await cargar()
  historial.value = []
  historialPage.value    = 1
  historialHasMore.value = true
}

function fmtFecha(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString('es-CO', {
    day: '2-digit', month: 'short', year: 'numeric',
    hour: '2-digit', minute: '2-digit',
  })
}

function fmtFechaRuta(f) {
  if (!f) return ''
  return new Date(String(f).slice(0, 10) + 'T12:00:00').toLocaleDateString('es-CO', {
    weekday: 'long', day: 'numeric', month: 'long',
  })
}

function totalRuta(items) {
  // Redondeado: los saldos vienen con centavos y al sumarlos se arrastraban
  // hasta la pantalla — "$1.234.567,5" en el total de una ruta.
  // En una entrega parcial el saldo no se cobra hoy (igual que la hoja de ruta).
  return Math.round(items.reduce((s, i) => s + (i.es_parcial ? 0 : parseFloat(i.orden?.saldo_pendiente) || 0), 0))
}

function pendientesRuta(items) {
  return items.filter(i => i.estado !== 'entregado').length
}
</script>

<template>
  <div class="p-4 max-w-2xl mx-auto space-y-4 pb-8">

    <!-- Header -->
    <div class="flex items-center gap-2">
      <!-- Botón atrás cuando estamos dentro de una ruta (y hay más de 1) -->
      <button
        v-if="rutaSeleccionada && rutasAgrupadas.length > 1"
        @click="volverARutas"
        class="p-1.5 -ml-1 text-blue-600"
      >
        <ArrowLeftIcon class="w-5 h-5" />
      </button>
      <TruckIcon v-else class="w-6 h-6 text-blue-600" />
      <h1 class="text-xl font-bold text-gray-900 flex-1">
        {{ rutaSeleccionada ? (infoRutaActiva?.despacho?.nombre_ruta || 'Mis Entregas') : 'Mis Entregas' }}
      </h1>
    </div>

    <!-- Efectivo de entregas por entregar en una tienda -->
    <div v-if="miEfectivo && Number(miEfectivo.saldo) >= 1 && !rutaSeleccionada"
      class="bg-white rounded-xl shadow-sm p-4 flex items-center gap-3">
      <BanknotesIcon class="w-6 h-6 text-green-600 shrink-0" />
      <div class="min-w-0">
        <p class="text-sm font-semibold text-gray-900">Llevas <MoneyDisplay :amount="Number(miEfectivo.saldo)" /> en efectivo</p>
        <p class="text-xs text-gray-500">De lo que cobraste en las entregas. Entrégalo en una tienda: allá lo reciben en la caja.</p>
      </div>
    </div>

    <!-- Tabs -->
    <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
      <button
        @click="switchTab('activas')"
        :class="['flex-1 py-1.5 text-sm font-medium rounded-lg transition-colors',
          tab === 'activas' ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']"
      >
        Activas
        <span v-if="entregas.length" class="ml-1 inline-flex items-center justify-center w-5 h-5 text-xs bg-blue-100 text-blue-700 rounded-full font-bold">{{ entregas.length }}</span>
      </button>
      <button
        @click="switchTab('historial')"
        :class="['flex-1 py-1.5 text-sm font-medium rounded-lg transition-colors',
          tab === 'historial' ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']"
      >
        Historial
      </button>
    </div>

    <!-- ── TAB ACTIVAS ──────────────────────────────────────────────────────── -->
    <template v-if="tab === 'activas'">
      <div v-if="cargando" class="text-center py-8 text-sm text-gray-400">Cargando entregas...</div>
      <div v-else-if="error" class="bg-red-50 rounded-xl px-4 py-3 text-sm text-red-600">{{ error }}</div>
      <EmptyState v-else-if="entregas.length === 0" message="No tienes entregas asignadas en este momento." />

      <!-- Vista de tarjetas de rutas (separadas por estado) -->
      <div v-else-if="!rutaSeleccionada" class="space-y-4">

        <!-- Sección En proceso -->
        <template v-if="rutasEnProceso.length">
          <div class="flex items-center gap-2">
            <span class="w-2.5 h-2.5 rounded-full bg-green-500 animate-pulse flex-shrink-0"></span>
            <p class="text-xs font-semibold text-gray-500 uppercase">En proceso</p>
          </div>
          <div class="space-y-3">
            <button
              v-for="grupo in rutasEnProceso"
              :key="grupo.despacho_id"
              @click="entrarRuta(grupo)"
              class="w-full text-left bg-white rounded-2xl shadow-sm border-2 border-green-400 overflow-hidden active:scale-[0.98] transition-transform"
            >
              <div class="bg-gradient-to-r from-green-600 to-green-500 px-4 py-3 text-white">
                <div class="flex items-center justify-between gap-2">
                  <div class="flex items-center gap-2 flex-1 min-w-0">
                    <TruckIcon class="w-5 h-5 flex-shrink-0" />
                    <p class="font-bold text-base truncate">{{ grupo.despacho?.nombre_ruta || 'Ruta de entregas' }}</p>
                  </div>
                  <span class="text-xs bg-white/20 text-white font-semibold px-2 py-0.5 rounded-full flex-shrink-0">En proceso</span>
                </div>
                <p class="text-xs text-green-100 mt-0.5 capitalize">{{ fmtFechaRuta(grupo.despacho?.fecha_despacho) }}</p>
              </div>
              <div class="px-4 py-3 flex items-center justify-between gap-4">
                <p class="text-sm font-semibold text-gray-800">{{ pendientesRuta(grupo.items) }} entrega(s) pendiente(s)</p>
                <div class="text-right flex-shrink-0">
                  <p class="text-xs text-gray-400">A cobrar</p>
                  <p class="text-base font-bold text-green-600"><MoneyDisplay :amount="totalRuta(grupo.items)" bold /></p>
                </div>
              </div>
            </button>
          </div>
        </template>

        <!-- Sección Pendientes -->
        <template v-if="rutasPendientes.length">
          <div class="flex items-center gap-2">
            <span class="w-2.5 h-2.5 rounded-full bg-amber-400 flex-shrink-0"></span>
            <p class="text-xs font-semibold text-gray-500 uppercase">Pendientes</p>
          </div>
          <div class="space-y-3">
            <div
              v-for="grupo in rutasPendientes"
              :key="grupo.despacho_id"
              class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden"
            >
              <!-- Header de la tarjeta (toca para entrar) -->
              <button
                @click="entrarRuta(grupo)"
                class="w-full text-left"
              >
                <div class="bg-gradient-to-r from-blue-600 to-blue-500 px-4 py-3 text-white">
                  <div class="flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2 flex-1 min-w-0">
                      <TruckIcon class="w-5 h-5 flex-shrink-0" />
                      <p class="font-bold text-base truncate">{{ grupo.despacho?.nombre_ruta || 'Ruta de entregas' }}</p>
                    </div>
                    <ChevronRightIcon class="w-5 h-5 text-blue-200 flex-shrink-0" />
                  </div>
                  <p class="text-xs text-blue-200 mt-0.5 capitalize">{{ fmtFechaRuta(grupo.despacho?.fecha_despacho) }}</p>
                </div>
                <div class="px-4 py-3 flex items-center justify-between gap-4">
                  <div class="space-y-0.5">
                    <p class="text-sm font-semibold text-gray-800">{{ pendientesRuta(grupo.items) }} entrega(s)</p>
                    <p v-if="grupo.despacho?.instrucciones" class="text-xs text-gray-400 truncate max-w-[200px]">📋 {{ grupo.despacho.instrucciones }}</p>
                  </div>
                  <div class="text-right flex-shrink-0">
                    <p class="text-xs text-gray-400">A cobrar</p>
                    <p class="text-base font-bold text-green-600"><MoneyDisplay :amount="totalRuta(grupo.items)" bold /></p>
                  </div>
                </div>
              </button>

              <!-- Botón Empezar ruta (solo si ya es el día) -->
              <div v-if="puedeIniciar(grupo)" class="px-4 pb-3">
                <button
                  @click="iniciarRuta(grupo)"
                  :disabled="iniciando"
                  class="w-full flex items-center justify-center gap-2 bg-green-600 text-white rounded-xl py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-50 transition-colors"
                >
                  <PlayIcon class="w-4 h-4" />
                  {{ iniciando ? 'Iniciando...' : 'Empezar ruta' }}
                </button>
              </div>
              <!-- Mensaje si aún no es el día -->
              <div v-else class="px-4 pb-3">
                <p class="text-center text-xs text-gray-400 bg-gray-50 rounded-xl py-2">
                  🗓 Disponible el {{ fmtFechaRuta(grupo.despacho?.fecha_despacho) }}
                </p>
              </div>
            </div>
          </div>
        </template>
      </div>

      <!-- Vista de entregas de la ruta seleccionada -->
      <div v-else>

        <!-- Contenedor principal: ruta + entregas agrupadas -->
        <div class="rounded-2xl overflow-hidden shadow-sm border"
          :class="infoRutaActiva?.despacho?.estado === 'en_ruta' ? 'border-green-400' : 'border-blue-200'"
        >

          <!-- Banner de la ruta -->
          <div class="p-4 text-white space-y-2"
            :class="infoRutaActiva?.despacho?.estado === 'en_ruta'
              ? 'bg-gradient-to-r from-green-600 to-green-500'
              : 'bg-gradient-to-r from-blue-600 to-blue-500'"
          >
            <div class="flex items-center justify-between gap-2">
              <p class="font-bold text-base">{{ infoRutaActiva?.despacho?.nombre_ruta || 'Ruta de entregas' }}</p>
              <span class="text-xs font-medium capitalize opacity-80">{{ fmtFechaRuta(infoRutaActiva?.despacho?.fecha_despacho) }}</span>
            </div>
            <div class="bg-white/15 rounded-lg px-3 py-2 flex items-center justify-between">
              <span class="text-xs opacity-80">Total a cobrar</span>
              <MoneyDisplay :amount="totalRuta(itemsRutaActiva)" bold />
            </div>
            <div v-if="infoRutaActiva?.despacho?.instrucciones" class="bg-white/15 rounded-lg px-3 py-2">
              <p class="text-xs opacity-70 font-semibold mb-0.5">Instrucciones</p>
              <p class="text-sm leading-snug">{{ infoRutaActiva.despacho.instrucciones }}</p>
            </div>
            <!-- Botón Empezar -->
            <button
              v-if="puedeIniciar(infoRutaActiva)"
              @click="iniciarRuta(infoRutaActiva)"
              :disabled="iniciando"
              class="w-full flex items-center justify-center gap-2 bg-white text-blue-700 rounded-xl py-2.5 text-sm font-bold hover:bg-blue-50 disabled:opacity-50 transition-colors"
            >
              <PlayIcon class="w-4 h-4" />
              {{ iniciando ? 'Iniciando...' : 'Empezar ruta' }}
            </button>
            <p v-else-if="infoRutaActiva?.despacho?.estado === 'en_ruta'" class="text-center text-xs text-green-100 font-semibold py-0.5">
              🟢 Ruta en proceso — toca una entrega para registrarla
            </p>
          </div>

          <!-- Aviso si la ruta aún no se ha iniciado -->
          <div v-if="infoRutaActiva?.despacho?.estado !== 'en_ruta'" class="bg-amber-50 px-4 py-2 border-b border-amber-100">
            <p class="text-xs text-amber-700 font-medium text-center">⚠️ Inicia la ruta para poder registrar entregas</p>
          </div>

          <!-- Tarjetas de entrega (dentro del mismo contenedor) -->
          <div class="bg-white divide-y divide-gray-100">
            <div
              v-for="(item, idx) in itemsRutaActiva"
              :key="item.id"
              @click="abrirDetalle(item)"
              class="p-4 transition-colors"
              :class="infoRutaActiva?.despacho?.estado === 'en_ruta'
                ? 'cursor-pointer active:bg-gray-50'
                : 'cursor-not-allowed'"
            >
              <!-- Sin iniciar la ruta se ve apagado lo que no se puede
                   registrar todavía, no los botones de cómo llegar, que sí
                   funcionan: mirar a dónde se va es lo que se hace antes de salir. -->
              <div class="flex items-start gap-3"
                :class="infoRutaActiva?.despacho?.estado === 'en_ruta' ? '' : 'opacity-60'">
                <div class="flex-shrink-0 w-9 h-9 rounded-full flex items-center justify-center text-sm font-bold"
                  :class="item.estado === 'entregado'
                    ? 'bg-green-100 text-green-700'
                    : 'bg-blue-100 text-blue-700'"
                >
                  {{ item.posicion ?? idx + 1 }}
                </div>
                <div class="flex-1 min-w-0">
                  <div class="flex items-center justify-between gap-2 min-w-0">
                    <p class="font-semibold text-gray-900 truncate flex-1 min-w-0">{{ item.orden?.cliente?.nombre }}</p>
                    <BadgeEstado :estado="item.estado" class="flex-shrink-0" />
                  </div>
                  <p class="text-xs text-gray-500 mt-0.5">{{ item.orden?.cliente?.telefono }}</p>
                  <!-- La dirección completa, en hasta dos líneas: es lo que
                       el conductor necesita leer, no algo para cortar. -->
                  <div class="flex items-start gap-1 text-sm text-gray-700 mt-1 min-w-0">
                    <MapPinIcon class="w-4 h-4 flex-shrink-0 text-blue-500 mt-0.5" />
                    <span class="line-clamp-2">
                      {{ item.orden?.direccion_envio || item.orden?.cliente?.direccion || 'Sin dirección' }}<span
                        v-if="item.orden?.direccion_envio && item.orden?.ciudad_envio" class="text-gray-500">, {{ item.orden.ciudad_envio }}</span>
                    </span>
                  </div>
                  <p v-if="item.orden?.items?.length" class="text-xs text-gray-400 mt-1 truncate">
                    {{ nombresDeEntrega(item) }}
                  </p>
                  <div class="flex items-center gap-3 mt-2 text-sm">
                    <span class="text-gray-600"><MoneyDisplay :amount="item.orden?.valor_total" /></span>
                    <span v-if="item.orden?.saldo_pendiente > 0 && item.es_parcial" class="text-gray-500 text-xs">
                      Debe <MoneyDisplay :amount="item.orden.saldo_pendiente" /> · se cobra en la última entrega
                    </span>
                    <span v-else-if="item.orden?.saldo_pendiente > 0" class="text-orange-600 text-xs font-medium">
                      Cobra: <MoneyDisplay :amount="item.orden?.saldo_pendiente" />
                    </span>
                    <span v-else class="text-green-600 text-xs font-semibold">{{ textoPagada(item.orden?.formas_pago) }}</span>
                  </div>
                </div>
              </div>
              <!-- Fuera del bloque que se apaga sin iniciar la ruta: la nota
                   ("llega a las 11") sirve antes de salir. -->
              <NotaConductor class="mt-3" :nota="item.nota" />
              <!-- Cómo llegar, a todo lo ancho de la tarjeta. `.stop` para
                   que tocarlos abra el mapa y no la entrega. -->
              <ComoLlegar v-if="item.estado !== 'entregado'" :orden="item.orden" class="mt-3" @click.stop />
            </div>
          </div>

        </div>
      </div>
    </template>

    <!-- ── TAB HISTORIAL ───────────────────────────────────────────────────── -->
    <template v-if="tab === 'historial'">
      <AppSpinner v-if="loadingHistorial && historial.length === 0" />
      <EmptyState v-else-if="!loadingHistorial && historial.length === 0" message="Todavía no tienes entregas completadas." />

      <div v-else class="space-y-3">
        <div
          v-for="item in historial"
          :key="item.id"
          @click="abrirDetalle(item)"
          class="bg-white rounded-xl p-4 shadow-sm border border-gray-100 active:scale-[0.98] transition-transform cursor-pointer"
        >
          <div class="flex items-start gap-3">
            <div class="flex-shrink-0 w-9 h-9 rounded-full bg-green-100 text-green-700 flex items-center justify-center">
              <CheckCircleIcon class="w-5 h-5" />
            </div>
            <div class="flex-1 min-w-0">
              <div class="flex items-center justify-between gap-2">
                <p class="font-semibold text-gray-900 truncate">{{ item.orden?.cliente?.nombre }}</p>
                <span class="text-xs font-semibold text-green-600 flex-shrink-0">Entregado</span>
              </div>
              <p class="text-xs text-gray-500 mt-0.5">{{ item.orden?.cliente?.telefono }}</p>
              <p class="text-xs text-gray-500 flex items-center gap-1 truncate">
                <MapPinIcon class="w-3.5 h-3.5 flex-shrink-0" />
                {{ item.orden?.direccion_envio || item.orden?.cliente?.direccion }}
              </p>
              <p v-if="item.orden?.items?.length" class="text-xs text-gray-400 mt-1 truncate">
                {{ nombresDeEntrega(item) }}
              </p>
              <div class="flex items-center justify-between mt-2">
                <span class="text-sm text-gray-600"><MoneyDisplay :amount="item.orden?.valor_total" /></span>
                <span class="text-xs text-gray-400 flex items-center gap-1">
                  <ClockIcon class="w-3.5 h-3.5" />
                  {{ fmtFecha(item.entregado_at) }}
                </span>
              </div>
            </div>
          </div>
        </div>

        <div class="text-center py-2">
          <button
            v-if="historialHasMore"
            @click="cargarMas"
            :disabled="loadingHistorial"
            class="text-sm text-blue-600 font-medium px-4 py-2 rounded-lg border border-blue-200 hover:bg-blue-50 disabled:opacity-50 transition-colors"
          >
            {{ loadingHistorial ? 'Cargando...' : 'Cargar más' }}
          </button>
          <p v-else class="text-xs text-gray-400">No hay más entregas.</p>
        </div>
      </div>
    </template>

    <!-- Modal detalle -->
    <EntregaDetalleModal
      v-if="itemActivo"
      :despacho-item-id="itemActivo.id"
      @cerrar="cerrarDetalle"
      @entregado="trasEntregar"
    />
  </div>
</template>
