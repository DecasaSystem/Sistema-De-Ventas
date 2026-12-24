<script setup>
/**
 * "¿Usar un prefabricado?" al arrancar una pieza (Prefabricados, fase 2,
 * usuario 2026-12-11: "es mejor preguntar").
 *
 * Muestra los prefabricados con unidades que sirven para el producto. Al
 * escoger uno, avisa con `elegido` para que la pantalla quite de los pasos
 * los que el prefabricado ya trae; la persona los puede volver a poner (puede
 * que no esté tan adelantado, o que ya esté lijado). Si no hay ninguno, no se
 * pinta nada.
 *
 * v-model: null | { id, cantidad, sugeridos: string[] }
 */
import { ref, computed, watch } from 'vue'
import { PhotoIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { getPrefabricadosParaProducto } from '@/api/prefabricados'
import { cloudinaryOpt } from '@/utils/cloudinary'

const props = defineProps({
  productoId:  { type: [Number, String], default: null },
  medida:      { type: String, default: null },
  cantidadMax: { type: Number, default: 1 },
  modelValue:  { type: Object, default: null },
  // El que se escoge solo al cargar (viene de "A producción" de ese prefabricado).
  preferido:   { type: Number, default: null },
})
const emit = defineEmits(['update:modelValue', 'elegido', 'quitado'])

const lista    = ref([])
const etapas   = ref([])
const cargando = ref(false)

async function cargar() {
  lista.value = []
  if (props.modelValue) quitar()
  if (!props.productoId) return
  cargando.value = true
  try {
    const { data } = await getPrefabricadosParaProducto(props.productoId, props.medida)
    lista.value  = data.data ?? []
    etapas.value = data.etapas ?? []
    const pref = lista.value.find(p => p.id === props.preferido)
    if (pref) escoger(pref)
  } catch {
    lista.value = []
  } finally {
    cargando.value = false
  }
}
watch(() => [props.productoId, props.medida], cargar, { immediate: true })

const elegido = computed(() => lista.value.find(p => p.id === props.modelValue?.id) ?? null)
const tope    = computed(() => Math.max(1, Math.min(props.cantidadMax || 1, elegido.value?.cantidad ?? 1)))

// Si cambia la cantidad de la pieza, lo usado la sigue (si iba igual) y nunca
// pasa del nuevo tope.
watch(() => props.cantidadMax, (nueva, vieja) => {
  const mv = props.modelValue
  if (!mv || !elegido.value) return
  const hay = elegido.value.cantidad
  const t = Math.max(1, Math.min(nueva || 1, hay))
  const ibaIgual = mv.cantidad === Math.max(1, Math.min(vieja || 1, hay))
  if (mv.cantidad > t || (ibaIgual && mv.cantidad !== t)) emit('update:modelValue', { ...mv, cantidad: t })
})

function escoger(p) {
  if (props.modelValue?.id === p.id) return quitar()
  const antes = props.modelValue
  const nuevo = { id: p.id, cantidad: Math.min(props.cantidadMax || 1, p.cantidad), sugeridos: p.salta_sugeridos ?? [] }
  emit('update:modelValue', nuevo)
  if (antes) emit('quitado', antes)
  emit('elegido', nuevo)
}

function quitar() {
  const antes = props.modelValue
  emit('update:modelValue', null)
  if (antes) emit('quitado', antes)
}

function cambiarCantidad(n) {
  if (!props.modelValue) return
  const v = Math.max(1, Math.min(tope.value, Number(n) || 1))
  emit('update:modelValue', { ...props.modelValue, cantidad: v })
}

const nombreEtapa = (clave) => etapas.value.find(e => e.clave === clave)?.nombre ?? clave
const foto = (p) => p.foto_url || p.productos?.find(x => x.foto_url)?.foto_url || null
</script>

<template>
  <div v-if="cargando" class="flex items-center gap-2 text-xs text-gray-400">
    <IconoS class="w-4 h-4" /> Buscando prefabricados…
  </div>
  <fieldset v-else-if="lista.length" class="min-w-0 space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-3">
    <legend class="sr-only">Usar un prefabricado</legend>
    <div>
      <p class="text-sm font-semibold text-gray-800">¿Usar un prefabricado?</p>
      <p class="text-xs text-gray-500">
        Hay piezas a medio hacer que sirven para este producto. Si usas una, se descuenta de
        Prefabricados y se quitan los pasos que ya trae (los puedes volver a poner abajo).
      </p>
    </div>

    <button
      v-for="p in lista" :key="p.id" type="button" @click="escoger(p)"
      :class="['w-full min-w-0 flex items-center gap-3 rounded-xl border-2 bg-white px-3 py-2 text-left transition-all',
        modelValue?.id === p.id ? 'border-amber-500' : 'border-gray-200 hover:border-gray-300']"
    >
      <img v-if="foto(p)" :src="cloudinaryOpt(foto(p), 96)" data-sin-visor alt="" class="w-10 h-10 rounded-lg object-cover flex-shrink-0" />
      <span v-else class="w-10 h-10 rounded-lg bg-gray-100 flex items-center justify-center flex-shrink-0">
        <PhotoIcon class="w-5 h-5 text-gray-300" />
      </span>
      <span class="min-w-0 flex-1">
        <span class="block text-sm font-semibold text-gray-800 line-clamp-2">{{ p.nombre }}</span>
        <span class="mt-0.5 flex flex-wrap gap-1">
          <span v-if="p.etapa" class="rounded-full bg-purple-100 px-2 py-0.5 text-xs font-semibold text-purple-700">Hasta {{ nombreEtapa(p.etapa) }}</span>
          <span v-if="p.medida" :class="['rounded-full px-2 py-0.5 text-xs font-semibold',
            p.misma_medida === false ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600']">
            {{ p.medida }}{{ p.misma_medida === false ? ' · otra medida' : '' }}
          </span>
        </span>
      </span>
      <span class="text-right flex-shrink-0">
        <span class="block text-base font-bold text-gray-800">{{ p.cantidad }}</span>
        <span class="block text-xs text-gray-400">hay</span>
      </span>
    </button>

    <div v-if="elegido" class="flex items-center justify-between gap-3 rounded-lg bg-white px-3 py-2">
      <label class="text-xs text-gray-600" for="usar-prefab-cantidad">Cuántos se usan</label>
      <input
        v-numero="'entero'"
        id="usar-prefab-cantidad" type="number" min="1" :max="tope" :value="modelValue.cantidad"
        @input="cambiarCantidad($event.target.value)"
        class="w-20 rounded-lg border border-gray-300 px-2 py-1 text-sm text-right focus:outline-none focus:ring-2 focus:ring-amber-500"
      />
    </div>
    <p v-if="elegido && modelValue.sugeridos.length" class="text-xs text-amber-700">
      Ya trae: {{ modelValue.sugeridos.map(nombreEtapa).join(', ') }}. Esos pasos se quitaron de la lista.
    </p>
    <button v-if="elegido" type="button" @click="quitar" class="text-xs font-semibold text-gray-500 underline">
      No usar prefabricado
    </button>
  </fieldset>
</template>
