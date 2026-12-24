<script setup>
/**
 * Lo general del costo, en Tarifas (usuario, 2026-12-04):
 * - Desperdicio (% de los materiales) e indirectos (% del costo): al guardar se recalculan
 *   todas las recetas y queda en el historial de cada una. De fábrica en 0 %.
 * - Factor de las restauraciones: el precio sugerido de una restauración = costo × factor
 *   (antes era un ×1,8 fijo).
 * - Los últimos cambios del valor por hora de cada oficio y cuántas recetas movieron.
 */
import { ref, computed } from 'vue'
import { guardarExtrasCostos, guardarFactores, guardarReglasCotizador } from '@/api/configuracion'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { useCostos } from './useCostos'

const emit = defineEmits(['fichas-cambiaron'])
const toast = useToast()
const { ajustesCostos, factorVenta, formatPeso, nombreCargo } = useCostos()

// ── Desperdicio e indirectos ─────────────────────────────────────────────────
const editDesp = ref(null)
const editInd  = ref(null)
const desp = computed({ get: () => editDesp.value ?? String(ajustesCostos.value.pct_desperdicio), set: v => { editDesp.value = v } })
const ind  = computed({ get: () => editInd.value ?? String(ajustesCostos.value.pct_indirectos), set: v => { editInd.value = v } })
const cambioExtras = computed(() => editDesp.value !== null || editInd.value !== null)
const guardandoExtras = ref(false)
const n = (v) => parseFloat(String(v).replace(',', '.'))

// Ejemplo con un mueble de $600.000 en materiales y $400.000 de mano de obra
const ejemplo = computed(() => {
  const pd = n(desp.value) || 0, pi = n(ind.value) || 0
  const d = 600000 * pd / 100
  return 600000 + d + 400000 + (600000 + d + 400000) * pi / 100
})

async function guardarExtras() {
  const pd = n(desp.value), pi = n(ind.value)
  if (!(pd >= 0 && pd <= 100) || !(pi >= 0 && pi <= 100)) { toast.error('Los porcentajes van de 0 a 100.'); return }
  if (!await confirmar('Se van a recalcular todas las recetas con estos porcentajes. ¿Seguir?', { titulo: '¿Recalcular todas las recetas?', boton: 'Recalcular', tono: 'aviso' })) return
  guardandoExtras.value = true
  try {
    const { data } = await guardarExtrasCostos({ pct_desperdicio: pd, pct_indirectos: pi })
    ajustesCostos.value = { ...ajustesCostos.value, pct_desperdicio: Number(data.pct_desperdicio) || 0, pct_indirectos: Number(data.pct_indirectos) || 0 }
    editDesp.value = null
    editInd.value = null
    toast.success(data.fichas_afectadas
      ? `Guardado · ${data.fichas_afectadas} recetas cambiaron (${data.impacto_total >= 0 ? '+' : ''}${formatPeso(data.impacto_total)} en total)`
      : 'Guardado · ninguna receta cambió')
    if (data.fichas_afectadas) emit('fichas-cambiaron')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardandoExtras.value = false
  }
}

// ── Factor de restauraciones ─────────────────────────────────────────────────
const editRest = ref(null)
const rest = computed({ get: () => editRest.value ?? String(ajustesCostos.value.factor_venta_restauracion), set: v => { editRest.value = v } })
const guardandoRest = ref(false)

async function guardarRest() {
  const f = n(rest.value)
  if (!(f >= 1 && f <= 10)) { toast.error('El factor debe estar entre 1 y 10.'); return }
  guardandoRest.value = true
  try {
    const { data } = await guardarFactores({ factor_venta_sugerido: factorVenta.value, factor_venta_restauracion: f })
    ajustesCostos.value = { ...ajustesCostos.value, factor_venta_restauracion: Number(data.factor_venta_restauracion) }
    editRest.value = null
    toast.success('Factor de restauraciones guardado')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar el factor.')
  } finally {
    guardandoRest.value = false
  }
}

// ── Reglas del negocio para el cotizador ─────────────────────────────────────
// Fase 5: antes estaban escritas en el código y eran las de Decasa ("comedores y
// sillas por separado"…). Cada empresa escribe las suyas; un renglón = una regla.
const editReglas = ref(null)
const reglas = computed({ get: () => editReglas.value ?? ajustesCostos.value.reglas_cotizador ?? '', set: v => { editReglas.value = v } })
const guardandoReglas = ref(false)
const cuantasReglas = computed(() => reglas.value.split('\n').filter(l => l.trim()).length)

async function guardarReglas() {
  guardandoReglas.value = true
  try {
    const { data } = await guardarReglasCotizador(reglas.value)
    ajustesCostos.value = { ...ajustesCostos.value, reglas_cotizador: data.reglas_cotizador ?? '' }
    editReglas.value = null
    toast.success('Reglas del cotizador guardadas')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudieron guardar las reglas.')
  } finally {
    guardandoReglas.value = false
  }
}

const verHistorial = ref(false)
const fecha = (iso) => new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })
</script>

