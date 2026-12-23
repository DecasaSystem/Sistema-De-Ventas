<script setup>
/**
 * ¿Cómo nos conoció? (embudo comercial, usuario 2026-12-23). Obligatorio al
 * crear un cliente nuevo; la lista se cambia en Gestión → Ajustes. Pastillas,
 * no un select: son pocas y se ven todas de una en el celular.
 */
import { ref, onMounted } from 'vue'
import { listasEmbudo, ORIGENES_FABRICA } from '@/utils/listasEmbudo'

defineProps({
  modelValue: { type: String, default: '' },
  obligatorio: { type: Boolean, default: true },
})
const emit = defineEmits(['update:modelValue'])

const opciones = ref(ORIGENES_FABRICA)
onMounted(async () => { opciones.value = (await listasEmbudo()).origenes })
</script>

<template>
  <div>
    <p class="text-xs text-gray-500 mb-1.5">¿Cómo nos conoció?<span v-if="obligatorio"> *</span></p>
    <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Cómo nos conoció">
      <button
        v-for="o in opciones"
        :key="o"
        type="button"
        role="radio"
        :aria-checked="modelValue === o"
        class="px-3 py-1.5 text-xs rounded-full border transition-colors"
        :class="modelValue === o
          ? 'bg-blue-600 text-white border-blue-600 font-semibold'
          : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400'"
        @click="emit('update:modelValue', modelValue === o ? '' : o)"
      >{{ o }}</button>
    </div>
  </div>
</template>
