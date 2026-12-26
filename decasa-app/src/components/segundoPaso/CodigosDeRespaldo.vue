<script setup>
/** Los códigos de respaldo recién sacados: se ven una sola vez. */
import { ref } from 'vue'
import { useToast } from '@/composables/useToast'

const props = defineProps({ codigos: { type: Array, required: true } })
const emit = defineEmits(['listo'])
const toast = useToast()
const guardados = ref(false)

const texto = () => `Códigos de respaldo para entrar a SODEGE\nCada uno sirve una sola vez.\n\n${props.codigos.join('\n')}\n`

async function copiar() {
  try {
    await navigator.clipboard.writeText(texto())
    toast.success('Copiados. Pégalos donde solo tú los veas.')
  } catch {
    toast.error('No se pudieron copiar. Anótalos o descárgalos.')
  }
}

function descargar() {
  const url = URL.createObjectURL(new Blob([texto()], { type: 'text/plain' }))
  const a = document.createElement('a')
  a.href = url
  a.download = 'codigos-de-respaldo-sodege.txt'
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 5000)
}
</script>

<template>
  <div class="space-y-4">
    <div>
      <p class="text-base font-bold text-gray-800">Guarda estos códigos</p>
      <p class="text-sm text-gray-600 mt-1">
        Si pierdes el celular, con uno de estos entras. Cada uno sirve una vez y no se vuelven a mostrar.
      </p>
    </div>
    <ul class="grid grid-cols-2 gap-2 rounded-xl border border-gray-200 p-3">
      <li v-for="c in codigos" :key="c" class="text-center font-mono text-sm font-semibold text-gray-800">{{ c }}</li>
    </ul>
    <div class="flex gap-2">
      <button type="button" @click="copiar" class="flex-1 py-2.5 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700">Copiar</button>
      <button type="button" @click="descargar" class="flex-1 py-2.5 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700">Descargar</button>
    </div>
    <label class="flex items-center gap-2 text-sm text-gray-700">
      <input v-model="guardados" type="checkbox" class="w-4 h-4" /> Ya los guardé
    </label>
    <button type="button" :disabled="!guardados" @click="emit('listo')"
      class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold disabled:opacity-50">Terminar</button>
  </div>
</template>
