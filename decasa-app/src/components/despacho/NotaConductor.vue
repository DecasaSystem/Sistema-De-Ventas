<script setup>
/** La nota de Despacho, para leer: se ve igual donde sea que aparezca. */
import { ChatBubbleBottomCenterTextIcon } from '@heroicons/vue/24/outline'

defineProps({ nota: { type: String, default: null } })
</script>

<template>
  <div v-if="nota" class="flex items-start gap-1.5 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
    <ChatBubbleBottomCenterTextIcon class="w-4 h-4 text-amber-700 flex-shrink-0 mt-0.5" />
    <p class="flex-1 min-w-0 text-sm font-medium text-amber-800 whitespace-pre-line break-words">{{ nota }}</p>
  </div>
</template>
