<script setup>
// Cierre diario de caja con arqueo (usuario, 2026-12-22): "se abre con una
// base, al cerrar se cuenta el efectivo y queda la diferencia; un día cerrado
// no se mueve". Lo esperado lo calcula el servidor (CajaController::sesion):
// base + lo que se movió en la caja desde que se abrió. Abrir o no abrir no
// frena ninguna venta.
import { ref, computed, watch } from 'vue'
import { getSesionCaja, abrirCaja, cerrarCaja, getCierresCaja } from '@/api/caja'
import InputPesos from '@/components/common/InputPesos.vue'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { LockClosedIcon, LockOpenIcon, ExclamationTriangleIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  // Los mismos parámetros que usa la pantalla de Caja (tienda o caja propia).
  params:     { type: Object, default: () => ({}) },
  puedeOperar: { type: Boolean, default: true },
})
const emit = defineEmits(['cambio'])
const toast = useToast()

const sesion   = ref(null)
const cargando = ref(true)

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getSesionCaja(props.params)
    sesion.value = data
  } catch {
    sesion.value = null
  } finally {
    cargando.value = false
  }
}

const abierta = computed(() => sesion.value?.abierta || null)
const ultimo  = computed(() => sesion.value?.ultimo_cierre || null)

const pesos = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')
const conSigno = (n) => (Number(n) < 0 ? '−' : Number(n) > 0 ? '+' : '') + pesos(Math.abs(Number(n) || 0))
const hora = (iso) => iso ? new Date(iso).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' }) : ''
const dia  = (f) => f ? new Date(f + 'T12:00:00').toLocaleDateString('es-CO', { weekday: 'short', day: 'numeric', month: 'short' }) : ''

// ── Abrir ───────────────────────────────────────────────────────────────────
const showAbrir   = ref(false)
const base        = ref(0)
const notasAbrir  = ref('')
const guardando   = ref(false)

function pedirAbrir() {
  base.value = sesion.value?.base_sugerida ?? 0
  notasAbrir.value = ''
  showAbrir.value = true
}

// Si la base no es lo que el sistema espera en el cajón, se pide decir por qué.
const difApertura = computed(() => sesion.value?.base_sugerida == null
  ? 0 : Math.round((Number(base.value) || 0) - Number(sesion.value.base_sugerida)))

async function confirmarAbrir() {
  guardando.value = true
  try {
    await abrirCaja({ base: Number(base.value) || 0, notas: notasAbrir.value.trim() || null }, props.params)
    showAbrir.value = false
    toast.success('Caja abierta')
    await cargar()
    emit('cambio')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo abrir la caja.')
  } finally {
    guardando.value = false
  }
}

// ── Cerrar ──────────────────────────────────────────────────────────────────
const showCerrar  = ref(false)
const contado     = ref('')
const notasCerrar = ref('')

function pedirCerrar() {
  contado.value = ''
  notasCerrar.value = ''
  showCerrar.value = true
}

const yaContado  = computed(() => contado.value !== '' && contado.value !== null)
const diferencia = computed(() => yaContado.value ? Math.round((Number(contado.value) || 0) - Number(abierta.value?.esperado || 0)) : 0)
const faltaNota  = computed(() => yaContado.value && Math.abs(diferencia.value) >= 1 && !notasCerrar.value.trim())

async function confirmarCerrar() {
  guardando.value = true
  try {
    const { data } = await cerrarCaja({ contado: Number(contado.value) || 0, notas: notasCerrar.value.trim() || null }, props.params)
    showCerrar.value = false
    toast.success(Math.abs(data?.diferencia || 0) >= 1
      ? `Caja cerrada con ${conSigno(data.diferencia)} de diferencia`
      : 'Caja cerrada: cuadró')
    await cargar()
    if (verCierres.value) await traerCierres()
    emit('cambio')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cerrar la caja.')
  } finally {
    guardando.value = false
  }
}

// ── Cierres anteriores ──────────────────────────────────────────────────────
const verCierres      = ref(false)
const cierres         = ref(null)
const cargandoCierres = ref(false)

async function traerCierres() {
  cargandoCierres.value = true
  try {
    const { data } = await getCierresCaja(props.params)
    cierres.value = data
  } catch {
    cierres.value = []
  } finally {
    cargandoCierres.value = false
  }
}
async function alternarCierres() {
  verCierres.value = !verCierres.value
  if (verCierres.value && cierres.value === null) await traerCierres()
}

