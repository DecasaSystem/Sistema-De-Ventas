<script setup>
/**
 * Costo real contra estimado (orden de producción, 2026-12-22). Lo real sale de lo que el taller
 * dijo que gastó + la mano de obra de la receta; lo estimado, del costo congelado el día de la
 * venta (o de la receta de hoy en lo de la Reserva). Por producto y pieza por pieza. El supervisor
 * cambia desde qué % se avisa.
 */
import { ref, computed, onMounted } from 'vue'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import OrdenProduccionHoja from '@/components/produccion/OrdenProduccionHoja.vue'
import { useToast } from '@/composables/useToast'
import { getCostoReal, guardarAlertaCosto } from '@/api/produccion'
import { pesos, cantidad, fechaCorta, numero } from '@/components/compras/comprasUtil'
import { hoyBogota } from '@/utils/fechas'

const toast = useToast()

const RANGOS = [
  { id: 30, label: '30 días' },
  { id: 90, label: '3 meses' },
  { id: 365, label: '1 año' },
]
const dias     = ref(90)
const vista    = ref('productos')   // productos | piezas
const datos    = ref(null)
const cargando = ref(true)
const opAbierta = ref(null)

const editandoAlerta = ref(false)
const alertaTexto    = ref('')
const guardandoAlerta = ref(false)

function desde(d) {
  const f = new Date(hoyBogota() + 'T12:00:00')
  f.setDate(f.getDate() - d)
  return f.toISOString().slice(0, 10)
}

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getCostoReal({ desde: desde(dias.value), hasta: hoyBogota() })
    datos.value = data
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cargar el costo real.')
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

function cambiarRango(d) {
  dias.value = d
  cargar()
}

const pct = (v) => v === null || v === undefined ? '—' : `${v > 0 ? '+' : ''}${String(v).replace('.', ',')} %`
function tono(v) {
  if (v === null || v === undefined) return 'bg-gray-100 text-gray-600'
  if (v > (datos.value?.alerta_pct ?? 10)) return 'bg-red-100 text-red-700'
  if (v > 0) return 'bg-amber-100 text-amber-800'
  return 'bg-green-100 text-green-700'
}

const sobreLaRaya = computed(() => (datos.value?.ordenes ?? []).filter(o => o.variacion_pct !== null && o.variacion_pct > datos.value.alerta_pct).length)

function abrirAlerta() {
  alertaTexto.value = String(datos.value.alerta_pct).replace('.', ',')
  editandoAlerta.value = true
}

