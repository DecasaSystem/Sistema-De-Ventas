<script setup>
/**
 * Un producto que piden agregar a la orden, con lo que necesita ver quien lo
 * aprueba: cómo va, qué tela o medida, de qué tienda sale, si lleva descuento o
 * es obsequio, para cuándo, las especificaciones y las fotos.
 * Lo arma el servidor (PedirProductosNuevos::detalle).
 */
import { computed } from 'vue'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { esVideo, miniatura } from '@/utils/video'
import { useVisorFoto } from '@/composables/useVisorFoto'
import { specsParaCliente } from '@/utils/resumenParaFirma'
import { formatPct } from '@/utils/descuentos'
import { diaSinHora } from '@/utils/fechas'

const props = defineProps({ producto: { type: Object, required: true } })
const { abrirFoto } = useVisorFoto()

const pesos = (n) => '$' + Math.round(Number(n || 0)).toLocaleString('es-CO')
const p     = computed(() => props.producto)
const antes = computed(() => p.value.descuento ? Number(p.value.precio) + Number(p.value.descuento) : null)
const specs = computed(() => specsParaCliente(p.value.specs, p.value.nombre, p.value.categoria))
const datos = computed(() => [
  p.value.como_va,
  p.value.variante,
  p.value.sale_de && `Sale de ${p.value.sale_de}`,
  p.value.juego && (p.value.juego === 'juego' ? 'Va en juego (cantidad en piezas)' : 'Pieza suelta'),
  p.value.promocion && `Promoción: ${p.value.promocion}`,
  p.value.fecha && `Entrega ${diaSinHora(p.value.fecha).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })}`,
].filter(Boolean))
</script>

<template>
  <div class="space-y-1">
    <div class="flex items-start justify-between gap-3">
      <p class="text-sm font-semibold text-gray-800 min-w-0">{{ p.cantidad }} × {{ p.nombre }}</p>
      <p v-if="p.obsequio" class="text-xs font-semibold text-pink-700 bg-pink-50 rounded-full px-2 py-0.5 flex-shrink-0">Obsequio</p>
      <div v-else class="text-right flex-shrink-0">
        <p class="text-sm font-semibold text-gray-900">{{ pesos(p.cantidad * p.precio) }}</p>
        <p v-if="p.cantidad > 1" class="text-[11px] text-gray-500">{{ pesos(p.precio) }} c/u</p>
      </div>
    </div>
    <p class="text-xs text-gray-600">{{ datos.join(' · ') }}</p>
    <p v-if="antes && !p.obsequio" class="text-xs text-gray-600">
      Descuento de {{ pesos(p.descuento) }}{{ p.cantidad > 1 ? ' c/u' : '' }}<template v-if="p.descuento_pct"> ({{ formatPct(p.descuento_pct) }}%)</template>:
      valía <span class="line-through">{{ pesos(antes) }}</span>
    </p>
    <div v-if="specs.length" class="rounded-lg bg-gray-50 px-2 py-1.5 text-xs text-gray-700 space-y-0.5">
      <p v-for="(s, i) in specs" :key="i" class="whitespace-pre-wrap"><span class="text-gray-500">{{ s.label }}:</span> {{ s.value }}</p>
    </div>
    <div v-if="p.fotos?.length" class="flex flex-wrap gap-1.5 pt-0.5">
      <button v-for="(url, i) in p.fotos" :key="url" type="button" :aria-label="`Ver foto ${i + 1} de ${p.nombre}`"
        @click="abrirFoto(p.fotos, { indice: i, nombre: p.nombre })"
        class="w-16 h-16 rounded-lg overflow-hidden border border-gray-200 bg-white">
        <img :src="esVideo(url) ? miniatura(url, 160) : cloudinaryOpt(url, 160)" alt="" class="w-full h-full object-cover" />
      </button>
    </div>
  </div>
</template>
