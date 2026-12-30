<script setup>
import Buscador from '@/components/common/Buscador.vue'
import AvisoFiltrosBusqueda from '@/components/common/AvisoFiltrosBusqueda.vue'
import { useBusquedaAmpliada } from '@/composables/useBusquedaAmpliada'
import { useCargarAlFinal } from '@/composables/useCargarAlFinal'
import IconoS from '@/components/common/IconoS.vue'
import { ref, onMounted, computed } from 'vue'
import { diaSinHora } from '@/utils/fechas'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useRouter } from 'vue-router'
import { getCotizaciones } from '@/api/cotizaciones'
import {
  DocumentTextIcon, PlusIcon, ClockIcon, CheckCircleIcon,
  XCircleIcon, PaperAirplaneIcon,
} from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'

const router = useRouter()

const cotizaciones = ref([])
const loading      = ref(true)
const loadingMore  = ref(false)
const hasMore      = ref(false)
const currentPage  = ref(1)
const activasCount = ref(0)
const sentinel     = ref(null)
const tab          = ref('activas')   // activas | convertidas | perdidas | todas
const search       = ref('')
useFiltrosRecordados('cotizaciones', { tab, search })

const TABS = [
  { value: 'activas',      label: 'Activas',     estados: 'abierta,enviada' },
  { value: 'convertidas',  label: 'Convertidas', estados: 'convertida' },
  { value: 'perdidas',     label: 'Perdidas',    estados: 'perdida' },
  { value: 'todas',        label: 'Todas',       estados: 'abierta,enviada,convertida,perdida' },
]
const estadosDe = (t) => TABS.find(x => x.value === t)?.estados ?? TABS[0].estados

// Si no está en la pestaña que se mira, se busca en todas.
const filtrosPuestos = computed(() => (tab.value === 'todas' ? [] : [TABS.find(t => t.value === tab.value)?.label ?? 'Activas']))
const { ampliada, pedir } = useBusquedaAmpliada(search, filtrosPuestos)

let pedidoLista = 0   // al escribir rápido, la respuesta vieja se bota
/**
 * Las pestañas y la búsqueda van al servidor. Antes se pedía una sola página y
 * se filtraba aquí: solo existían las 20 cotizaciones más recientes, y una más
 * vieja no salía ni buscándola (2026-12-30).
 */