// Al final: con immediate corre ya, y necesita las variables de arriba.
watch(() => JSON.stringify(props.params), () => { cierres.value = null; verCierres.value = false; cargar() }, { immediate: true })
defineExpose({ cargar })
</script>

<template>
  <div v-if="cargando" class="bg-white rounded-xl shadow-sm p-4 flex justify-center"><IconoS class="w-6 h-6 text-blue-500" /></div>

  <div v-else-if="sesion?.disponible" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <!-- Abierta -->
    <template v-if="abierta">
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-gray-900 flex items-center gap-1.5">
            <LockOpenIcon class="w-4 h-4 text-green-600 shrink-0" />
            Caja abierta
          </p>
          <p class="text-xs text-gray-500 mt-0.5">
            {{ abierta.de_otro_dia ? dia(abierta.fecha) + ', ' : 'Desde las ' }}{{ hora(abierta.abierta_at) }}
            <span v-if="abierta.abierta_por">· {{ abierta.abierta_por }}</span>
            · base {{ pesos(abierta.base) }}
          </p>
        </div>
        <div class="text-right shrink-0">
          <p class="text-[11px] text-gray-500">Debería haber</p>
          <p class="text-base font-bold text-gray-900">{{ pesos(abierta.esperado) }}</p>
        </div>
      </div>
      <p v-if="abierta.de_otro_dia" class="flex gap-1.5 text-xs text-amber-800 bg-amber-50 rounded-lg px-2.5 py-2">
        <ExclamationTriangleIcon class="w-4 h-4 shrink-0" />
        La caja quedó abierta desde el {{ dia(abierta.fecha) }}: ciérrala contando lo que hay.
      </p>
      <button v-if="puedeOperar" @click="pedirCerrar"
        class="w-full bg-blue-600 hover:bg-blue-700 text-white rounded-lg py-2.5 text-sm font-semibold flex items-center justify-center gap-2">
        <LockClosedIcon class="w-4 h-4" /> Cerrar caja y contar
      </button>
    </template>

    <!-- Cerrada -->
    <template v-else>
      <div class="flex items-center justify-between gap-3">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-gray-900 flex items-center gap-1.5">
            <LockClosedIcon class="w-4 h-4 text-gray-500 shrink-0" />
            Caja cerrada
          </p>
          <p class="text-xs text-gray-500 mt-0.5">
            <template v-if="ultimo">
              Último cierre {{ dia(ultimo.fecha) }}, {{ hora(ultimo.cerrada_at) }} · contado {{ pesos(ultimo.contado) }}
              <span v-if="Math.abs(ultimo.diferencia) >= 1" :class="ultimo.diferencia < 0 ? 'text-red-600' : 'text-amber-700'">
                ({{ conSigno(ultimo.diferencia) }})
              </span>
            </template>
            <template v-else>Ábrela con el efectivo que hay en el cajón; al final del día se cuenta.</template>
          </p>
        </div>
        <button v-if="puedeOperar" @click="pedirAbrir"
          class="shrink-0 bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-3 py-2 text-xs font-semibold">
          Abrir caja
        </button>
      </div>
    </template>

    <button v-if="ultimo || abierta" @click="alternarCierres"
      class="w-full flex items-center justify-between text-xs font-semibold text-gray-500 pt-2 border-t border-gray-100">
      Cierres anteriores
      <ChevronDownIcon class="w-4 h-4 transition-transform" :class="verCierres ? 'rotate-180' : ''" />
    </button>
    <div v-if="verCierres" class="space-y-1.5">
      <div v-if="cargandoCierres" class="flex justify-center py-2"><IconoS class="w-6 h-6 text-blue-500" /></div>
      <template v-else>
        <div v-for="c in (cierres || []).filter(x => !x.abierta)" :key="c.id"
          class="flex items-start justify-between gap-2 text-xs border border-gray-100 rounded-lg px-2.5 py-2">
          <div class="min-w-0">
            <p class="font-semibold text-gray-800">{{ dia(c.fecha) }}</p>
            <p class="text-gray-500">
              Base {{ pesos(c.base) }} · esperado {{ pesos(c.esperado) }} · contado {{ pesos(c.contado) }}
            </p>
            <p v-if="c.notas_cierre" class="text-gray-500 italic break-words">{{ c.notas_cierre }}</p>
            <p class="text-gray-400">{{ c.cerrada_por }}</p>
          </div>
          <span class="shrink-0 rounded-full px-2 py-0.5 font-semibold"
            :class="Math.abs(c.diferencia) < 1 ? 'bg-green-100 text-green-700' : c.diferencia < 0 ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800'">
            {{ Math.abs(c.diferencia) < 1 ? 'Cuadró' : conSigno(c.diferencia) }}
          </span>
        </div>
        <p v-if="!(cierres || []).some(x => !x.abierta)" class="text-xs text-gray-400 text-center py-1">Todavía no hay cierres.</p>
      </template>
    </div>

    <!-- Hoja: abrir -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="showAbrir" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="showAbrir = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
            <div>
              <p class="text-sm font-bold text-gray-900">Abrir caja</p>
              <p class="text-xs text-gray-500 mt-1">Cuenta el efectivo que hay en el cajón antes de empezar.</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Base (efectivo con que arranca) *</label>
              <InputPesos v-model="base" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
              <p v-if="sesion?.base_sugerida != null" class="text-xs mt-1"
                :class="Math.abs(difApertura) >= 1 ? 'text-amber-700' : 'text-gray-500'">
                Según el último cierre deberían ser {{ pesos(sesion.base_sugerida) }}<template v-if="Math.abs(difApertura) >= 1">: hay {{ conSigno(difApertura) }} de diferencia.</template><template v-else>.</template>
              </p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Notas{{ Math.abs(difApertura) >= 1 ? ' *' : '' }}</label>
              <input v-model="notasAbrir" maxlength="1000"
                :placeholder="Math.abs(difApertura) >= 1 ? 'Por qué la base es distinta' : 'Opcional'"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>
            <div class="flex gap-3">
              <button @click="showAbrir = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="confirmarAbrir" :disabled="guardando || (Math.abs(difApertura) >= 1 && !notasAbrir.trim())"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
                {{ guardando ? 'Guardando...' : 'Abrir' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: cerrar -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="showCerrar" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="showCerrar = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
            <div>
              <p class="text-sm font-bold text-gray-900">Cerrar caja</p>
              <p class="text-xs text-gray-500 mt-1">
                Cuenta el efectivo que hay. Lo cerrado queda fijo: una corrección después entra en la próxima apertura.
              </p>
            </div>
            <div class="grid grid-cols-3 gap-2 text-center">
              <div class="bg-gray-50 rounded-lg p-2">
                <p class="text-[11px] text-gray-500">Base</p>
                <p class="text-sm font-semibold text-gray-800">{{ pesos(abierta?.base) }}</p>
              </div>
              <div class="bg-gray-50 rounded-lg p-2">
                <p class="text-[11px] text-gray-500">Movimientos</p>
                <p class="text-sm font-semibold text-gray-800">{{ conSigno(abierta?.movido) }}</p>
              </div>
              <div class="bg-gray-50 rounded-lg p-2">
                <p class="text-[11px] text-gray-500">Debería haber</p>
                <p class="text-sm font-bold text-gray-900">{{ pesos(abierta?.esperado) }}</p>
              </div>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuánto efectivo hay? *</label>
              <InputPesos v-model="contado" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
              <p v-if="yaContado" class="text-xs mt-1 font-semibold"
                :class="Math.abs(diferencia) < 1 ? 'text-green-700' : diferencia < 0 ? 'text-red-600' : 'text-amber-700'">
                {{ Math.abs(diferencia) < 1 ? 'Cuadra.' : (diferencia < 0 ? 'Faltan ' : 'Sobran ') + pesos(Math.abs(diferencia)) + '.' }}
              </p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Notas{{ yaContado && Math.abs(diferencia) >= 1 ? ' *' : '' }}</label>
              <input v-model="notasCerrar" maxlength="1000"
                :placeholder="yaContado && Math.abs(diferencia) >= 1 ? 'Qué pasó con la diferencia' : 'Opcional'"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
              <p v-if="yaContado && Math.abs(diferencia) >= 1" class="text-xs text-gray-500 mt-1">Se avisa a los supervisores.</p>
            </div>
            <div class="flex gap-3">
              <button @click="showCerrar = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="confirmarCerrar" :disabled="guardando || !yaContado || faltaNota"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
                {{ guardando ? 'Guardando...' : 'Cerrar caja' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
