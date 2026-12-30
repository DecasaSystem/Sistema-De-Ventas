<script setup>
/**
 * Usar en esta orden la plata que un cliente tiene a favor en otra (canceló,
 * quitó un producto, cambió por algo más barato). Usuario, 2026-12-30: "este
 * cliente tiene este saldo a favor, usar en esta orden, y que se sume a lo del
 * anticipo". El del mismo cliente sale solo y lo usa cualquiera que venda; el
 * de otra persona (la esposa) lo busca y lo usa un supervisor.
 *
 * v-model: [{ orden_id, referencia, cliente, cliente_id, a_favor, monto }].
 * Aquí no se mueve plata: se mueve al crear la orden (Services/TrasladoDeSaldo).
 */
import { ref, computed, watch } from 'vue'
import { WalletIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import { getSaldosParaUsar } from '@/api/ordenes'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import InputPesos from '@/components/common/InputPesos.vue'
import AppSpinner from '@/components/common/AppSpinner.vue'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  clienteId:  { type: Number, default: null },
  // Lo más que cabe entre todos los saldos: el total de la orden.
  tope:       { type: Number, default: 0 },
})
const emit = defineEmits(['update:modelValue'])

const auth  = useAuthStore()
const toast = useToast()
const deOtros = computed(() => auth.puede('saldo_a_favor.aplicar', auth.isSupervisor))
const pesos = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')

const delCliente = ref([])
let pedido = 0
watch(() => props.clienteId, async (id, antes) => {
  // Cambió el cliente: lo escogido era para la orden del otro.
  if (antes && id !== antes && props.modelValue.length) emit('update:modelValue', [])
  delCliente.value = []
  const n = ++pedido
  if (!id) return
  try {
    const { data } = await getSaldosParaUsar({ cliente_id: id })
    if (n !== pedido) return
    delCliente.value = data?.ordenes ?? []
    ponerAlDia()
  } catch { /* sin este dato la orden se hace igual; el servidor revisa al crear */ }
}, { immediate: true })

/** Lo que venía en el respaldo o el borrador pudo usarse mientras tanto en otra orden. */
function ponerAlDia() {
  let cambio = false
  const quedan = props.modelValue.flatMap(s => {
    if (s.cliente_id !== props.clienteId) return [s]
    const hoy = delCliente.value.find(o => o.orden_id === s.orden_id)
    if (!hoy) { cambio = true; return [] }
    if (Number(s.monto) > hoy.a_favor) { cambio = true; return [{ ...s, a_favor: hoy.a_favor, monto: hoy.a_favor }] }
    return [{ ...s, a_favor: hoy.a_favor }]
  })
  if (cambio) toast.info('El saldo a favor que se había escogido cambió: revisa cuánto se usa.')
  if (props.modelValue.length) emit('update:modelValue', quedan)
}

const usado   = (id) => props.modelValue.find(s => s.orden_id === id)
const sumaDeLosDemas = (id) => props.modelValue.reduce((t, s) => t + (s.orden_id === id ? 0 : Number(s.monto) || 0), 0)
const maximo  = (s) => Math.max(0, Math.min(Number(s.a_favor) || 0, props.tope - sumaDeLosDemas(s.orden_id)))

// Primero lo del cliente; debajo, lo de otras personas que ya se escogió.
const filas = computed(() => [
  ...delCliente.value,
  ...props.modelValue.filter(s => !delCliente.value.some(o => o.orden_id === s.orden_id)),
])
const totalCliente = computed(() => delCliente.value.reduce((t, o) => t + o.a_favor, 0))

function usar(o) {
  const cuanto = maximo(o)
  if (!(cuanto > 0)) { toast.info('La orden ya queda pagada: no cabe más saldo.'); return }
  emit('update:modelValue', [...props.modelValue, { ...o, monto: cuanto }])
  buscando.value = false
}
const quitar  = (id) => emit('update:modelValue', props.modelValue.filter(s => s.orden_id !== id))
const cambiar = (id, monto) => emit('update:modelValue',
  props.modelValue.map(s => s.orden_id === id ? { ...s, monto: Math.max(0, Number(monto) || 0) } : s))

