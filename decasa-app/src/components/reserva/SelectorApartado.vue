<script setup>
/**
 * En "Agregar" y "Quitar": en qué apartado quedan o de cuál salen.
 * v-model: id del apartado, 0 = sin apartado, null = sin escoger.
 * Con `donde` (al quitar) solo salen los sitios que tienen, con cuántas.
 */
import { computed } from 'vue'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'

const props = defineProps({
  modelValue: { type: Number, default: null },
  titulo:     { type: String, required: true },
  donde:      { type: Array, default: null },   // [{ seccion_id, cantidad }]
  total:      { type: Number, default: 0 },
})
const emit = defineEmits(['update:modelValue'])

const { secciones } = useSeccionesReserva()

const opciones = computed(() => {
  if (!props.donde) return [{ id: 0, nombre: 'Sin apartado' }, ...secciones.value]
  const sueltas = props.total - props.donde.reduce((s, d) => s + d.cantidad, 0)
  return [
    ...secciones.value.map(s => ({ ...s, cantidad: props.donde.find(d => d.seccion_id === s.id)?.cantidad ?? 0 })),
    { id: 0, nombre: 'Sin apartado', cantidad: sueltas },
  ].filter(o => o.cantidad > 0)
})
</script>

<template>
  <fieldset class="min-w-0">
    <legend class="text-sm font-medium text-gray-700 mb-1">{{ titulo }}</legend>
    <div class="flex flex-wrap gap-1.5">
      <button v-for="o in opciones" :key="o.id" type="button" @click="emit('update:modelValue', o.id)" :aria-pressed="modelValue === o.id"
        :class="['px-3 py-1 rounded-full text-xs font-semibold border max-w-full',
          modelValue === o.id ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
        {{ o.nombre }}<template v-if="o.cantidad !== undefined"> · {{ o.cantidad }}</template>
      </button>
    </div>
  </fieldset>
</template>