async function guardarAlerta() {
  guardandoAlerta.value = true
  try {
    const { data } = await guardarAlertaCosto(numero(alertaTexto.value))
    datos.value.alerta_pct = data.alerta_pct
    editandoAlerta.value = false
    toast.success('Listo: se avisa desde ese porcentaje.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardandoAlerta.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
      <button v-for="r in RANGOS" :key="r.id" @click="cambiarRango(r.id)"
        :class="['flex-1 px-2 py-1.5 rounded-lg text-xs font-semibold transition-colors',
          dias === r.id ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500 hover:text-gray-700']">{{ r.label }}</button>
    </div>

    <AppSpinner v-if="cargando && !datos" />

    <template v-else-if="datos">
      <!-- Resumen -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-baseline justify-between gap-3">
          <p class="text-sm font-semibold text-gray-800">{{ datos.total.piezas }} {{ datos.total.piezas === 1 ? 'pieza terminada' : 'piezas terminadas' }}</p>
          <span :class="['rounded-full px-2 py-0.5 text-xs font-semibold', tono(datos.total.variacion_pct)]">{{ pct(datos.total.variacion_pct) }}</span>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <p class="text-xs text-gray-500">Estimado</p>
            <p class="text-base font-bold text-gray-800">{{ pesos(datos.total.estimado) }}</p>
          </div>
          <div>
            <p class="text-xs text-gray-500">Real</p>
            <p class="text-base font-bold text-gray-800">{{ pesos(datos.total.real) }}</p>
          </div>
        </div>
        <p class="text-xs text-gray-500">
          Real = lo que el taller dijo que gastó + la mano de obra de la receta.
          <template v-if="datos.total.sin_estimado"> {{ datos.total.sin_estimado }} sin receta para comparar.</template>
        </p>
        <div class="flex items-center justify-between gap-3 border-t border-gray-100 pt-2">
          <p class="text-xs text-gray-600">
            Avisa cuando una pieza pasa del estimado en más de <strong>{{ String(datos.alerta_pct).replace('.', ',') }} %</strong>
            <template v-if="sobreLaRaya"> · {{ sobreLaRaya }} {{ sobreLaRaya === 1 ? 'pasó' : 'pasaron' }}</template>
          </p>
          <button v-if="datos.puede_ajustar && !editandoAlerta" @click="abrirAlerta" class="shrink-0 text-xs font-semibold text-blue-600">Cambiar</button>
        </div>
        <div v-if="editandoAlerta" class="flex items-center gap-2">
          <input v-numero="'decimal'" v-model="alertaTexto" aria-label="Porcentaje para avisar"
            class="w-20 rounded-lg border border-gray-300 px-2 py-2 text-right text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          <span class="text-sm text-gray-600">%</span>
          <button @click="editandoAlerta = false" class="ml-auto bg-gray-100 text-gray-700 text-xs font-semibold rounded-lg px-3 py-2">Cancelar</button>
          <button @click="guardarAlerta" :disabled="guardandoAlerta" class="bg-blue-600 text-white text-xs font-semibold rounded-lg px-3 py-2 disabled:opacity-50 flex items-center gap-1">
            <IconoS v-if="guardandoAlerta" class="w-3.5 h-3.5 text-white" /> Guardar
          </button>
        </div>
      </div>

      <div v-if="!datos.total.piezas" class="bg-white rounded-xl shadow-sm p-6 text-center text-sm text-gray-500">
        Todavía no hay piezas con lo gastado anotado en estas fechas. Se anota al terminar el último paso
        del taller (Mis pasos) o desde la orden de producción de la pieza.
      </div>

      <template v-else>
        <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
          <button v-for="v in [{ id: 'productos', label: 'Por producto' }, { id: 'piezas', label: 'Pieza por pieza' }]" :key="v.id" @click="vista = v.id"
            :class="['flex-1 px-2 py-1.5 rounded-lg text-xs font-semibold transition-colors',
              vista === v.id ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500 hover:text-gray-700']">{{ v.label }}</button>
        </div>

        <ul v-if="vista === 'productos'" class="bg-white rounded-xl shadow-sm divide-y divide-gray-100">
          <li v-for="(r, i) in datos.por_producto" :key="i" class="px-4 py-3 flex items-center justify-between gap-3">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ r.producto }}</p>
              <p class="text-xs text-gray-500">{{ r.piezas }} {{ r.piezas === 1 ? 'pieza' : 'piezas' }} · {{ cantidad(r.unidades) }} und · real {{ pesos(r.real) }}<template v-if="r.estimado"> de {{ pesos(r.estimado) }}</template></p>
            </div>
            <span :class="['shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold', tono(r.variacion_pct)]">{{ pct(r.variacion_pct) }}</span>
          </li>
        </ul>

        <ul v-else class="bg-white rounded-xl shadow-sm divide-y divide-gray-100">
          <li v-for="o in datos.ordenes" :key="o.id">
            <button @click="opAbierta = o.id" class="w-full px-4 py-3 flex items-center justify-between gap-3 text-left hover:bg-gray-50">
              <div class="min-w-0">
                <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ o.referencia }} · {{ o.producto }}</p>
                <p class="text-xs text-gray-500 line-clamp-2">{{ fechaCorta(o.fecha) }} · {{ o.para }} · real {{ pesos(o.real) }}<template v-if="o.estimado"> de {{ pesos(o.estimado) }}</template></p>
              </div>
              <span :class="['shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold', tono(o.variacion_pct)]">{{ pct(o.variacion_pct) }}</span>
            </button>
          </li>
        </ul>
      </template>
    </template>

    <OrdenProduccionHoja v-if="opAbierta" :key="opAbierta" :produccion-id="opAbierta" @cerrar="opAbierta = null" @cambio="cargar" />
  </div>
</template>
