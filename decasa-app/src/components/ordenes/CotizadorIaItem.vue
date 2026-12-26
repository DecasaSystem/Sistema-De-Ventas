<script setup>
/**
 * "Calcular precio con IA" de un producto que se fabrica o se restaura: el
 * mismo cotizador de Nueva orden (POST /calcular-precio-item) para cuando el
 * producto se agrega o se cambia en una orden que ya existe. Solo propone: el
 * precio lo pone quien toca "Usar".
 *
 * `armar()` devuelve lo que se manda, con lo que haya escrito en ese momento.
 */
import { ref, computed } from 'vue'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import InputPesos from '@/components/common/InputPesos.vue'
import IconoS from '@/components/common/IconoS.vue'
import { SparklesIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  armar:        { type: Function, required: true },
  restauracion: { type: Boolean, default: false },
})
const emit  = defineEmits(['usar'])
const toast = useToast()

const abierto    = ref(false)
const referencia = ref('')
const calculando = ref(false)
const calc       = ref(null)

// El costo y el desglose solo le llegan a quien tiene Costos o es supervisor (lo
// decide el servidor): a los demás, solo el precio de venta.
const veCosto     = computed(() => calc.value?.precio_fabricacion != null)
const ofreceCosto = computed(() => veCosto.value && !calc.value.costo_es_del_cambio)

const plata = (v) => '$' + Math.round(Number(v) || 0).toLocaleString('es-CO')

async function calcular() {
  calculando.value = true
  calc.value = null
  try {
    const cuerpo = props.armar()
    if (!props.restauracion) cuerpo.precio_referencia = Number(referencia.value) || null
    const { data } = await api.post('/calcular-precio-item', cuerpo)
    calc.value = data
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo calcular el precio. Intenta de nuevo.')
  } finally {
    calculando.value = false
  }
}
function usar(precio) {
  emit('usar', precio)
  abierto.value = false
}
</script>

<template>
  <div>
    <button type="button" @click="abierto = !abierto"
      class="flex items-center gap-1.5 text-xs font-medium text-purple-600 hover:text-purple-800 transition-colors">
      <SparklesIcon class="w-3.5 h-3.5" />
      {{ abierto ? 'Ocultar cotizador' : 'Calcular precio con IA' }}
    </button>

    <div v-if="abierto" class="mt-2 rounded-xl p-3 space-y-3 border border-gray-200 bg-white">
      <p class="text-xs text-gray-500">
        {{ restauracion
          ? 'La IA estima el precio de la restauración con el trabajo, la foto y las tarifas configuradas.'
          : 'Usa las especificaciones y medidas que escribiste arriba.' }}
      </p>
      <div v-if="!restauracion">
        <label class="block text-xs font-medium text-gray-500 mb-1">
          Precio de referencia <span class="font-normal text-gray-400">(opcional: si sabes cuánto costó uno similar)</span>
        </label>
        <InputPesos v-model="referencia" permite-vacio placeholder="ej: 11000000"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </div>
      <button type="button" @click="calcular" :disabled="calculando"
        class="w-full py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-1.5">
        <IconoS v-if="calculando" class="w-3.5 h-3.5" />
        <SparklesIcon v-else class="w-3.5 h-3.5" />
        {{ calculando ? 'Calculando...' : 'Calcular precio' }}
      </button>

      <p v-if="calc?.ok === false" class="bg-red-50 border border-red-200 rounded-lg px-3 py-2 text-xs text-red-700">
        {{ calc.error || 'No se pudo calcular. Agrega más detalles del trabajo.' }}
      </p>
      <div v-else-if="calc && (calc.precio_fabricacion || !veCosto)" class="space-y-2 text-sm">
        <div v-if="calc.requiere_revision" class="bg-red-50 border border-red-300 rounded-lg p-2.5 space-y-1 text-xs text-red-700">
          <p class="font-semibold">Estimado poco confiable: que lo revise un ebanista</p>
          <p v-for="m in (calc.revision_motivos ?? [])" :key="m">{{ m }}</p>
        </div>
        <!-- Solo retapizado o solo un ajuste de algo del catálogo
             (`costo_es_del_cambio`): ese costo es el del cambio, no el del
             mueble, y por eso no se ofrece como precio. -->
        <div v-if="veCosto" class="flex justify-between gap-2">
          <span class="text-gray-500">{{ calc.costo_es_del_cambio ? 'Costo del cambio' : 'Costo fabricación' }}{{ restauracion && calc.cantidad > 1 ? ' (c/u)' : '' }}</span>
          <span class="font-semibold text-gray-800">{{ plata(calc.precio_fabricacion) }}</span>
        </div>
        <div v-if="calc.precio_sugerido_venta" class="flex justify-between gap-2">
          <span class="text-gray-500">{{ calc.regla_venta === 'catalogo_mas_costo' ? 'Precio catálogo + cambio' : 'Precio venta sugerido' }}{{ restauracion && calc.cantidad > 1 ? ' (c/u)' : '' }}</span>
          <span class="font-bold text-green-700">{{ plata(calc.precio_sugerido_venta) }}</span>
        </div>
        <details v-if="calc.desglose_materiales?.length || calc.desglose_mano_obra?.length" class="text-xs text-gray-500">
          <summary class="cursor-pointer select-none">Ver desglose</summary>
          <div class="mt-2 space-y-1">
            <div v-for="(m, k) in [...(calc.desglose_materiales ?? []), ...(calc.desglose_mano_obra ?? [])]" :key="k" class="flex justify-between gap-2">
              <span>{{ m.descripcion }}</span><span>{{ plata(m.subtotal) }}</span>
            </div>
          </div>
        </details>
        <p v-if="calc.notas" class="text-xs text-amber-700 whitespace-pre-line">{{ calc.notas }}</p>
        <div v-if="calc.precio_sugerido_venta" class="flex gap-2">
          <button v-if="ofreceCosto" type="button" @click="usar(calc.precio_fabricacion)"
            class="flex-1 py-1.5 rounded-lg border border-gray-300 text-xs font-semibold text-gray-700">
            {{ restauracion ? 'Usar costo' : 'Usar fabricación' }}
          </button>
          <button type="button" @click="usar(calc.precio_sugerido_venta)"
            class="flex-1 py-1.5 rounded-lg bg-blue-600 text-white text-xs font-semibold">Usar sugerido</button>
        </div>
      </div>
    </div>
  </div>
</template>
