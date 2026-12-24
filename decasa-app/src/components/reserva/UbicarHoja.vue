<script setup>
/**
 * Decir cuántas hay en cada apartado. Sirve para ubicar por primera vez y para
 * pasar de una sala a otra: se cambian los números y lo que no se ponga queda
 * "Sin apartado". No mueve stock.
 *
 * `grupos` = [{ id, total, secciones, etiqueta? }]; `tipo` dice si los ids son
 * de productos terminados o de filas de prefabricados.
 */
import { ref, watch } from 'vue'
import { XMarkIcon, MinusIcon, PlusIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { repartirProducto, repartirPrefabricado } from '@/api/reserva'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'
import { useToast } from '@/composables/useToast'

const props = defineProps({
  show:   { type: Boolean, default: false },
  nombre: { type: String, default: '' },
  tipo:   { type: String, default: 'producto' },   // 'producto' | 'prefabricado'
  grupos: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'guardado'])

const { secciones } = useSeccionesReserva()
const toast = useToast()
const valores   = ref({})    // { grupoId: { seccionId: n } }
const guardando = ref(false)
const error     = ref('')

watch(() => props.show, (v) => {
  if (!v) return
  error.value = ''
  valores.value = Object.fromEntries(props.grupos.map(g => [g.id,
    Object.fromEntries(secciones.value.map(s => [s.id,
      (g.secciones ?? []).find(d => d.seccion_id === s.id)?.cantidad ?? 0]))]))
})

const num    = (v) => Math.max(0, Math.trunc(Number(v) || 0))
const puestas = (g) => Object.values(valores.value[g.id] ?? {}).reduce((s, v) => s + num(v), 0)
const libres  = (g) => g.total - puestas(g)

function sumar(g, sid, n) {
  valores.value[g.id][sid] = Math.max(0, num(valores.value[g.id][sid]) + n)
}
// "Todas aquí": lo de este grupo entero a ese apartado.
function todas(g, sid) {
  for (const k of Object.keys(valores.value[g.id])) valores.value[g.id][k] = 0
  valores.value[g.id][sid] = g.total
}

async function guardar() {
  if (props.grupos.some(g => libres(g) < 0)) { error.value = 'Estás ubicando más de las que hay.'; return }
  guardando.value = true
  error.value = ''
  try {
    const enviar = props.tipo === 'producto' ? repartirProducto : repartirPrefabricado
    const resultado = {}
    for (const g of props.grupos) {
      const reparto = secciones.value.map(s => ({ seccion_id: s.id, cantidad: num(valores.value[g.id][s.id]) }))
      const { data } = await enviar(g.id, reparto.filter(r => r.cantidad > 0))
      resultado[g.id] = data.apartados
    }
    toast.success('Guardado.')
    emit('guardado', resultado)
    emit('close')
  } catch (e) {
    error.value = e.response?.data?.message || 'No se pudo guardar.'
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="show" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="emit('close')">
        <div class="absolute inset-0 bg-black/40" @click="emit('close')" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm max-h-[90vh] overflow-y-auto overscroll-contain p-5 space-y-4">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <h3 class="text-base font-bold text-gray-800">¿Dónde está?</h3>
              <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ nombre }}</p>
            </div>
            <button type="button" @click="emit('close')" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
          </div>

          <div v-for="g in grupos" :key="g.id" class="space-y-2">
            <p class="text-sm font-semibold text-gray-700">
              <template v-if="grupos.length > 1 || g.etiqueta">{{ g.etiqueta || 'Sin medida' }} · hay {{ g.total }}</template>
              <template v-else>Hay {{ g.total }} en total</template>
            </p>
            <div v-for="s in secciones" :key="s.id" class="flex items-center gap-2">
              <span class="flex-1 min-w-0 text-sm text-gray-700 line-clamp-2">{{ s.nombre }}</span>
              <button type="button" @click="todas(g, s.id)" class="flex-shrink-0 text-xs font-semibold text-blue-600 px-1">Todas</button>
              <div v-if="valores[g.id]" class="flex-shrink-0 flex items-center gap-1">
                <button type="button" @click="sumar(g, s.id, -1)" :disabled="!num(valores[g.id][s.id])"
                  class="w-9 h-9 flex items-center justify-center rounded-lg bg-gray-100 text-gray-700 disabled:opacity-40" :aria-label="'Una menos en ' + s.nombre">
                  <MinusIcon class="w-4 h-4" />
                </button>
                <input v-numero="'entero'" v-model.number="valores[g.id][s.id]" type="number" min="0" :aria-label="'Cuántas en ' + s.nombre"
                  class="w-14 text-center rounded-lg border border-gray-300 px-1 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
                <button type="button" @click="sumar(g, s.id, 1)" :disabled="libres(g) <= 0"
                  class="w-9 h-9 flex items-center justify-center rounded-lg bg-gray-100 text-gray-700 disabled:opacity-40" :aria-label="'Una más en ' + s.nombre">
                  <PlusIcon class="w-4 h-4" />
                </button>
              </div>
            </div>
            <p class="text-xs" :class="libres(g) < 0 ? 'text-red-600 font-semibold' : 'text-gray-500'">
              <template v-if="libres(g) < 0">Te pasaste por {{ -libres(g) }}.</template>
              <template v-else>Sin apartado: {{ libres(g) }}</template>
            </p>
          </div>

          <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
          <div class="flex gap-3">
            <button type="button" @click="emit('close')" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button type="button" @click="guardar" :disabled="guardando"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
              <IconoS v-if="guardando" class="w-4 h-4" />
              {{ guardando ? 'Guardando…' : 'Guardar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
