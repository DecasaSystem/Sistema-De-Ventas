<script setup>
/**
 * Sugerido para comprar (auditoría ERP, Fase 2 paso 4; 2026-12-22): los materiales con
 * existencias que están bajo el mínimo o no alcanzan para lo apartado, con cuánto pedir según lo
 * que se gastó el último mes (ya descontado lo que viene en órdenes abiertas). Se marcan y pasan
 * a una orden de compra con un toque; nada se pide solo.
 */
import { ref, computed, onMounted } from 'vue'
import { ChevronDownIcon, ChevronUpIcon, ArrowRightIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { getSugeridoComprar } from '@/api/compras'
import { cantidad } from './comprasUtil'

const emit = defineEmits(['pasar'])

const lista     = ref([])
const cargando  = ref(true)
const abierto   = ref(false)
const marcados  = ref(new Set())

async function cargar() {
  cargando.value = true
  try {
    lista.value = (await getSugeridoComprar()).data
    marcados.value = new Set(lista.value.map(m => m.material_id))
  } catch {
    lista.value = []
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)
defineExpose({ cargar })

const noAlcanzan = computed(() => lista.value.filter(m => m.motivo === 'no_alcanza').length)

function alternar(id) {
  const s = new Set(marcados.value)
  s.has(id) ? s.delete(id) : s.add(id)
  marcados.value = s
}

function pasar() {
  emit('pasar', lista.value.filter(m => marcados.value.has(m.material_id)))
}
</script>

<template>
  <div v-if="cargando || lista.length" class="bg-white rounded-xl shadow-sm mb-3 overflow-hidden">
    <button @click="abierto = !abierto" class="w-full flex items-center justify-between gap-2 px-4 py-3 text-left">
      <div class="min-w-0">
        <p class="text-sm font-semibold text-gray-800 flex items-center gap-2">
          Sugerido para comprar
          <IconoS v-if="cargando" class="w-3.5 h-3.5 text-blue-500" />
          <span v-else class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">{{ lista.length }}</span>
        </p>
        <p v-if="!cargando" class="text-xs text-gray-500">
          Materiales bajo el mínimo<template v-if="noAlcanzan"> · {{ noAlcanzan }} no {{ noAlcanzan === 1 ? 'alcanza' : 'alcanzan' }} para lo apartado</template>
        </p>
      </div>
      <component :is="abierto ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-400 shrink-0" />
    </button>

    <div v-if="abierto && !cargando" class="border-t border-gray-100">
      <p class="px-4 py-2 text-xs text-gray-500 bg-gray-50">
        Cuánto pedir = lo que se gastó el último mes + el mínimo − lo libre − lo que ya viene en órdenes abiertas.
      </p>
      <ul class="divide-y divide-gray-100">
        <li v-for="m in lista" :key="m.material_id" class="flex items-start gap-3 px-4 py-3">
          <input type="checkbox" :checked="marcados.has(m.material_id)" @change="alternar(m.material_id)"
            class="mt-0.5 w-5 h-5 rounded shrink-0" :aria-label="'Pedir ' + m.nombre" />
          <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ m.nombre }}</p>
            <p class="text-xs text-gray-500">
              <template v-if="m.libre < 0">Faltan {{ cantidad(-m.libre) }} para lo apartado</template><template v-else>Hay {{ cantidad(m.libre) }} libres</template><template v-if="m.stock_minimo"> · mínimo {{ cantidad(m.stock_minimo) }}</template>
              <template v-if="m.gasto_mes"> · gastó {{ cantidad(m.gasto_mes) }} en el mes</template>
              <template v-if="m.en_camino"> · vienen {{ cantidad(m.en_camino) }}</template>
            </p>
            <p v-if="m.proveedor" class="text-xs text-gray-400 truncate">Última vez: {{ m.proveedor }}</p>
          </div>
          <div class="shrink-0 text-right">
            <p class="text-sm font-bold text-gray-800">{{ cantidad(m.sugerido) }} <span class="text-xs font-normal text-gray-500">{{ m.unidad || 'und' }}</span></p>
            <span :class="['inline-block mt-0.5 rounded-full px-2 py-0.5 text-xs font-semibold',
              m.motivo === 'no_alcanza' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800']">
              {{ m.motivo === 'no_alcanza' ? 'No alcanza' : 'Bajo el mínimo' }}
            </span>
          </div>
        </li>
      </ul>
      <div class="px-4 py-3 border-t border-gray-100">
        <button @click="pasar" :disabled="!marcados.size"
          class="w-full bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5 disabled:opacity-50">
          Pasar {{ marcados.size }} a orden de compra <ArrowRightIcon class="w-4 h-4" />
        </button>
      </div>
    </div>
  </div>
</template>
