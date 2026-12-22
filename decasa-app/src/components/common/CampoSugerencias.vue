<script setup>
/**
 * Escribir un texto libre con sugerencias de lo que ya existe (categoría,
 * proveedor, tipo de tela, sección…).
 *
 * Reemplaza al <datalist> del navegador (usuario, 2026-12-22: "busca dónde más
 * hay selectores así feos"). En Android el datalist sale como una tirita pegada
 * al teclado, con otro estilo, y a veces ni sale; en el PC, una lista gris del
 * sistema. Aquí las sugerencias son pastillas debajo del campo, dentro de la
 * hoja (nunca flotando), y se filtran mientras se escribe, sin tildes ni
 * mayúsculas. Lo escrito vale aunque no esté en la lista.
 *
 * Los atributos (id, placeholder, maxlength, class, disabled…) van al <input>.
 * `change` sale al salir del campo y también al tocar una sugerencia.
 */
import { computed, ref } from 'vue'

defineOptions({ inheritAttrs: false })

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  options:    { type: Array, default: () => [] },
  // Cuántas pastillas a la vez: con muchas, el resto se encuentra escribiendo.
  max:        { type: Number, default: 8 },
})
const emit = defineEmits(['update:modelValue', 'change'])

const enfocado = ref(false)
let cerrar = null

const normal = (s) => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim()
const valor  = computed(() => String(props.modelValue ?? ''))

const coincidencias = computed(() => {
  const q = normal(valor.value)
  const unicas = [...new Set(props.options.filter(o => o != null && String(o).trim() !== '').map(String))]
  // Ya escrita tal cual: no hace falta sugerirla.
  if (unicas.some(o => normal(o) === q && q)) return []
  return q ? unicas.filter(o => normal(o).includes(q)) : unicas
})
const visibles = computed(() => coincidencias.value.slice(0, props.max))
const quedan   = computed(() => coincidencias.value.length - visibles.value.length)

function alEnfocar() {
  clearTimeout(cerrar)
  enfocado.value = true
}
function alSalir() {
  // Un respiro: el toque en una pastilla llega después del blur en algunos celulares.
  cerrar = setTimeout(() => { enfocado.value = false }, 150)
}
function escoger(o) {
  emit('update:modelValue', o)
  emit('change', o)
  enfocado.value = false
}
</script>

<template>
  <div class="min-w-0">
    <input
      v-bind="$attrs"
      :value="modelValue"
      type="text"
      autocomplete="off"
      @input="emit('update:modelValue', $event.target.value)"
      @change="emit('change', $event.target.value)"
      @focus="alEnfocar"
      @blur="alSalir"
    />
    <div v-if="enfocado && visibles.length" class="mt-1.5 flex flex-wrap gap-1.5" role="listbox" aria-label="Sugerencias">
      <button
        v-for="o in visibles" :key="o" type="button" role="option" :aria-selected="false"
        @mousedown.prevent="escoger(o)"
        class="max-w-full truncate px-3 py-1.5 rounded-full text-xs font-semibold border border-gray-300 bg-white text-gray-700 hover:border-blue-400 hover:text-blue-700"
      >{{ o }}</button>
      <span v-if="quedan > 0" class="self-center text-xs text-gray-400">+{{ quedan }} más: escribe para buscar</span>
    </div>
  </div>
</template>
