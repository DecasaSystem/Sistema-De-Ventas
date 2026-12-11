<script setup>
/**
 * Márgenes → Lo vendido (usuario, 2026-12-04, mejora 2): lo que de verdad se vendió en un
 * periodo, con el costo de fabricación congelado el día de la venta (o, en las ventas de
 * antes, el de la receta de hoy, marcado "estimado"). Del peor margen al mejor.
 */
import { ref, computed, onMounted } from 'vue'
import { getMargenVentas } from '@/api/configuracion'
import { useToast } from '@/composables/useToast'
import AppSpinner from '@/components/common/AppSpinner.vue'
import { hoyBogota } from '@/utils/fechas'
import { useCostos } from './useCostos'

const toast = useToast()
const { formatPeso, formatFactor, COLOR_MARGEN, factorVenta } = useCostos()

const hoy = hoyBogota()
const desde = ref(hoy.slice(0, 8) + '01')
const hasta = ref(hoy)
const datos = ref(null)
const cargando = ref(false)

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getMargenVentas({ desde: desde.value, hasta: hasta.value })
    datos.value = data
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cargar lo vendido.')
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

const nivel = (f) => !f ? null : f <= 1 ? 'perdida' : f < (Number(factorVenta.value) || 0) ? 'bajo' : 'ok'
const r = computed(() => datos.value?.resumen ?? {})
</script>

<template>
  <div class="space-y-3">
    <div class="flex items-end gap-2">
      <div class="flex-1">
        <label for="mv-desde" class="block text-xs font-medium text-gray-600 mb-1">Desde</label>
        <input id="mv-desde" v-model="desde" type="date" :max="hasta" @change="cargar"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </div>
      <div class="flex-1">
        <label for="mv-hasta" class="block text-xs font-medium text-gray-600 mb-1">Hasta</label>
        <input id="mv-hasta" v-model="hasta" type="date" :min="desde" :max="hoy" @change="cargar"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </div>
    </div>

    <AppSpinner v-if="cargando && !datos" />

    <template v-else-if="datos">
      <section class="bg-white rounded-xl shadow-sm p-4 grid grid-cols-3 gap-2 text-center">
        <div>
          <p class="text-xs text-gray-500">Vendido</p>
          <p class="text-sm font-bold text-gray-900 tabular-nums">{{ formatPeso(r.vendido) }}</p>
        </div>
        <div>
          <p class="text-xs text-gray-500">Costó fabricar</p>
          <p class="text-sm font-bold text-gray-900 tabular-nums">{{ formatPeso(r.costo) }}</p>
        </div>
        <div>
          <p class="text-xs text-gray-500">Factor</p>
          <span v-if="r.factor" :class="['inline-block text-sm font-bold rounded-lg px-2 tabular-nums', COLOR_MARGEN[nivel(r.factor)]]">{{ formatFactor(r.factor, 2) }}</span>
          <p v-else class="text-sm text-gray-400">—</p>
        </div>
        <p class="col-span-3 text-xs text-gray-500 text-left">
          {{ Math.round((r.cobertura || 0) * 100) }} % de lo vendido tiene costo (lo demás: personalizados sin receta, importados…).
          El factor se mide solo sobre lo que tiene costo.
        </p>
      </section>

      <p v-if="!datos.productos.length" class="text-center py-8 text-sm text-gray-400">No hay ventas en esas fechas.</p>
      <div v-else class="bg-white rounded-xl shadow-sm divide-y divide-gray-100 overflow-hidden">
        <div v-for="p in datos.productos" :key="(p.producto_id ?? 'c') + p.nombre" class="flex items-center gap-3 px-3 py-3">
          <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-gray-800 truncate">{{ p.nombre }}</p>
            <p class="text-xs text-gray-500 tabular-nums">
              {{ p.unidades }} und · vendido {{ formatPeso(p.vendido) }}<template v-if="p.costo"> · costó {{ formatPeso(p.costo) }}</template>
            </p>
            <p v-if="p.unidades_estimadas || p.unidades_sin_costo" class="text-[11px] text-amber-700">
              <template v-if="p.unidades_estimadas">{{ p.unidades_estimadas }} con el costo de la receta de hoy (vendidas antes de congelarlo)</template>
              <template v-if="p.unidades_estimadas && p.unidades_sin_costo"> · </template>
              <template v-if="p.unidades_sin_costo">{{ p.unidades_sin_costo }} sin costo</template>
            </p>
          </div>
          <span v-if="p.factor" :class="['text-sm font-bold rounded-lg px-2 py-0.5 tabular-nums flex-shrink-0', COLOR_MARGEN[nivel(p.factor)]]">
            {{ formatFactor(p.factor, 2) }}
          </span>
          <span v-else class="text-xs text-gray-400 flex-shrink-0">Sin costo</span>
        </div>
      </div>
    </template>
  </div>
</template>
