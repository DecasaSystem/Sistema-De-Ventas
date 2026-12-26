<script setup>
/**
 * El papel que había y el que lo reemplaza (firma, anexo o comprobante), para
 * quien aprueba el cambio y para el historial de la orden. Sin archivos no
 * pinta nada: los cambios de antes de 2026-12-26 no los guardaron.
 */
import { computed } from 'vue'
import { cloudinaryOpt, esUrlDePdf } from '@/utils/cloudinary'
import { useVisorFoto } from '@/composables/useVisorFoto'

const props = defineProps({
  cambio: { type: Object, required: true }, // { label, fotos_antes, fotos_despues }
  chica:  { type: Boolean, default: false },
})
const { abrirFoto } = useVisorFoto()

const lados = computed(() => [
  { titulo: 'Antes', fotos: props.cambio.fotos_antes ?? [] },
  { titulo: 'Nuevo', fotos: props.cambio.fotos_despues ?? [] },
])
const hay = computed(() => lados.value.some(l => l.fotos.length))
const caja = computed(() => props.chica ? 'w-14 h-14' : 'w-24 h-24')
</script>

<template>
  <div v-if="hay" class="flex flex-wrap gap-x-4 gap-y-2">
    <div v-for="l in lados" :key="l.titulo" class="min-w-0">
      <p class="text-[11px] font-semibold text-gray-500 mb-1">{{ l.titulo }}</p>
      <div class="flex flex-wrap gap-1.5">
        <template v-for="(url, i) in l.fotos" :key="url">
          <a v-if="esUrlDePdf(url)" :href="url" target="_blank" rel="noopener" data-sin-visor
            :class="[caja, 'rounded-lg border border-gray-200 bg-white flex items-center justify-center text-xs font-bold text-red-600']">PDF</a>
          <button v-else type="button" :aria-label="`${cambio.label}, ${l.titulo.toLowerCase()} ${i + 1}`"
            @click="abrirFoto(l.fotos.filter(u => !esUrlDePdf(u)), { indice: l.fotos.filter(u => !esUrlDePdf(u)).indexOf(url), nombre: `${cambio.label} (${l.titulo.toLowerCase()})` })"
            :class="[caja, 'rounded-lg overflow-hidden border border-gray-200 bg-white']">
            <img :src="cloudinaryOpt(url, chica ? 120 : 240)" alt="" class="w-full h-full object-contain bg-white" />
          </button>
        </template>
        <p v-if="!l.fotos.length" class="text-xs text-gray-400">Ninguno</p>
      </div>
    </div>
  </div>
</template>