<template>
  <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h2 class="text-sm font-semibold text-gray-800">Desperdicio e indirectos</h2>
      <p class="text-xs text-gray-500 mt-0.5">
        Se suman al costo de todas las recetas y del cotizador. El desperdicio es % de los materiales (cada receta puede tener el suyo);
        los indirectos (transporte, luz, arriendo…) son % de todo el costo.
      </p>
    </div>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label for="pct-desp" class="block text-xs font-medium text-gray-600 mb-1">Desperdicio</label>
        <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
          <input v-numero="'decimal'" id="pct-desp" v-model="desp" type="text" class="w-full min-w-0 px-3 py-2 text-sm text-right rounded-lg focus:outline-none" />
          <span class="pr-3 text-sm text-gray-400">%</span>
        </div>
      </div>
      <div>
        <label for="pct-ind" class="block text-xs font-medium text-gray-600 mb-1">Indirectos</label>
        <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
          <input v-numero="'decimal'" id="pct-ind" v-model="ind" type="text" class="w-full min-w-0 px-3 py-2 text-sm text-right rounded-lg focus:outline-none" />
          <span class="pr-3 text-sm text-gray-400">%</span>
        </div>
      </div>
    </div>
    <div class="flex items-center gap-3">
      <p class="flex-1 text-xs text-gray-500">
        {{ formatPeso(600000) }} de materiales + {{ formatPeso(400000) }} de mano de obra cuestan
        <strong class="text-gray-800">{{ formatPeso(ejemplo) }}</strong>
      </p>
      <button v-if="cambioExtras" @click="guardarExtras" :disabled="guardandoExtras"
        class="px-3 py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50">
        {{ guardandoExtras ? 'Recalculando…' : 'Guardar' }}
      </button>
    </div>
  </section>

  <section class="bg-white rounded-xl shadow-sm p-4">
    <h2 class="text-sm font-semibold text-gray-800">Precio sugerido de las restauraciones</h2>
    <p class="text-xs text-gray-500 mt-0.5">El cotizador arma la receta de la restauración y sugiere cobrar el costo × este factor.</p>
    <div class="flex items-center gap-3 mt-3">
      <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
        <span class="pl-3 text-sm text-gray-400">×</span>
        <input v-numero="'decimal'" v-model="rest" type="text" aria-label="Factor de restauraciones" class="w-16 px-2 py-2 text-sm rounded-lg focus:outline-none" />
      </div>
      <p class="flex-1 text-xs text-gray-500">
        Una restauración que cuesta {{ formatPeso(200000) }} se sugiere a
        <strong class="text-gray-800">{{ formatPeso(200000 * (n(rest) || 0)) }}</strong>
      </p>
      <button v-if="editRest !== null" @click="guardarRest" :disabled="guardandoRest"
        class="px-3 py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50">
        {{ guardandoRest ? 'Guardando…' : 'Guardar' }}
      </button>
    </div>
  </section>

  <section class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h2 class="text-sm font-semibold text-gray-800">Reglas del negocio para el cotizador</h2>
      <p class="text-xs text-gray-500 mt-0.5">
        Lo que el cotizador de IA tiene que respetar al armar una receta. Un renglón por regla.
        Vale para las cotizaciones que se pidan desde ahora; no cambia ningún costo guardado.
      </p>
    </div>
    <textarea v-model="reglas" rows="5" maxlength="3000" aria-label="Reglas del negocio para el cotizador"
      placeholder="Ej.: Las mesas y las sillas se venden por separado: si piden un comedor, la receta es solo la mesa."
      class="w-full px-3 py-2 text-sm rounded-lg border border-gray-300 focus:outline-none focus:ring-2 focus:ring-blue-500"></textarea>
    <div class="flex items-center gap-3">
      <p class="flex-1 text-xs text-gray-500">
        {{ cuantasReglas ? `${cuantasReglas} ${cuantasReglas === 1 ? 'regla' : 'reglas'}` : 'Sin reglas propias' }}
      </p>
      <button v-if="editReglas !== null" @click="guardarReglas" :disabled="guardandoReglas"
        class="px-3 py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50">
        {{ guardandoReglas ? 'Guardando…' : 'Guardar' }}
      </button>
    </div>
  </section>

  <section v-if="ajustesCostos.historial_tarifas.length" class="bg-white rounded-xl shadow-sm overflow-hidden">
    <button @click="verHistorial = !verHistorial" :aria-expanded="verHistorial"
      class="w-full flex items-center justify-between px-4 py-3 text-left hover:bg-gray-50">
      <span class="text-sm font-semibold text-gray-800">Cambios del incentivo por hora</span>
      <span class="text-xs text-gray-400">{{ verHistorial ? 'Ocultar' : `Ver (${ajustesCostos.historial_tarifas.length})` }}</span>
    </button>
    <ul v-if="verHistorial" class="divide-y divide-gray-100 border-t border-gray-100">
      <li v-for="h in ajustesCostos.historial_tarifas" :key="h.id" class="px-4 py-2">
        <p class="text-sm text-gray-800">
          {{ nombreCargo(h.cargo) }}: {{ formatPeso(h.antes) }} → <strong>{{ formatPeso(h.despues) }}</strong> la hora
        </p>
        <p class="text-xs text-gray-500">
          {{ h.fichas_afectadas }} {{ h.fichas_afectadas === 1 ? 'receta cambió' : 'recetas cambiaron' }}
          <template v-if="h.impacto_total"> ({{ h.impacto_total > 0 ? '+' : '' }}{{ formatPeso(h.impacto_total) }})</template>
          · {{ fecha(h.fecha) }}<template v-if="h.usuario"> · {{ h.usuario }}</template>
        </p>
      </li>
    </ul>
  </section>
</template>
