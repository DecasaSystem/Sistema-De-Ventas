<script setup>
/**
 * Escoger una opción de una lista corta, o "Otro" y escribir la que sea.
 *
 * Para las especificaciones de lo personalizado y los diseños nuevos (material
 * base, patas, forma…; las listas salen de Gestión → Ajustes → Listas de
 * fabricación). Antes era un select cerrado (Editar orden) o un "Elige o
 * escribe…" que parecía cerrado (Nueva orden), y el vendedor quedaba obligado a
 * escoger algo de la lista (usuario, 2026-12-12: "que se pueda poner otro y
 * poner el que quiera").
 *
 * El valor es siempre texto: una opción de la lista o lo que se escribió.
 * Tocar la opción escogida otra vez la quita (queda vacío).
 */
import { ref, computed, watch, nextTick } from 'vue'

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  options:    { type: Array, default: () => [] },
  etiqueta:   { type: String, default: '' },   // para el placeholder de "Otro"
  disabled:   { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const valor    = computed(() => props.modelValue == null ? '' : String(props.modelValue))
const deLista  = computed(() => props.options.includes(valor.value))
// "Otro" abierto: lo escogió a mano o el valor guardado no está en la lista.
const otro     = ref(valor.value !== '' && !deLista.value)
const inputRef = ref(null)
// Lo escrito en "Otro" (aparte del valor: si escribe justo una opción, no se borra).
const texto    = ref(otro.value ? valor.value : '')

watch(valor, v => {
  if (v !== '' && !props.options.includes(v)) { otro.value = true; texto.value = v }
})

function escoger(op) {
  if (props.disabled) return
  otro.value = false
  emit('update:modelValue', valor.value === op ? '' : op)
}

async function abrirOtro() {
  if (props.disabled) return
  if (otro.value) {
    otro.value = false
    if (!deLista.value) emit('update:modelValue', '')
    return
  }
  otro.value = true
  texto.value = ''
  if (deLista.value) emit('update:modelValue', '')
  await nextTick()
  inputRef.value?.focus()
}

const pastilla = (activa) => [
  'px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors disabled:opacity-50',
  activa ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white border-gray-300 text-gray-700 hover:border-blue-400',
]
</script>

<template>
  <div class="space-y-2">
    <div class="flex flex-wrap gap-1.5" role="group" :aria-label="etiqueta || undefined">
      <button
        v-for="op in options" :key="op" type="button" :disabled="disabled"
        :aria-pressed="!otro && valor === op" @click="escoger(op)"
        :class="pastilla(!otro && valor === op)"
      >{{ op }}</button>
      <button
        type="button" :disabled="disabled" :aria-pressed="otro" @click="abrirOtro"
        :class="pastilla(otro)"
      >Otro…</button>
    </div>
    <input
      v-if="otro"
      ref="inputRef"
      :value="texto"
      @input="texto = $event.target.value; emit('update:modelValue', texto)"
      :disabled="disabled"
      maxlength="100"
      :placeholder="etiqueta ? `Escribe ${etiqueta.toLowerCase()}` : 'Escribe cuál'"
      class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent"
    />
  </div>
</template>
