<script setup>
/**
 * Cómo cumple cada proveedor en los últimos 12 meses (ciclo de compras, 2026-12-22): si entrega a
 * tiempo, cuánto se aleja la factura de lo pactado y cuánto ha subido su precio.
 */
import { ref, onMounted } from 'vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { getEvaluacion } from '@/api/compras'
import { pesos } from './comprasUtil'

const emit = defineEmits(['cerrar'])
const toast = useToast()
const filas = ref([])
const cargando = ref(true)

onMounted(async () => {
  try {
    filas.value = (await getEvaluacion()).data
  } catch {
    toast.error('No se pudo cargar la evaluación')
  } finally {
    cargando.value = false
  }
})

function tonoATiempo(p) {
  if (p === null) return 'text-gray-400'
  return p >= 90 ? 'text-green-700' : p >= 70 ? 'text-amber-700' : 'text-red-600'
}
function pct(v) {
  if (v === null || v === undefined) return '—'
  return (v > 0 ? '+' : '') + String(v).replace('.', ',') + ' %'
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[90vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-2 px-4 py-3 border-b border-gray-100 shrink-0">
          <div>
            <h3 class="font-bold text-gray-900">Cómo cumplen los proveedores</h3>
            <p class="text-xs text-gray-500">Órdenes de compra de los últimos 12 meses</p>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div v-if="cargando" class="py-16 flex justify-center"><IconoS class="w-8 h-8 text-blue-500" /></div>
        <div v-else class="overflow-y-auto p-4 space-y-2.5">
          <p v-if="!filas.length" class="text-sm text-gray-400 text-center py-8">Todavía no hay órdenes de compra para evaluar.</p>
          <div v-for="p in filas" :key="p.proveedor" class="bg-white rounded-xl border border-gray-200 p-3">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="text-sm font-semibold text-gray-900 truncate">{{ p.proveedor }}</p>
                <p class="text-xs text-gray-500">{{ p.ordenes }} {{ p.ordenes === 1 ? 'orden' : 'órdenes' }} · {{ pesos(p.comprado) }}<template v-if="p.abiertas"> · {{ p.abiertas }} {{ p.abiertas === 1 ? 'abierta' : 'abiertas' }}</template></p>
              </div>
              <div class="text-right shrink-0">
                <p :class="['text-lg font-bold tabular-nums', tonoATiempo(p.pct_a_tiempo)]">{{ p.pct_a_tiempo === null ? '—' : p.pct_a_tiempo + ' %' }}</p>
                <p class="text-[11px] text-gray-500">a tiempo</p>
              </div>
            </div>
            <div class="mt-2 grid grid-cols-3 gap-2 text-center">
              <div class="rounded-lg bg-gray-50 py-1.5">
                <p class="text-[11px] text-gray-500">Tarde</p>
                <p class="text-xs font-semibold text-gray-800">{{ p.tarde ? `${p.tarde} · ${String(p.dias_tarde_prom).replace('.', ',')} días` : '0' }}</p>
              </div>
              <div class="rounded-lg bg-gray-50 py-1.5">
                <p class="text-[11px] text-gray-500">Factura vs. orden</p>
                <p :class="['text-xs font-semibold', p.dif_precio_prom > 0.5 ? 'text-red-600' : 'text-gray-800']">{{ pct(p.dif_precio_prom) }}</p>
              </div>
              <div class="rounded-lg bg-gray-50 py-1.5">
                <p class="text-[11px] text-gray-500">Subió su precio</p>
                <p :class="['text-xs font-semibold', p.variacion_precio > 0 ? 'text-red-600' : 'text-gray-800']">{{ pct(p.variacion_precio) }}</p>
              </div>
            </div>
          </div>
          <p class="text-[11px] text-gray-400">
            "A tiempo": llegó completa a más tardar en la fecha pactada; las abiertas que ya se pasaron cuentan como tarde.
            "Subió su precio": de la primera a la última factura de cada material, en promedio.
          </p>
        </div>
      </div>
    </div>
  </Teleport>
</template>
