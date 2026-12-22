<script setup>
/**
 * "Estás cubriendo a Paola en Norte hasta el 20 dic."
 *
 * Mientras alguien cubre o apoya en otra tienda (Trabajadores → "Va a
 * reemplazar a alguien"), todo el programa trabaja con esa tienda: Nueva
 * orden, Órdenes, Inventario, Surtir, Traslado, Caja. Sin esta franja la
 * persona abría Inventario y no entendía por qué veía otra tienda (usuario,
 * 2026-12-22). Viene en /auth/me; se acaba sola el día después del regreso.
 */
import { computed } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { ArrowsRightLeftIcon } from '@heroicons/vue/24/outline'

const auth = useAuthStore()
const r = computed(() => auth.usuario?.reemplazo ?? null)

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
const hasta = computed(() => {
  const f = r.value?.hasta
  if (!f) return null
  const [, m, d] = f.split('-').map(Number)
  return `${d} ${MESES[m - 1]}`
})

const texto = computed(() => {
  if (!r.value) return ''
  const donde = r.value.tienda_nombre ?? 'otra tienda'
  const que = r.value.reemplaza_a
    ? `Estás cubriendo a ${r.value.reemplaza_a} en ${donde}`
    : `Estás apoyando en ${donde}`
  return hasta.value ? `${que} hasta el ${hasta.value}.` : `${que}.`
})
</script>

<template>
  <div v-if="r" class="px-4 pt-3 max-w-2xl mx-auto" role="status">
    <div class="flex items-start gap-2.5 bg-amber-50 border border-amber-200 text-amber-800 rounded-xl px-3 py-2">
      <ArrowsRightLeftIcon class="w-5 h-5 flex-shrink-0 mt-0.5" />
      <p class="text-xs leading-snug">
        <span class="font-semibold">{{ texto }}</span>
        Trabajas con esa tienda: sus órdenes, su inventario y su caja. Tus ventas las sigues viendo.
      </p>
    </div>
  </div>
</template>