// ── El saldo de otra persona (supervisor) ───────────────────────────────────
const buscando   = ref(false)
const texto      = ref('')
const encontrados = ref([])
const cargando   = ref(false)
const yaBusco    = ref(false)
let espera, busqueda = 0
watch(texto, (t) => {
  clearTimeout(espera)
  const n = ++busqueda
  yaBusco.value = false
  if (t.trim().length < 2) { encontrados.value = []; cargando.value = false; return }
  cargando.value = true
  espera = setTimeout(async () => {
    try {
      const { data } = await getSaldosParaUsar({ q: t.trim() })
      if (n !== busqueda) return
      encontrados.value = (data?.ordenes ?? []).filter(o => !filas.value.some(f => f.orden_id === o.orden_id))
      yaBusco.value = true
    } catch (e) {
      if (n === busqueda) toast.error(e.response?.data?.message ?? 'No se pudo buscar.')
    } finally {
      if (n === busqueda) cargando.value = false
    }
  }, 350)
})
function abrirBusqueda() {
  texto.value = ''
  encontrados.value = []
  buscando.value = !buscando.value
}
</script>

<template>
  <div v-if="filas.length || deOtros"
    :class="filas.length ? 'rounded-xl border border-blue-200 bg-blue-50 p-3 space-y-2.5' : ''">
    <div v-if="filas.length" class="flex items-start gap-2">
      <WalletIcon class="w-5 h-5 text-blue-600 shrink-0 mt-0.5" />
      <div class="min-w-0">
        <p class="text-sm font-semibold text-blue-900">
          {{ delCliente.length ? `Este cliente tiene ${pesos(totalCliente)} a favor` : 'Saldo a favor de otra persona' }}
        </p>
        <p class="text-xs text-blue-700">Lo que uses entra como parte del anticipo y sale de la otra orden al crear esta.</p>
      </div>
    </div>

    <div v-for="o in filas" :key="o.orden_id" class="bg-white rounded-lg border border-gray-200 px-3 py-2.5 space-y-2">
      <div class="flex items-center justify-between gap-2">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-gray-800">{{ pesos(o.a_favor) }} <span class="font-normal text-gray-500">en la orden {{ o.referencia }}</span></p>
          <p class="text-xs text-gray-500 truncate">
            {{ [o.cliente_id !== clienteId ? o.cliente : null, o.tienda, o.estado === 'cancelado' ? 'orden cancelada' : 'pagó de más'].filter(Boolean).join(' · ') }}
          </p>
        </div>
        <button v-if="!usado(o.orden_id)" type="button" @click="usar(o)"
          class="shrink-0 bg-blue-600 text-white rounded-lg px-3 py-2 text-xs font-semibold hover:bg-blue-700">Usar en esta orden</button>
        <button v-else type="button" @click="quitar(o.orden_id)"
          class="shrink-0 bg-gray-100 text-gray-700 rounded-lg px-3 py-2 text-xs font-semibold hover:bg-gray-200">Quitar</button>
      </div>
      <div v-if="usado(o.orden_id)">
        <label class="block text-xs mb-1" :class="usado(o.orden_id).monto > maximo(usado(o.orden_id)) + 0.5 ? 'text-red-600 font-semibold' : 'text-gray-500'">¿Cuánto se usa? (hasta {{ pesos(maximo(usado(o.orden_id))) }})</label>
        <InputPesos :model-value="usado(o.orden_id).monto" @update:model-value="cambiar(o.orden_id, $event)"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm" />
      </div>
    </div>

    <template v-if="deOtros">
      <button type="button" @click="abrirBusqueda" class="text-xs font-semibold text-blue-700 hover:underline">
        {{ buscando ? 'Cerrar' : 'Usar el saldo a favor de otra persona' }}
      </button>
      <div v-if="buscando" class="space-y-2 mt-2">
        <div class="relative">
          <MagnifyingGlassIcon class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
          <input v-model="texto" type="search" placeholder="Nombre del cliente o número de la orden"
            class="w-full rounded-lg border border-gray-300 bg-white pl-9 pr-3 py-2 text-sm" />
        </div>
        <div v-if="cargando" class="flex justify-center py-3"><AppSpinner /></div>
        <template v-else>
          <button v-for="o in encontrados" :key="o.orden_id" type="button" @click="usar(o)"
            class="w-full text-left bg-white rounded-lg border border-gray-200 px-3 py-2.5 hover:border-blue-400 flex items-center justify-between gap-2">
            <span class="min-w-0">
              <span class="block text-sm font-semibold text-gray-800 truncate">{{ o.cliente || 'Sin nombre' }}</span>
              <span class="block text-xs text-gray-500 truncate">Orden {{ [o.referencia, o.tienda].filter(Boolean).join(' · ') }}</span>
            </span>
            <span class="shrink-0 text-sm font-bold text-blue-700">{{ pesos(o.a_favor) }}</span>
          </button>
          <p v-if="yaBusco && !encontrados.length" class="text-xs text-gray-500">Nadie con ese nombre o número tiene plata a favor.</p>
        </template>
      </div>
    </template>
  </div>
</template>
