<script setup>
/**
 * Reportes → Tablero: los números del negocio en una pantalla.
 *
 * Antes salían en el Inicio (2026-12-22). El usuario los pasó aquí el
 * 2026-12-23 ("eso va en reportes"): lo de la tienda y lo general lo ve solo
 * quien tiene Reportes; lo de cada vendedor está en sus estadísticas. Todo sale
 * del servidor (TableroDireccion), con la misma cuenta de cada módulo. Cada
 * tarjeta trae `ayuda` (cómo se calcula): se abre con el botón "?".
 */
import { ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import api from '@/api'
import { pesos } from '@/utils/pesos'
import AppSpinner from '@/components/common/AppSpinner.vue'
import ResumenPorCorreo from './ResumenPorCorreo.vue'

const router = useRouter()
const secciones = ref([])
const cargando = ref(true)
const error = ref(false)
const abierta = ref(null)   // clave de la tarjeta con la ayuda abierta

async function cargar() {
  cargando.value = true
  error.value = false
  try {
    const { data } = await api.get('/reportes/tablero')
    secciones.value = data?.secciones ?? []
  } catch {
    error.value = true
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

const COLOR_VALOR = {
  normal:  'text-gray-900',
  bien:    'text-green-700',
  aviso:   'text-amber-700',
  peligro: 'text-red-600',
}

const numero = (v, dec = 0) => new Intl.NumberFormat('es-CO', { maximumFractionDigits: dec }).format(v)

function valorTexto(t) {
  if (t.formato === 'pesos') return pesos(t.valor)
  if (t.formato === 'porcentaje') return numero(t.valor, 1) + ' %'
  return numero(t.valor)
}

function ir(t) {
  if (t.ir) router.push(t.ir)
}

function alternarAyuda(t) {
  abierta.value = abierta.value === t.clave ? null : t.clave
}
</script>

<template>
  <AppSpinner v-if="cargando" />
  <div v-else-if="error" class="bg-white rounded-xl shadow-sm p-4 text-sm text-gray-600 space-y-2">
    <p>No se pudo cargar el tablero.</p>
    <button type="button" class="text-xs font-semibold text-blue-600" @click="cargar">Intentar otra vez</button>
  </div>
  <div v-else class="space-y-5">
    <div class="flex items-start justify-between gap-3">
      <p class="text-xs text-gray-500 px-1">Cómo va el negocio hoy. Toca <span class="font-semibold">?</span> en una tarjeta para ver cómo se calcula.</p>
      <ResumenPorCorreo />
    </div>
    <section v-for="s in secciones" :key="s.clave" class="space-y-2">
      <h3 class="text-xs font-semibold text-gray-500 uppercase tracking-wide px-1">{{ s.titulo }}</h3>
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div
          v-for="t in s.tarjetas"
          :key="t.clave"
          class="bg-white rounded-xl shadow-sm min-w-0 relative"
          :class="t.pct != null || abierta === t.clave ? 'col-span-2' : ''"
        >
          <component
            :is="t.ir ? 'button' : 'div'"
            type="button"
            class="w-full text-left p-3 rounded-xl"
            :class="t.ir ? 'hover:bg-blue-50 transition-colors' : ''"
            @click="ir(t)"
          >
            <p class="text-xs text-gray-500 truncate" :class="t.ayuda ? 'pr-7' : ''">{{ t.titulo }}</p>
            <p class="text-base font-bold tabular-nums truncate" :class="COLOR_VALOR[t.tono] ?? COLOR_VALOR.normal">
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
              <span v-if="t.pct != null" class="font-semibold text-gray-700">{{ numero(t.pct, 1) }} % · </span>{{ t.detalle }}
            </p>
          </component>
          <button
            v-if="t.ayuda"
            type="button"
            class="absolute top-1.5 right-1.5 w-7 h-7 rounded-full text-xs font-bold text-gray-500 hover:bg-gray-100"
            :aria-label="`Cómo se calcula: ${t.titulo}`"
            :aria-expanded="abierta === t.clave"
            @click.stop="alternarAyuda(t)"
          >?</button>
          <p v-if="abierta === t.clave" class="px-3 pb-3 -mt-1 text-xs text-gray-600 leading-snug border-t border-gray-100 pt-2">
            {{ t.ayuda }}
          </p>
        </div>
      </div>
    </section>
  </div>
</template>
