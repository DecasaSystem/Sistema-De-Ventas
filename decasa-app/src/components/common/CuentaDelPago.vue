<script setup>
// A qué cuenta entró una transferencia o un pago con tarjeta (conciliación,
// usuario 2026-12-22). Solo se pregunta si hay más de una cuenta que recibe
// ese medio; con una sola, el servidor la pone sola. No es obligatorio: si no
// se escoge, la dice la conciliación al cruzar el extracto.
import { ref, computed, watch, onMounted } from 'vue'
import { getCuentasParaPagar } from '@/api/conciliacion'

const props = defineProps({ metodo: { type: String, default: '' }, modelValue: { type: [Number, null], default: null } })
const emit = defineEmits(['update:modelValue'])

// Se pide una vez cada que se abre el formulario.
let cache = null
const listas = ref({ transferencia: [], tarjeta: [] })
onMounted(async () => {
  try {
    cache ??= getCuentasParaPagar().then(r => r.data)
    listas.value = await cache
  } catch { cache = null }
})

const opciones = computed(() => {
  if (['transferencia', 'otro'].includes(props.metodo)) return listas.value.transferencia ?? []
  if (['tarjeta', 'addi'].includes(props.metodo)) return listas.value.tarjeta ?? []
  return []
})
watch(opciones, (o) => {
  if (props.modelValue && !o.some(c => c.id === props.modelValue)) emit('update:modelValue', null)
})
</script>

<template>
  <div v-if="opciones.length > 1">
    <label class="block text-sm font-medium text-gray-700 mb-1">¿A qué cuenta entró?</label>
    <div class="flex gap-2 flex-wrap">
      <button v-for="c in opciones" :key="c.id" type="button"
        @click="emit('update:modelValue', modelValue === c.id ? null : c.id)"
        :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
          modelValue === c.id ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300']">
        {{ c.nombre }}
      </button>
    </div>
    <p class="text-xs text-gray-400 mt-1">Si no sabes, déjalo: se aclara al cruzar el extracto del banco.</p>
  </div>
</template>