async function cargar(page = 1) {
  const mio = page > 1 ? pedidoLista : ++pedidoLista
  if (page > 1) loadingMore.value = true
  // Con lista a la vista se recarga por debajo: escribiendo parpadearía.
  else { loading.value = !cotizaciones.value.length; loadingMore.value = false }
  try {
    const { data } = await pedir(
      (sinFiltros) => getCotizaciones({
        page, cotizacion_estado: estadosDe(sinFiltros ? 'todas' : tab.value),
        ...(search.value.trim() ? { search: search.value.trim() } : {}),
      }),
      { sigue: page > 1, vigente: () => mio === pedidoLista },
    )
    if (mio !== pedidoLista) return
    const lista = data.data ?? []
    cotizaciones.value = page > 1 ? [...cotizaciones.value, ...lista] : lista
    currentPage.value  = data.current_page
    hasMore.value      = data.current_page < data.last_page
    if (data.activas != null) activasCount.value = data.activas
  } catch {
    if (mio !== pedidoLista) return
    hasMore.value = false   // el marcador sigue a la vista: pediría sin fin
    if (page === 1) cotizaciones.value = []
  } finally {
    if (mio === pedidoLista) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

function escogerTab(t) {
  tab.value = t
  cotizaciones.value = []
  cargar()
}

useCargarAlFinal(sentinel, {
  hayMas:    () => hasMore.value && !loading.value,
  cargando:  () => loadingMore.value || loading.value,
  cargarMas: () => cargar(currentPage.value + 1),
})

// Una convertida ya es una orden: se abre allá.
function abrir(c) {
  router.push({ name: c.cotizacion_estado === 'convertida' ? 'orden-detalle' : 'cotizacion-detalle', params: { id: c.id } })
}

function formatMoney(val) {
  return new Intl.NumberFormat('es-CO', {
    style: 'currency', currency: 'COP', maximumFractionDigits: 0,
  }).format(val ?? 0)
}

function formatFecha(str) {
  if (!str) return '—'
  return new Date(str).toLocaleDateString('es-CO', { day: '2-digit', month: 'short' })
}

function badgeEstado(c) {
  if (c.cotizacion_estado === 'convertida') return { label: 'Convertida', cls: 'bg-emerald-100 text-emerald-700', icon: CheckCircleIcon }
  if (c.cotizacion_estado === 'perdida')    return { label: 'Perdida',    cls: 'bg-gray-100 text-gray-600',       icon: XCircleIcon }
  if (c.esta_vencida)                        return { label: 'Vencida',    cls: 'bg-red-100 text-red-700',         icon: ClockIcon }
  if (c.cotizacion_estado === 'enviada')     return { label: 'Enviada',    cls: 'bg-blue-100 text-blue-700',       icon: PaperAirplaneIcon }
  return { label: 'Abierta', cls: 'bg-violet-100 text-violet-700', icon: DocumentTextIcon }
}

onMounted(() => cargar())
</script>

<template>
  <div class="p-4 pantalla space-y-3 pb-8">

    <!-- Header -->
    <div class="flex items-center gap-2">
      <BotonAtras />
      <DocumentTextIcon class="w-6 h-6 text-violet-600" />
      <h2 class="text-lg font-bold text-gray-800 flex-1">Cotizaciones</h2>
      <span v-if="activasCount" class="text-xs bg-violet-100 text-violet-700 font-bold px-2 py-0.5 rounded-full">
        {{ activasCount }}
      </span>
    </div>

    <p class="text-xs text-gray-500">
      Propuestas de precio para clientes que todavía no compran. No reservan inventario.
    </p>

    <!-- Nueva -->
    <button
      @click="router.push({ name: 'nueva-orden', query: { modo: 'cotizacion' } })"
      class="w-full py-2.5 bg-violet-600 hover:bg-violet-700 text-white rounded-xl font-semibold text-sm flex items-center justify-center gap-1.5 transition-colors"
    >
      <PlusIcon class="w-4 h-4" />
      Nueva cotización
    </button>

    <!-- Buscador -->
    <Buscador
      v-model="search"
      placeholder="Buscar por cliente o COT-..."
      fuente="cotizaciones" :sin-resultados="!loading && !cotizaciones.length" @buscar="cargar()"
    />

    <!-- Tabs -->
    <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
      <button
        v-for="t in TABS"
        :key="t.value"
        @click="escogerTab(t.value)"
        :class="['flex-1 py-1.5 text-[13px] font-medium rounded-lg transition-colors whitespace-nowrap',
          tab === t.value ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']"
      >{{ t.label }}</button>
    </div>

    <AvisoFiltrosBusqueda
      :busqueda="search" :puestos="filtrosPuestos" :ampliada="ampliada" :hay="!loading && !!cotizaciones.length"
      donde="todas las cotizaciones" @quitar="escogerTab('todas')"
    />

    <!-- Lista -->
    <AppSpinner v-if="loading" />

    <EmptyState
      v-else-if="!cotizaciones.length"
      :message="search.trim() ? 'No se encontraron cotizaciones.' : tab === 'activas'
        ? 'Sin cotizaciones activas. Cuando un cliente pregunte cuánto le sale algo, crea una y envíale el PDF.'
        : 'No hay cotizaciones en esta pestaña.'"
    />

    <ul v-else class="rejilla">
      <li
        v-for="c in cotizaciones"
        :key="c.id"
        @click="abrir(c)"
        class="bg-white rounded-xl shadow-sm p-4 cursor-pointer hover:shadow transition-shadow"
      >
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0 flex-1">
            <p class="font-semibold text-gray-800 text-sm truncate">
              {{ c.contacto_display }}
            </p>
            <p class="text-xs text-gray-400 mt-0.5">
              {{ c.cotizacion_ref }} · {{ c.tienda?.nombre }} · {{ formatFecha(c.created_at) }}
            </p>
          </div>
          <span
            :class="['text-xs font-semibold px-2 py-0.5 rounded-full whitespace-nowrap', badgeEstado(c).cls]"
          >{{ badgeEstado(c).label }}</span>
        </div>

        <div class="flex items-center justify-between mt-2 pt-2 border-t border-gray-100">
          <span class="text-xs text-gray-500">{{ c.items_count ?? 0 }} ítem(s)</span>
          <span class="font-bold text-violet-700 text-sm">{{ formatMoney(c.valor_total) }}</span>
        </div>

        <p
          v-if="c.esta_vencida && !['convertida', 'perdida'].includes(c.cotizacion_estado)"
          class="text-xs text-red-600 mt-1.5"
        >
          Venció el {{ formatFecha(diaSinHora(c.cotizacion_valida_hasta)) }} — revisa precios antes de convertirla.
        </p>
      </li>
    </ul>

    <div ref="sentinel" class="py-2 flex justify-center">
      <IconoS v-if="loadingMore" class="w-6 h-6 text-violet-500" />
    </div>
  </div>
</template>
