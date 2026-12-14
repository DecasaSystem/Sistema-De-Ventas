<script setup>
/**
 * Debajo de la fecha prometida: para cuándo alcanza el taller lo que va a
 * fabricarse, y un botón para usarla.
 *
 * Usuario, 2026-12-14: se prometían fechas que el taller no alcanzaba. La
 * cuenta es del servidor (PlantillasTaller): días que tarda el tipo de mueble
 * (Gestión → Ajustes → Taller) + la espera del paso más cargado de su receta,
 * contando solo días abiertos. Sin plantilla con días, no dice nada.
 */
import { ref, computed, watch } from 'vue'
import api from '@/api'
import { fechaCorta } from '@/utils/calendario'

const props = defineProps({
  tipos: { type: Array, default: () => [] },   // claves de specsConfig: ['sofas', 'comedores']
  fecha: { type: String, default: '' },        // la que está puesta
})
const emit = defineEmits(['usar'])

const sugerida = ref(null)
let pedido = 0

watch(() => [...new Set(props.tipos)].sort().join(','), async (llave) => {
  const yo = ++pedido
  if (!llave) { sugerida.value = null; return }
  try {
    const { data } = await api.get('/calendario/fecha-sugerida', {
      params: { tipos: llave.split(',') }, silencioso: true,
    })
    if (yo === pedido) sugerida.value = data.sugerida
  } catch {
    if (yo === pedido) sugerida.value = null
  }
}, { immediate: true })

const antes = computed(() => !!(sugerida.value && props.fecha && props.fecha < sugerida.value.fecha))
const detalle = computed(() => {
  const s = sugerida.value
  if (!s) return ''
  const partes = [`${s.dias_fabricacion} día${s.dias_fabricacion === 1 ? '' : 's'} de fabricación`]
  if (s.dias_espera) partes.push(`${s.dias_espera} de espera en ${s.paso_mas_cargado ?? 'el taller'}`)
  return partes.join(' + ')
})
</script>

<template>
  <div v-if="sugerida" :class="['mt-1.5 rounded-lg px-3 py-2 text-xs', antes ? 'bg-amber-50 text-amber-800' : 'bg-blue-50 text-blue-800']">
    <p>
      <span class="font-semibold">El taller alcanza para el {{ fechaCorta(sugerida.fecha) }}</span>
      <span class="opacity-80"> · {{ detalle }}</span>
    </p>
    <p v-if="antes" class="mt-0.5">La fecha prometida es antes: puede quedar atrasada.</p>
    <button
      v-if="!fecha || antes" type="button" @click="emit('usar', sugerida.fecha)"
      class="mt-1 font-semibold text-blue-600 underline underline-offset-2"
    >Usar el {{ fechaCorta(sugerida.fecha) }}</button>
  </div>
</template>
