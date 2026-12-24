<script setup>
/**
 * Debajo de un campo de fecha: "Ese día no se abre: domingo · Usar el lun 14 dic".
 *
 * Usuario, 2026-12-14: se prometían entregas y se agendaban citas en domingos,
 * festivos o días que la tienda cierra. Solo avisa (la persona decide); donde
 * el servidor frena, la app pregunta "¿programarlo igual?" (api/index.js).
 *
 *   <AvisoDiaCerrado :fecha="form.fecha" :tienda-id="tiendaId" @usar="f => form.fecha = f" />
 */
import { ref, computed, watch } from 'vue'
import { cargarCalendario, siguienteAbierto, fechaCorta } from '@/utils/calendario'

const props = defineProps({
  fecha:    { type: String, default: '' },
  tiendaId: { type: [Number, String], default: null },
  // Lo que se está programando, para el texto ("La entrega", "La cita"…).
  que:      { type: String, default: 'Ese día' },
})
const emit = defineEmits(['usar'])

const cal = ref(null)
watch(() => props.tiendaId, async (t) => { cal.value = await cargarCalendario(t ? Number(t) : null) }, { immediate: true })

const dia     = computed(() => (props.fecha || '').slice(0, 10))
const motivo  = computed(() => (dia.value && cal.value?.cerrados?.[dia.value]) || null)
const sugerida = computed(() => motivo.value ? siguienteAbierto(cal.value.cerrados, dia.value) : null)
</script>

<template>
  <p v-if="motivo" class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-amber-700">
    <span>⚠︎ {{ que }} cae en un día que no se abre: {{ motivo }}.</span>
    <button
      v-if="sugerida && sugerida !== dia"
      type="button"
      class="font-semibold text-blue-600 underline underline-offset-2"
      @click="emit('usar', sugerida)"
    >Usar el {{ fechaCorta(sugerida) }}</button>
  </p>
</template>
