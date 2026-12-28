<script setup>
/** Contraseña con el ojo para verla. */
import { ref, useId } from 'vue'
import { EyeIcon, EyeSlashIcon } from '@heroicons/vue/24/outline'

defineProps({ etiqueta: { type: String, required: true }, autocompletar: { type: String, default: 'current-password' }, ayuda: { type: String, default: '' } })
const valor = defineModel({ type: String, default: '' })
const ver = ref(false)
const id  = useId()
</script>

<template>
  <div>
    <label :for="id" class="block mb-1.5 text-sm font-semibold text-gray-700">{{ etiqueta }}</label>
    <div class="relative">
      <input :id="id" v-model="valor" :type="ver ? 'text' : 'password'" :autocomplete="autocompletar" required :aria-describedby="ayuda ? `${id}-ayuda` : undefined"
        class="w-full rounded-xl border border-gray-300 bg-white pl-4 pr-12 py-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500" />
      <button type="button" @click="ver = !ver" :aria-label="ver ? 'Ocultar la contraseña' : 'Ver la contraseña'"
        class="absolute inset-y-0 right-0 w-12 flex items-center justify-center rounded-xl text-gray-500 hover:text-gray-700">
        <EyeSlashIcon v-if="ver" class="w-5 h-5" /><EyeIcon v-else class="w-5 h-5" />
      </button>
    </div>
    <p v-if="ayuda" :id="`${id}-ayuda`" class="mt-1.5 text-sm text-gray-500">{{ ayuda }}</p>
  </div>
</template>
