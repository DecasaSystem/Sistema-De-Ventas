<script setup>
/**
 * El flete de un viaje extra (usuario, 2026-12-10: "un flete por viaje").
 *
 * El flete de Nueva orden cubre el primer viaje. Cuando la orden ya tuvo una
 * entrega y vuelve a salir, Despacho escribe aquí cuánto vale ESTE viaje:
 * arranca con el flete de la orden, y se deja en $0 si el viaje extra fue
 * culpa de la fábrica. Se le suma al cliente solo cuando la entrega se hace.
 * Lo decide el servidor (FleteDeViaje); esto solo lo pide.
 */
import { TruckIcon } from '@heroicons/vue/24/outline'
import InputPesos from '@/components/common/InputPesos.vue'

defineProps({
  modelValue: { type: [Number, String], default: 0 },
})
const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="rounded-lg border border-gray-200 bg-white px-2 py-1.5 space-y-0.5" @click.stop>
    <div class="flex items-center gap-2">
      <TruckIcon class="w-4 h-4 text-gray-400 flex-shrink-0" />
      <span class="text-xs text-gray-700 flex-1 min-w-0">Flete de este viaje</span>
      <span class="text-xs text-gray-400">+$</span>
      <InputPesos
        :model-value="modelValue"
        @update:model-value="v => emit('update:modelValue', v)"
        placeholder="0"
        class="w-24 border border-gray-300 rounded px-1.5 py-0.5 text-xs text-right focus:ring-1 focus:ring-blue-500 outline-none"
      />
    </div>
    <p class="text-[10px] text-gray-400 leading-snug">
      La orden ya tuvo una entrega. Se le suma al cliente al entregar; no es venta. $0 si el viaje extra fue por la fábrica, o si lo anterior se lo llevó de la tienda.
    </p>
  </div>
</template>
