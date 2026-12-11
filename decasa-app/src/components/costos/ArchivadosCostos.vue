<script setup>
/**
 * Lo archivado de Costos (usuario, 2026-12-04, mejora 13): borrar una receta o un material
 * ya no lo borra, lo archiva. Aquí se ven y se devuelven.
 * `tipo` = 'fichas' | 'materiales'.
 */
import { ref, onMounted } from 'vue'
import { ArrowUturnLeftIcon } from '@heroicons/vue/24/outline'
import { getFichasArchivadas, restaurarFicha } from '@/api/fichas'
import { getMaterialesArchivados, restaurarMaterial } from '@/api/materiales'
import { useToast } from '@/composables/useToast'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import PanelCostos from './PanelCostos.vue'
import { useCostos } from './useCostos'

const props = defineProps({ tipo: { type: String, default: 'fichas' } })
const emit = defineEmits(['cerrar', 'devuelto'])

const toast = useToast()
const { formatPeso } = useCostos()
const lista = ref([])
const cargando = ref(true)
const devolviendo = ref(null)

async function cargar() {
  cargando.value = true
  try {
    const { data } = props.tipo === 'fichas' ? await getFichasArchivadas() : await getMaterialesArchivados()
    lista.value = props.tipo === 'fichas' ? (data.fichas ?? data) : (data.data ?? data)
  } catch {
    toast.error('No se pudo cargar lo archivado.')
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

async function devolver(x) {
  devolviendo.value = x.id
  try {
    const { data } = props.tipo === 'fichas' ? await restaurarFicha(x.id) : await restaurarMaterial(x.id)
    lista.value = lista.value.filter(y => y.id !== x.id)
    toast.success(props.tipo === 'fichas'
      ? (data?.sin_producto ? 'Receta devuelta, sin producto: ese producto ya tiene otra receta' : 'Receta devuelta')
      : 'Material devuelto')
    emit('devuelto', x.id)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo devolver.')
  } finally {
    devolviendo.value = null
  }
}

const fecha = (iso) => iso ? new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' }) : ''
</script>

<template>
  <PanelCostos @cerrar="emit('cerrar')">
    <template #titulo>
      <p class="text-sm font-semibold text-gray-800">{{ tipo === 'fichas' ? 'Recetas archivadas' : 'Materiales archivados' }}</p>
      <p class="text-xs text-gray-400">No cuentan en costos ni en el cotizador hasta que se devuelvan</p>
    </template>

    <AppSpinner v-if="cargando" />
    <p v-else-if="!lista.length" class="text-center py-12 text-sm text-gray-400">No hay nada archivado.</p>
    <ul v-else class="divide-y divide-gray-100">
      <li v-for="x in lista" :key="x.id" class="flex items-center gap-3 px-4 py-3">
        <div class="flex-1 min-w-0">
          <p class="text-sm font-medium text-gray-800 truncate">{{ x.nombre }}</p>
          <p class="text-xs text-gray-500 truncate">
            <template v-if="tipo === 'fichas'">{{ x.categoria?.toLowerCase() }} · {{ formatPeso(x.costo_total) }}</template>
            <template v-else>{{ formatPeso(x.precio_unitario) }} por {{ x.unidad || 'und' }}</template>
            <template v-if="x.archivada_at || x.archivado_at"> · archivado el {{ fecha(x.archivada_at || x.archivado_at) }}</template>
          </p>
        </div>
        <button @click="devolver(x)" :disabled="devolviendo === x.id"
          class="flex items-center gap-1 px-3 py-1.5 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50">
          <IconoS v-if="devolviendo === x.id" class="w-3.5 h-3.5" />
          <ArrowUturnLeftIcon v-else class="w-3.5 h-3.5" />Devolver
        </button>
      </li>
    </ul>
  </PanelCostos>
</template>
