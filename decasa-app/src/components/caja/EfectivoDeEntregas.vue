<script setup>
// Caja del conductor (usuario, 2026-12-22), APAGADA de fábrica: el efectivo
// que el conductor cobra al entregar no entra a ninguna caja. Prendida en
// Gestión → Ajustes, aquí la tienda recibe lo que alguien trae de sus entregas
// y entra a su caja como ingreso. Sin nadie con efectivo pendiente, no sale.
import { ref, computed, onMounted } from 'vue'
import { getEfectivoDeEntregas, recibirEfectivoDeEntregas } from '@/api/caja'
import InputPesos from '@/components/common/InputPesos.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { useToast } from '@/composables/useToast'
import { TruckIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ params: { type: Object, default: () => ({}) } })
const emit = defineEmits(['recibido'])
const toast = useToast()

const personas = ref([])
const pesos = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')
const total = computed(() => personas.value.reduce((s, p) => s + Number(p.saldo || 0), 0))

async function cargar() {
  try {
    const { data } = await getEfectivoDeEntregas()
    personas.value = data?.activo ? (data.personas ?? []) : []
  } catch {
    personas.value = []
  }
}
onMounted(cargar)

const show      = ref(false)
const quien     = ref('')
const monto     = ref(0)
const notas     = ref('')
const guardando = ref(false)
const elegida   = computed(() => personas.value.find(p => String(p.usuario_id) === String(quien.value)) || null)
const opciones  = computed(() => personas.value.map(p => ({ id: p.usuario_id, nombre: p.nombre, detalle: 'Trae ' + pesos(p.saldo) })))

function abrir() {
  quien.value = personas.value.length === 1 ? personas.value[0].usuario_id : ''
  monto.value = elegida.value?.saldo ?? 0
  notas.value = ''
  show.value = true
}
function escoger(v) {
  quien.value = v
  monto.value = elegida.value?.saldo ?? 0
}

async function confirmar() {
  guardando.value = true
  try {
    const { data } = await recibirEfectivoDeEntregas(
      { usuario_id: quien.value, monto: Number(monto.value) || 0, notas: notas.value.trim() || null }, props.params)
    show.value = false
    toast.success(data?.message || 'Listo')
    await cargar()
    emit('recibido')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo registrar.')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <div v-if="personas.length" class="bg-white rounded-xl shadow-sm p-4 flex items-center justify-between gap-3">
    <div class="min-w-0">
      <p class="text-sm font-semibold text-gray-900 flex items-center gap-1.5">
        <TruckIcon class="w-4 h-4 text-blue-600 shrink-0" />
        Efectivo de entregas
      </p>
      <p class="text-xs text-gray-500 mt-0.5">
        {{ personas.length === 1 ? personas[0].nombre + ' trae' : personas.length + ' personas traen' }} {{ pesos(total) }} por entregar.
      </p>
    </div>
    <button @click="abrir" class="shrink-0 bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-3 py-2 text-xs font-semibold">
      Recibir
    </button>

    <Teleport to="body">
      <Transition name="fade">
        <div v-if="show" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="show = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
            <div>
              <p class="text-sm font-bold text-gray-900">Recibir efectivo de entregas</p>
              <p class="text-xs text-gray-500 mt-1">Lo que se cobró al entregar entra a esta caja como un ingreso.</p>
            </div>
            <fieldset class="min-w-0">
              <legend class="block text-xs font-semibold text-gray-500 mb-1.5">¿Quién lo trae? *</legend>
              <ListaEscoger :model-value="quien" @update:model-value="escoger" :opciones="opciones" etiqueta="Quién trae el efectivo" />
            </fieldset>
            <div v-if="elegida">
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuánto entrega? *</label>
              <InputPesos v-model="monto" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
              <p class="text-xs mt-1" :class="Number(monto) > Number(elegida.saldo) + 0.5 ? 'text-red-600' : 'text-gray-500'">
                Trae {{ pesos(elegida.saldo) }}.
              </p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Notas</label>
              <input v-model="notas" maxlength="1000" placeholder="Opcional (por ejemplo, gastó $20.000 en gasolina)"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>
            <div class="flex gap-3">
              <button @click="show = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="confirmar"
                :disabled="guardando || !elegida || !(Number(monto) > 0) || Number(monto) > Number(elegida?.saldo) + 0.5"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
                {{ guardando ? 'Guardando...' : 'Recibir' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
