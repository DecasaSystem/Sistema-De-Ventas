<script setup>
/**
 * La orden de producción de una pieza (OP-N, 2026-12-22): qué se fabrica, para quién, la receta,
 * los pasos con quién los hizo, lo que se gastó y, a quien maneja Costos, el costo real contra el
 * estimado. "Imprimir" baja la hoja en PDF (sin plata) para que vaya con la pieza en el taller.
 */
import { ref, onMounted } from 'vue'
import { XMarkIcon, PrinterIcon, ClipboardDocumentCheckIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import ConsumoRealHoja from './ConsumoRealHoja.vue'
import { useToast } from '@/composables/useToast'
import { getOrdenProduccion, pdfOrdenProduccion } from '@/api/produccion'
import { pesos, cantidad, fechaCorta } from '@/components/compras/comprasUtil'

const props = defineProps({
  produccionId: { type: Number, required: true },
})
const emit = defineEmits(['cerrar', 'cambio'])
const toast = useToast()

const op         = ref(null)
const cargando   = ref(true)
const error      = ref('')
const imprimiendo = ref(false)
const consumo    = ref(false)

const ESTADO_PASO = { pendiente: 'Sin empezar', en_proceso: 'En proceso', completado: 'Hecho' }

async function cargar() {
  try {
    const { data } = await getOrdenProduccion(props.produccionId)
    op.value = data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudo abrir la orden de producción.'
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

async function imprimir() {
  imprimiendo.value = true
  try {
    const res = await pdfOrdenProduccion(props.produccionId)
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
    const a = document.createElement('a')
    a.href = url
    a.download = `${op.value.referencia}.pdf`
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 30000)
  } catch {
    toast.error('No se pudo bajar la hoja.')
  } finally {
    imprimiendo.value = false
  }
}

function guardado(data) {
  op.value = data
  consumo.value = false
  emit('cambio')
}

function variacion(pct) {
  if (pct === null || pct === undefined) return ''
  return `${pct > 0 ? '+' : ''}${String(pct).replace('.', ',')} %`
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[94vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100 shrink-0">
          <div class="min-w-0">
            <h3 class="font-bold text-gray-900 truncate">Orden de producción {{ op?.referencia ?? '' }}</h3>
            <p v-if="op" class="text-xs text-gray-500 truncate">{{ op.para }}<template v-if="op.cliente"> · {{ op.cliente }}</template></p>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <AppSpinner v-if="cargando" />
        <p v-else-if="error" class="p-6 text-center text-sm text-red-600">{{ error }}</p>

        <div v-else class="overflow-y-auto p-4 space-y-4">
          <!-- Qué y para cuándo -->
          <div class="rounded-xl border border-gray-200 p-3 space-y-1">
            <p class="text-base font-bold text-gray-900">{{ op.producto }} × {{ cantidad(op.cantidad) }}</p>
            <p v-if="op.detalle" class="text-sm text-gray-600">{{ op.detalle }}</p>
            <p class="text-xs text-gray-500">
              <template v-if="op.fecha_inicio">Empezó {{ fechaCorta(op.fecha_inicio) }}</template>
              <template v-if="op.fecha_compromiso"> · Para el <strong class="text-gray-700">{{ fechaCorta(op.fecha_compromiso) }}</strong></template>
              <template v-if="op.responsable"> · {{ op.responsable }}</template>
            </p>
            <p class="text-xs text-gray-500">{{ op.receta ? `Receta: ${op.receta.nombre}` : 'Sin receta en Costos' }}</p>
          </div>

          <!-- Costo (solo Costos) -->
          <div v-if="op.costos && (op.costos.estimado || op.costos.real)" class="rounded-xl border border-gray-200 p-3">
            <div class="flex items-baseline justify-between gap-3">
              <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Costo</p>
              <span v-if="op.costos.variacion_pct !== null && op.costos.variacion_pct !== undefined"
                :class="['rounded-full px-2 py-0.5 text-xs font-semibold',
                  op.costos.variacion_pct > op.costos.alerta_pct ? 'bg-red-100 text-red-700'
                  : op.costos.variacion_pct > 0 ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-700']">
                {{ variacion(op.costos.variacion_pct) }}
              </span>
            </div>
            <div class="mt-2 grid grid-cols-2 gap-3">
              <div>
                <p class="text-xs text-gray-500">Estimado</p>
                <p class="text-sm font-bold text-gray-800">{{ op.costos.estimado ? pesos(op.costos.estimado) : '—' }}</p>
              </div>
              <div>
                <p class="text-xs text-gray-500">Real</p>
                <p class="text-sm font-bold text-gray-800">{{ op.costos.real !== null ? pesos(op.costos.real) : 'Falta decir qué se gastó' }}</p>
              </div>
            </div>
            <p v-if="op.costos.real !== null" class="mt-1 text-xs text-gray-500">
              Materiales {{ pesos(op.costos.materiales) }} · Mano de obra {{ pesos(op.costos.mano_obra) }}<template v-if="op.costos.indirectos"> · Indirectos {{ pesos(op.costos.indirectos) }}</template>
            </p>
          </div>

          <!-- Materiales -->
          <div>
            <div class="flex items-center justify-between mb-1.5">
              <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">
                Materiales {{ op.consumo_confirmado ? '· lo que se gastó' : '· según la receta' }}
              </p>
              <span v-if="op.consumo_confirmado" class="flex items-center gap-1 text-xs font-semibold text-green-700"><CheckCircleIcon class="w-4 h-4" /> Anotado</span>
            </div>
            <ul v-if="(op.consumo_confirmado ? op.consumo : op.planeado).length" class="divide-y divide-gray-100 rounded-xl border border-gray-200">
              <li v-for="(l, i) in (op.consumo_confirmado ? op.consumo : op.planeado)" :key="i" class="flex items-center justify-between gap-3 px-3 py-2">
                <p class="min-w-0 text-sm text-gray-800 line-clamp-2">{{ l.descripcion }}</p>
                <p class="shrink-0 text-sm text-gray-700">
                  {{ cantidad(l.cantidad) }} {{ l.unidad }}
                  <span v-if="op.consumo_confirmado && Math.abs(l.cantidad - l.cantidad_receta) > 0.0001" class="block text-right text-xs text-gray-400">receta {{ cantidad(l.cantidad_receta) }}</span>
                </p>
              </li>
            </ul>
            <p v-else class="text-sm text-gray-400">Esta pieza no tiene receta con materiales.</p>
          </div>

          <!-- Pasos -->
          <div v-if="op.pasos.length">
            <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1.5">Pasos</p>
            <ol class="divide-y divide-gray-100 rounded-xl border border-gray-200">
              <li v-for="(s, i) in op.pasos" :key="i" class="flex items-center justify-between gap-3 px-3 py-2">
                <div class="min-w-0">
                  <p class="text-sm text-gray-800">{{ s.nombre }}</p>
                  <p v-if="s.quien" class="text-xs text-gray-500 truncate">{{ s.quien }}</p>
                </div>
                <span :class="['shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold',
                  s.estado === 'completado' ? 'bg-green-100 text-green-700' : s.estado === 'en_proceso' ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-600']">
                  {{ ESTADO_PASO[s.estado] ?? s.estado }}<template v-if="s.completado"> · {{ fechaCorta(s.completado) }}</template>
                </span>
              </li>
            </ol>
          </div>
        </div>

        <div v-if="op" class="flex gap-2 px-4 py-3 border-t border-gray-100 shrink-0">
          <button @click="imprimir" :disabled="imprimiendo"
            class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5 disabled:opacity-50">
            <IconoS v-if="imprimiendo" class="w-4 h-4" /><PrinterIcon v-else class="w-4 h-4" /> Imprimir
          </button>
          <button v-if="op.puede_confirmar" @click="consumo = true"
            class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5">
            <ClipboardDocumentCheckIcon class="w-4 h-4" /> {{ op.consumo_confirmado ? 'Corregir lo gastado' : '¿Qué se gastó?' }}
          </button>
        </div>
      </div>
    </div>

    <ConsumoRealHoja v-if="consumo" :produccion-id="produccionId" @cerrar="consumo = false" @guardado="guardado" />
  </Teleport>
</template>
