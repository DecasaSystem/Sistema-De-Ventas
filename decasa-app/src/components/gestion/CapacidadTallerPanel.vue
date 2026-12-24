<script setup>
/**
 * Gestión → Ajustes → Capacidad del taller (auditoría ERP, Fase 2 paso 5; usuario 2026-12-22).
 * Cuántas piezas por semana saca cada paso. De entrada va con el ritmo real de las últimas 4
 * semanas; aquí se ajusta (vacaciones, gente nueva, una máquina dañada). Con eso Nueva orden dice
 * para cuándo alcanza el taller. En blanco = el ritmo real.
 */
import { ref, onMounted } from 'vue'
import { ChartBarIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import AppSpinner from '@/components/common/AppSpinner.vue'
import { useToast } from '@/composables/useToast'
import api from '@/api'

const toast = useToast()

const pasos     = ref([])
const editar    = ref(false)
const cargando  = ref(true)
const guardando = ref(false)
const textos    = ref({})

const num = (n) => String(n ?? 0).replace('.', ',')

function poner(data) {
  pasos.value  = data.pasos
  editar.value = data.puede_editar
  textos.value = Object.fromEntries(data.pasos.map(p => [p.clave, p.ajustada != null ? num(p.ajustada) : '']))
}

onMounted(async () => {
  try {
    poner((await api.get('/taller/capacidad')).data)
  } catch {
    pasos.value = []
  } finally {
    cargando.value = false
  }
})

async function guardar() {
  guardando.value = true
  try {
    const capacidad = Object.fromEntries(Object.entries(textos.value).map(([k, v]) => {
      const n = parseFloat(String(v).replace(',', '.'))
      return [k, Number.isFinite(n) && n > 0 ? n : null]
    }))
    poner((await api.put('/taller/capacidad', { capacidad })).data)
    toast.success('Capacidad del taller guardada.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
        <ChartBarIcon class="w-4 h-4 text-blue-600" />
        Capacidad del taller
      </h3>
      <p class="text-xs text-gray-400 mt-0.5">
        Piezas por semana que saca cada paso. Sin cifra, va con lo que de verdad sacó en las últimas 4 semanas.
        Con esto Nueva orden dice para cuándo alcanza el taller.
      </p>
    </div>

    <AppSpinner v-if="cargando" />
    <p v-else-if="!pasos.length" class="text-sm text-gray-400">No hay pasos del taller todavía (Producción → Procesos).</p>

    <ul v-else class="divide-y divide-gray-100 rounded-xl border border-gray-200">
      <li v-for="p in pasos" :key="p.clave" class="flex items-center justify-between gap-3 px-3 py-2.5">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-gray-800 truncate">{{ p.nombre }}</p>
          <p class="text-xs text-gray-500">
            Real: {{ num(p.real) }} por semana<template v-if="p.carga"> · tiene {{ p.carga }} encima</template><template v-if="p.espera_dias"> · {{ num(p.espera_dias) }} días de espera</template>
          </p>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
          <input v-numero="'decimal'" v-model="textos[p.clave]" :disabled="!editar" :placeholder="num(p.real)" :aria-label="`Piezas por semana de ${p.nombre}`"
            class="w-16 rounded-lg border border-gray-300 px-2 py-1.5 text-right text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-50" />
          <span class="text-xs text-gray-500">/sem</span>
        </div>
      </li>
    </ul>

    <button v-if="editar && pasos.length" @click="guardar" :disabled="guardando"
      class="w-full bg-blue-600 text-white text-xs font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5 disabled:opacity-50">
      <IconoS v-if="guardando" class="w-3.5 h-3.5 text-white" /> Guardar capacidad
    </button>
  </div>
</template>
