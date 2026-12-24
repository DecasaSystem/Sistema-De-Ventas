<script setup>
/**
 * Simulador de costos (usuario, 2026-12-04, mejora 12): "¿qué pasa si la espuma sube 10 % y
 * el tapicero pasa a $X la hora?". No cambia nada: el servidor recalcula las recetas en
 * memoria con la misma cuenta de siempre y dice cuánto sube cada una y cuáles quedarían
 * con margen bajo o a pérdida.
 */
import { ref, computed, onMounted } from 'vue'
import { PlusIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { simularCostos } from '@/api/configuracion'
import { useToast } from '@/composables/useToast'
import IconoS from '@/components/common/IconoS.vue'
import PickerMaterial from './PickerMaterial.vue'
import { useCostos } from './useCostos'

const emit = defineEmits(['abrir'])
const toast = useToast()
const { salarios, cargarTarifas, ajustesCostos, formatPeso, formatFactor, nombreCargo, COLOR_MARGEN, TEXTO_MARGEN } = useCostos()
onMounted(() => cargarTarifas())

const materiales = ref([])   // [{ id, nombre, precio_unitario, pct, precio }]
const cargos     = ref([])   // [{ cargo, pct }]
const todosPct   = ref('')
const desp       = ref('')
const ind        = ref('')
const picker     = ref(false)
const cargoNuevo = ref('')

const n = (v) => { const x = parseFloat(String(v ?? '').replace(',', '.')); return Number.isFinite(x) ? x : null }

function agregarMaterial(m) {
  if (!materiales.value.some(x => x.id === m.id)) materiales.value.push({ id: m.id, nombre: m.nombre, precio_unitario: Number(m.precio_unitario) || 0, pct: '10' })
  picker.value = false
}
function agregarCargo() {
  if (cargoNuevo.value && !cargos.value.some(c => c.cargo === cargoNuevo.value)) cargos.value.push({ cargo: cargoNuevo.value, pct: '10' })
  cargoNuevo.value = ''
}
const cargosLibres = computed(() => salarios.value.filter(s => !cargos.value.some(c => c.cargo === s.cargo)))

const hayAlgo = computed(() => materiales.value.length || cargos.value.length || n(todosPct.value) || n(desp.value) !== null || n(ind.value) !== null)

const resultado = ref(null)
const calculando = ref(false)
const soloMalos = ref(false)

async function simular() {
  calculando.value = true
  try {
    const { data } = await simularCostos({
      materiales: materiales.value.map(m => ({ id: m.id, pct: n(m.pct) ?? 0 })),
      cargos:     cargos.value.map(c => ({ cargo: c.cargo, pct: n(c.pct) ?? 0 })),
      ...(n(todosPct.value) ? { materiales_pct: n(todosPct.value) } : {}),
      ...(n(desp.value) !== null ? { pct_desperdicio: n(desp.value) } : {}),
      ...(n(ind.value) !== null ? { pct_indirectos: n(ind.value) } : {}),
    })
    resultado.value = data
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo simular.')
  } finally {
    calculando.value = false
  }
}

function limpiar() {
  materiales.value = []; cargos.value = []; todosPct.value = ''; desp.value = ''; ind.value = ''; resultado.value = null
}

const lista = computed(() => {
  const f = resultado.value?.fichas ?? []
  return soloMalos.value ? f.filter(x => x.nivel_despues && x.nivel_despues !== 'ok' && x.nivel_despues !== x.nivel_antes) : f
})
const signo = (v) => (v > 0 ? '+' : '') + formatPeso(v)
</script>

<template>
  <div class="space-y-4">
    <p class="text-xs text-gray-500 px-1">Prueba cambios de precios sin tocar nada. Las recetas, los materiales y las tarifas quedan igual.</p>

    <!-- Materiales -->
    <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-semibold text-gray-800">Materiales</h2>
        <button @click="picker = true" class="flex items-center gap-1 text-xs font-semibold text-blue-600 hover:text-blue-800">
          <PlusIcon class="w-3.5 h-3.5" />Material
        </button>
      </div>
      <div v-for="(m, i) in materiales" :key="m.id" class="flex items-center gap-2">
        <div class="flex-1 min-w-0">
          <p class="text-sm text-gray-800 truncate">{{ m.nombre }}</p>
          <p class="text-xs text-gray-400">hoy {{ formatPeso(m.precio_unitario) }} → {{ formatPeso(m.precio_unitario * (1 + (n(m.pct) ?? 0) / 100)) }}</p>
        </div>
        <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
          <input v-numero.negativo="'decimal'" v-model="m.pct" type="text" inputmode="decimal" :aria-label="`Cuánto sube ${m.nombre}`" class="w-14 px-2 py-1.5 text-sm text-right rounded-lg focus:outline-none" />
          <span class="pr-2 text-sm text-gray-400">%</span>
        </div>
        <button @click="materiales.splice(i, 1)" class="p-1 text-gray-400 hover:text-red-600" :aria-label="`Quitar ${m.nombre}`"><XMarkIcon class="w-4 h-4" /></button>
      </div>
      <div class="flex items-center justify-between gap-2 pt-1 border-t border-gray-100">
        <label for="sim-todos" class="text-xs text-gray-600">Todos los materiales suben</label>
        <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
          <input v-numero.negativo="'decimal'" id="sim-todos" v-model="todosPct" type="text" inputmode="decimal" placeholder="0" class="w-14 px-2 py-1.5 text-sm text-right rounded-lg focus:outline-none" />
          <span class="pr-2 text-sm text-gray-400">%</span>
        </div>
      </div>
    </section>

    <!-- Oficios -->
    <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <h2 class="text-sm font-semibold text-gray-800">Incentivo por hora</h2>
      <div v-for="(c, i) in cargos" :key="c.cargo" class="flex items-center gap-2">
        <p class="flex-1 text-sm text-gray-800">{{ nombreCargo(c.cargo) }}</p>
        <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
          <input v-numero.negativo="'decimal'" v-model="c.pct" type="text" inputmode="decimal" :aria-label="`Cuánto sube ${nombreCargo(c.cargo)}`" class="w-14 px-2 py-1.5 text-sm text-right rounded-lg focus:outline-none" />
          <span class="pr-2 text-sm text-gray-400">%</span>
        </div>
        <button @click="cargos.splice(i, 1)" class="p-1 text-gray-400 hover:text-red-600" :aria-label="`Quitar ${nombreCargo(c.cargo)}`"><XMarkIcon class="w-4 h-4" /></button>
      </div>
      <select v-if="cargosLibres.length" v-model="cargoNuevo" @change="agregarCargo" aria-label="Agregar oficio"
        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-600 focus:outline-none focus:ring-2 focus:ring-blue-500">
        <option value="">+ Agregar oficio…</option>
        <option v-for="s in cargosLibres" :key="s.cargo" :value="s.cargo">{{ nombreCargo(s.cargo) }}</option>
      </select>
    </section>

    <!-- Generales -->
    <section class="bg-white rounded-xl shadow-sm p-4 grid grid-cols-2 gap-3">
      <div>
        <label for="sim-desp" class="block text-xs font-medium text-gray-600 mb-1">Desperdicio general</label>
        <input v-numero="'decimal'" id="sim-desp" v-model="desp" type="text" :placeholder="`hoy ${ajustesCostos.pct_desperdicio} %`"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </div>
      <div>
        <label for="sim-ind" class="block text-xs font-medium text-gray-600 mb-1">Indirectos</label>
        <input v-numero="'decimal'" id="sim-ind" v-model="ind" type="text" :placeholder="`hoy ${ajustesCostos.pct_indirectos} %`"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </div>
    </section>

    <div class="flex gap-2">
      <button @click="limpiar" class="px-4 py-2.5 rounded-lg bg-gray-100 text-gray-700 text-sm font-semibold hover:bg-gray-200">Limpiar</button>
      <button @click="simular" :disabled="!hayAlgo || calculando"
        class="flex-1 flex items-center justify-center gap-2 py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
        <IconoS v-if="calculando" class="w-4 h-4" />{{ calculando ? 'Calculando…' : 'Simular' }}
      </button>
    </div>

    <!-- Resultado -->
    <template v-if="resultado">
      <section class="bg-white rounded-xl shadow-sm p-4 space-y-2">
        <p class="text-xs text-gray-500">Si pasara esto</p>
        <p class="text-sm text-gray-800">
          <strong>{{ resultado.resumen.cambian }}</strong> de {{ resultado.resumen.recetas }} recetas cambian.
          Todas juntas pasan de {{ formatPeso(resultado.resumen.costo_antes) }} a
          <strong>{{ formatPeso(resultado.resumen.costo_despues) }}</strong>
          ({{ resultado.resumen.pct > 0 ? '+' : '' }}{{ resultado.resumen.pct }} %).
        </p>
        <div class="flex flex-wrap gap-2">
          <span v-if="resultado.resumen.pasan_a_perdida" class="text-xs font-semibold rounded-full px-2 py-0.5 bg-red-100 text-red-700">
            {{ resultado.resumen.pasan_a_perdida }} quedarían a pérdida
          </span>
          <span v-if="resultado.resumen.pasan_a_bajo" class="text-xs font-semibold rounded-full px-2 py-0.5 bg-amber-100 text-amber-800">
            {{ resultado.resumen.pasan_a_bajo }} quedarían bajo {{ formatFactor(resultado.resumen.factor_venta) }}
          </span>
        </div>
        <label v-if="resultado.resumen.pasan_a_perdida || resultado.resumen.pasan_a_bajo" class="flex items-center gap-2 text-xs text-gray-600 pt-1">
          <input v-model="soloMalos" type="checkbox" class="rounded" />Ver solo las que empeoran de margen
        </label>
      </section>

      <p v-if="!lista.length" class="text-center py-6 text-sm text-gray-400">Ninguna receta cambia con esto.</p>
      <div v-else class="bg-white rounded-xl shadow-sm divide-y divide-gray-100 overflow-hidden">
        <button v-for="f in lista" :key="f.id" @click="emit('abrir', f.id)" class="w-full flex items-center gap-3 px-3 py-3 hover:bg-gray-50 text-left">
          <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-gray-800 truncate">{{ f.nombre }}</p>
            <p class="text-xs text-gray-500 tabular-nums">
              {{ formatPeso(f.costo_antes) }} → {{ formatPeso(f.costo_despues) }}
              <template v-if="f.precio"> · venta {{ formatPeso(f.precio) }}</template>
            </p>
          </div>
          <div class="text-right flex-shrink-0">
            <p :class="['text-sm font-semibold tabular-nums', f.diferencia > 0 ? 'text-red-600' : 'text-green-700']">{{ signo(f.diferencia) }}</p>
            <span v-if="f.nivel_despues" :class="['text-[11px] font-semibold rounded-full px-1.5', COLOR_MARGEN[f.nivel_despues]]">
              {{ TEXTO_MARGEN[f.nivel_despues] }}
            </span>
          </div>
        </button>
      </div>
    </template>

    <PickerMaterial v-if="picker" titulo="Material a simular" subtitulo="Escoge un material del catálogo"
      @elegir="agregarMaterial" @cerrar="picker = false" />
  </div>
</template>
