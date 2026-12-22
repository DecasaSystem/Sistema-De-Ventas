<script setup>
/**
 * Qué fabricar para la Reserva (auditoría ERP, Fase 2 paso 4; 2026-12-22): lo que se vende y no
 * alcanza para 4 semanas (con lo libre en tiendas, en la Reserva y lo que el taller ya hace) y lo
 * que está bajo el mínimo de la fábrica. Cada uno se manda a producir con su cantidad; nada sale
 * solo al taller.
 */
import { ref, onMounted } from 'vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import AppSpinner from '@/components/common/AppSpinner.vue'
import { getSugeridoFabricar } from '@/api/produccion'

const emit = defineEmits(['cerrar', 'producir'])

const datos    = ref(null)
const cargando = ref(true)
const error    = ref('')

const MOTIVO = {
  urgente:     { texto: 'Alcanza menos de 2 semanas', cls: 'bg-red-100 text-red-700' },
  pronto:      { texto: 'Alcanza 2 a 4 semanas',      cls: 'bg-amber-100 text-amber-800' },
  bajo_minimo: { texto: 'Bajo el mínimo de la Reserva', cls: 'bg-gray-100 text-gray-700' },
}

onMounted(async () => {
  try {
    datos.value = (await getSugeridoFabricar()).data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudo cargar lo sugerido.'
  } finally {
    cargando.value = false
  }
})

const num = (n) => String(n ?? 0).replace('.', ',')
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[94vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100 shrink-0">
          <div class="min-w-0">
            <h3 class="font-bold text-gray-900 truncate">Qué fabricar para la Reserva</h3>
            <p class="text-xs text-gray-500 truncate">Según lo vendido en 90 días y el mínimo de la fábrica</p>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <AppSpinner v-if="cargando" />
        <p v-else-if="error" class="p-6 text-center text-sm text-red-600">{{ error }}</p>
        <p v-else-if="!datos.productos.length" class="p-8 text-center text-sm text-gray-500">
          Nada hace falta: lo que se vende alcanza para {{ datos.semanas_objetivo }} semanas y la Reserva está sobre sus mínimos.
        </p>

        <div v-else class="overflow-y-auto">
          <p class="px-4 py-2 text-xs text-gray-500 bg-gray-50">
            Cuánto = lo que se vende en {{ datos.semanas_objetivo }} semanas − lo que hay (tiendas + Reserva + en el taller), o lo que falta para el mínimo.
          </p>
          <ul class="divide-y divide-gray-100">
            <li v-for="p in datos.productos" :key="p.producto_id" class="px-4 py-3 space-y-1.5">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ p.producto }}</p>
                  <p class="text-xs text-gray-500">
                    <template v-if="p.vendidas">Vendió {{ p.vendidas }} ({{ num(p.por_semana) }} por semana) · </template>hay {{ p.hay }}<template v-if="p.en_taller"> ({{ p.en_taller }} en el taller)</template><template v-if="p.minimo"> · mínimo {{ p.minimo }}</template>
                  </p>
                </div>
                <p class="shrink-0 text-right text-sm font-bold text-gray-800">{{ p.sugerido }} <span class="text-xs font-normal text-gray-500">und</span></p>
              </div>
              <p v-if="p.prefabricados?.length" class="text-xs text-indigo-700">
                Hay prefabricados: {{ p.prefabricados.map(f => `${f.unidades}${f.medida ? ' de ' + f.medida : ''}`).join(', ') }}
              </p>
              <p v-if="p.tiendas_sin?.length" class="text-xs text-gray-500">Le falta a: {{ p.tiendas_sin.join(', ') }}</p>
              <div class="flex items-center justify-between gap-2">
                <span :class="['rounded-full px-2 py-0.5 text-xs font-semibold', (MOTIVO[p.motivo] ?? MOTIVO.bajo_minimo).cls]">{{ (MOTIVO[p.motivo] ?? MOTIVO.bajo_minimo).texto }}</span>
                <button @click="emit('producir', p)" class="shrink-0 bg-purple-600 text-white text-xs font-semibold rounded-lg px-3 py-1.5 hover:bg-purple-700">Mandar a producir</button>
              </div>
            </li>
          </ul>
        </div>
      </div>
    </div>
  </Teleport>
</template>
