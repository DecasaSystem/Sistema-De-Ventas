<script setup>
/**
 * La etiqueta de cada tarjeta: en qué apartado está y cuántas, con "Ubicar".
 * `grupos` = [{ total, secciones, etiqueta? }] (en prefabricados uno por medida;
 * ahí cada etiqueta dice además de qué medidas son).
 */
import { computed } from 'vue'
import { MapPinIcon } from '@heroicons/vue/24/outline'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'

const props = defineProps({
  grupos: { type: Array, required: true },
})
const emit = defineEmits(['ubicar'])

const { secciones, filtro } = useSeccionesReserva()

const total = computed(() => props.grupos.reduce((s, g) => s + Math.max(0, g.total), 0))
const conMedidas = computed(() => props.grupos.filter(g => g.total > 0 && g.etiqueta).length > 0 && props.grupos.filter(g => g.total > 0).length > 1)

const etiquetas = computed(() => {
  const armar = (clave, nombre, cuantasDe) => {
    const partes = props.grupos.map(g => ({ n: cuantasDe(g), medida: g.etiqueta || 'sin medida' })).filter(p => p.n > 0)
    const cantidad = partes.reduce((s, p) => s + p.n, 0)
    if (!cantidad) return null
    return { clave, nombre, cantidad, detalle: conMedidas.value ? partes.map(p => `${p.medida} ×${p.n}`).join(', ') : '' }
  }
  const de = (g, id) => (g.secciones ?? []).find(d => d.seccion_id === id)?.cantidad ?? 0
  const suelto = (g) => g.total - (g.secciones ?? []).reduce((s, d) => s + d.cantidad, 0)

  return [
    ...secciones.value.map(s => armar(s.id, s.nombre, g => de(g, s.id))),
    armar('sin', 'Sin apartado', suelto),
  ].filter(Boolean)
})
</script>

<template>
  <div v-if="secciones.length && total > 0" class="flex items-start gap-1.5">
    <MapPinIcon class="w-4 h-4 mt-1 text-gray-400 flex-shrink-0" aria-hidden="true" />
    <div class="flex flex-wrap gap-1 flex-1 min-w-0">
      <span v-for="e in etiquetas" :key="e.clave"
        :class="['rounded-full border text-xs font-semibold px-2 py-0.5 max-w-full',
          e.clave === 'sin' ? 'border-dashed border-gray-300 text-gray-500' : 'bg-blue-50 border-blue-200 text-blue-800',
          filtro === e.clave ? 'ring-2 ring-blue-500' : '']">
        {{ e.nombre }} · {{ e.cantidad }}<span v-if="e.detalle" class="font-normal"> ({{ e.detalle }})</span>
      </span>
    </div>
    <button type="button" @click="emit('ubicar')" class="flex-shrink-0 text-xs font-semibold text-blue-600 py-0.5">Ubicar</button>
  </div>
</template>
