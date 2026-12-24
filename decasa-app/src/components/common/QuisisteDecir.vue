<script setup>
/**
 * "¿Quizás quisiste decir?" cuando una búsqueda no encontró nada. `Buscador` ya
 * lo trae; suelto es para los buscadores que muestran sus propios resultados
 * mientras se escribe (escoger un producto dentro de una hoja).
 */
import { ref, watch } from 'vue'
import { nombresDe, preparar, sugerir } from '@/utils/nombresBuscador'

const props = defineProps({
  texto:   { type: String, default: '' },
  fuente:  { type: String, default: '' },
  nombres: { type: Array, default: null },
})
const emit = defineEmits(['usar'])

const lista = ref([])
let turno = 0
watch(() => [props.texto, props.fuente], async () => {
  const mio = ++turno
  const q = props.texto.trim()
  if (q.length < 3) { lista.value = []; return }
  const listos = props.nombres ? preparar(props.nombres) : await nombresDe(props.fuente)
  if (mio !== turno) return
  lista.value = sugerir(q, listos, 5).lista.filter(n => n.nombre.toLowerCase() !== q.toLowerCase())
}, { immediate: true })
</script>

<template>
  <div v-if="lista.length" class="despliega text-left">
    <p class="text-xs text-gray-600 mb-1.5">No se encontró “{{ texto.trim() }}”. ¿Quizás quisiste decir?</p>
    <div class="flex flex-wrap gap-1.5">
      <button
        v-for="s in lista" :key="s.clave" type="button" @click="emit('usar', s.nombre)"
        class="bg-blue-50 text-blue-700 border border-blue-100 rounded-lg px-3 py-1.5 text-sm font-semibold text-left hover:bg-blue-100 transition-colors"
      >{{ s.nombre }}</button>
    </div>
  </div>
</template>
