<script setup>
/**
 * Los números del Inicio (auditoría ERP §4.16, 2026-12-22): cada persona ve
 * los de lo que hace. Todo sale del servidor (IndicadoresInicio), que decide
 * qué secciones le tocan por sus permisos y saca cada número con la misma
 * cuenta de su módulo. Aquí solo se pintan.
 *
 * Se piden por detrás (`silencioso`): los accesos del Inicio salen de una vez
 * y los números llegan después. Si fallan, no se muestra nada.
 */
import { ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import api from '@/api'
import { pesos } from '@/utils/pesos'

const router = useRouter()
const secciones = ref([])

// Al supervisor le salen varias secciones y los accesos quedan más abajo:
// quien prefiera ir directo a los accesos los esconde. Se recuerda en el
// aparato (es cómo se ve esta pantalla, no un permiso).
const CLAVE_OCULTOS = 'inicio-numeros-ocultos'
const ocultos = ref(localStorage.getItem(CLAVE_OCULTOS) === '1')
function alternar() {
  ocultos.value = !ocultos.value
  localStorage.setItem(CLAVE_OCULTOS, ocultos.value ? '1' : '0')
}

onMounted(async () => {
  try {
    const { data } = await api.get('/inicio/indicadores', { silencioso: true })
    secciones.value = data?.secciones ?? []
  } catch {
    secciones.value = []
  }
})

const COLOR_VALOR = {
  normal:  'text-gray-900',
  bien:    'text-green-700',
  aviso:   'text-amber-700',
  peligro: 'text-red-600',
}

function valorTexto(t) {
  return t.formato === 'pesos' ? pesos(t.valor) : new Intl.NumberFormat('es-CO').format(t.valor)
}

function pctTexto(p) {
  return new Intl.NumberFormat('es-CO', { maximumFractionDigits: 1 }).format(p) + ' %'
}

function ir(t) {
  if (t.ir) router.push(t.ir)
}
</script>

<template>
  <div v-if="secciones.length" class="space-y-4">
    <div v-if="ocultos" class="flex justify-end">
      <button type="button" class="text-xs font-semibold text-blue-600 px-1" @click="alternar">Ver números</button>
    </div>
    <section v-for="(s, i) in (ocultos ? [] : secciones)" :key="s.clave" class="space-y-2">
      <div class="flex items-center justify-between px-1">
        <h3 class="text-xs font-semibold text-gray-500 uppercase tracking-wide">{{ s.titulo }}</h3>
        <button v-if="i === 0" type="button" class="text-xs font-semibold text-blue-600" @click="alternar">Ocultar números</button>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <component
          :is="t.ir ? 'button' : 'div'"
          v-for="t in s.tarjetas"
          :key="t.clave"
          type="button"
          class="bg-white rounded-xl shadow-sm p-3 text-left min-w-0"
          :class="[t.ir ? 'hover:bg-blue-50 transition-colors' : '', t.pct != null ? 'col-span-2' : '']"
          @click="ir(t)"
        >
          <p class="text-xs text-gray-500 truncate">{{ t.titulo }}</p>
          <p class="text-lg font-bold tabular-nums truncate" :class="COLOR_VALOR[t.tono] ?? COLOR_VALOR.normal">
            {{ valorTexto(t) }}
          </p>
          <!-- Metas: cuánto va de la meta (lo que tiene la mitad pagada). -->
          <div v-if="t.pct != null" class="mt-1 h-1.5 bg-gray-100 rounded-full overflow-hidden">
            <div
              class="h-full rounded-full"
              :class="t.tono === 'bien' ? 'bg-green-600' : 'bg-blue-600'"
              :style="{ width: Math.max(2, Math.min(100, t.pct)) + '%' }"
            />
          </div>
          <p class="text-xs text-gray-500 mt-1 line-clamp-2">
            <span v-if="t.pct != null" class="font-semibold text-gray-700">{{ pctTexto(t.pct) }} · </span>{{ t.detalle }}
          </p>
        </component>
      </div>
    </section>
  </div>
</template>
