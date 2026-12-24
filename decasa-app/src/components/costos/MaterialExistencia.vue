<script setup>
/**
 * Hoja de un material con existencias: anotar una entrada, una salida o un conteo, cambiar el
 * mínimo, ver qué tiene apartado el taller y el libro de movimientos (auditoría ERP, Fase 2).
 * Las cuentas (costo promedio, saldo) las hace el servidor.
 */
import { ref, computed, onMounted } from 'vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { getMovimientosMaterial, moverMaterial, configurarExistencias } from '@/api/materiales'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import InputPesos from '@/components/common/InputPesos.vue'
import IconoS from '@/components/common/IconoS.vue'
import { useCostos } from './useCostos'

const props = defineProps({ material: { type: Object, required: true } })
const emit  = defineEmits(['cerrar', 'cambio'])

const toast = useToast()
const { formatPeso, formatCantidad } = useCostos()

const mat         = ref({ ...props.material })
const movimientos = ref([])
const apartado    = ref([])
const cargando    = ref(true)
const guardando   = ref(false)

const unidad = computed(() => (mat.value.unidad || 'unidad').toLowerCase())

const TIPOS = [
  { id: 'entrada', label: 'Entrada' },
  { id: 'salida',  label: 'Salida' },
  { id: 'conteo',  label: 'Conteo' },
]
const tipo     = ref('entrada')
const cantidad = ref('')
const costo    = ref(null)
const motivo   = ref('')
const minimo   = ref(props.material.stock_minimo ?? '')

const ayuda = computed(() => ({
  entrada: 'Lo que llegó sin pasar por Compras. Con el costo por unidad, se recalcula el promedio.',
  salida:  'Lo que sacó el taller a mano, un daño o lo que se regaló.',
  conteo:  'Escribe cuánto hay de verdad; la diferencia queda anotada.',
}[tipo.value]))

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getMovimientosMaterial(mat.value.id)
    mat.value = data.material
    movimientos.value = data.movimientos
    apartado.value = data.apartado
  } catch {
    toast.error('No se pudo cargar el material.')
  } finally {
    cargando.value = false
  }
}

async function anotar() {
  const n = Number(String(cantidad.value).replace(',', '.'))
  if (!(n >= 0) || (tipo.value !== 'conteo' && n <= 0)) { toast.error('Escribe la cantidad.'); return }
  if (tipo.value !== 'entrada' && !motivo.value.trim()) {
    toast.error(tipo.value === 'salida' ? 'Di para qué salió.' : 'Di por qué se cuenta.'); return
  }
  guardando.value = true
  try {
    const { data } = await moverMaterial(mat.value.id, {
      tipo: tipo.value, cantidad: n,
      costo_unitario: tipo.value === 'entrada' && costo.value ? costo.value : null,
      motivo: motivo.value.trim() || null,
    })
    mat.value = data.material
    cantidad.value = ''; costo.value = null; motivo.value = ''
    toast.success('Anotado.')
    emit('cambio')
    cargar()
  } catch (e) {
    toast.error(e?.response?.data?.message || 'No se pudo anotar.')
  } finally {
    guardando.value = false
  }
}

async function guardarMinimo() {
  const v = String(minimo.value).trim() === '' ? null : Number(String(minimo.value).replace(',', '.'))
  if (v === (mat.value.stock_minimo ?? null)) return
  try {
    const { data } = await configurarExistencias(mat.value.id, { stock_minimo: v })
    mat.value = data
    emit('cambio')
  } catch (e) {
    toast.error(e?.response?.data?.message || 'No se pudo guardar el mínimo.')
  }
}

async function dejarDeLlevar() {
  const ok = await confirmar(`¿Dejar de llevar existencias de ${mat.value.nombre}? Sale de esta lista; su libro de movimientos se guarda.`, { boton: 'Dejar de llevar', tono: 'aviso' })
  if (!ok) return
  try {
    await configurarExistencias(mat.value.id, { lleva_existencias: false })
    emit('cambio')
    emit('cerrar')
  } catch (e) {
    toast.error(e?.response?.data?.message || 'No se pudo cambiar.')
  }
}

const NOMBRE_TIPO = { entrada: 'Entrada', salida: 'Salida', conteo: 'Conteo', consumo: 'Taller', ajuste_costo: 'Ajuste de costo', devolucion: 'Volvió del taller' }

function cuando(f) {
  if (!f) return ''
  const d = new Date(String(f).replace(' ', 'T') + (String(f).includes('Z') ? '' : 'Z'))
  return isNaN(d) ? '' : d.toLocaleString('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })
}

function referencia(r) {
  if (r.serie && r.serie_numero) return `${r.serie}-${r.serie_numero}`
  if (r.numero_orden) return `#${r.numero_orden}`
  return r.orden_id ? `Orden ${r.orden_id}` : ''
}

onMounted(cargar)
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40" @click.self="emit('cerrar')">
      <div role="dialog" aria-modal="true" class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between gap-2 px-5 py-4 border-b border-gray-200 shrink-0">
          <div class="min-w-0">
            <h3 class="text-base font-bold text-gray-800 truncate">{{ mat.nombre }}</h3>
            <p class="text-xs text-gray-500">Por {{ unidad }}</p>
          </div>
          <button @click="emit('cerrar')" class="text-gray-400 hover:text-gray-600 p-1" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">
          <!-- Cuánto hay -->
          <div class="grid grid-cols-3 gap-2 text-center">
            <div class="rounded-xl bg-gray-50 px-2 py-2">
              <p class="text-xs text-gray-500">Libre</p>
              <p :class="['text-base font-bold tabular-nums', mat.libre < 0 ? 'text-red-600' : mat.bajo_minimo ? 'text-amber-700' : 'text-gray-900']">{{ formatCantidad(mat.libre) }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-2 py-2">
              <p class="text-xs text-gray-500">En bodega</p>
              <p class="text-base font-bold text-gray-900 tabular-nums">{{ formatCantidad(mat.existencia) }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-2 py-2">
              <p class="text-xs text-gray-500">Apartado</p>
              <p class="text-base font-bold text-gray-900 tabular-nums">{{ formatCantidad(mat.apartado) }}</p>
            </div>
          </div>
          <p class="text-xs text-gray-500">
            Costo promedio: <span class="font-semibold text-gray-700">{{ mat.costo_promedio != null ? formatPeso(mat.costo_promedio) : 'sin compras con costo' }}</span>
            · Valor {{ formatPeso(mat.valor) }}
          </p>

          <!-- Anotar -->
          <div class="space-y-2">
            <div class="flex gap-1 bg-gray-100 rounded-xl p-1" role="tablist">
              <button v-for="t in TIPOS" :key="t.id" role="tab" :aria-selected="tipo === t.id" @click="tipo = t.id"
                :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', tipo === t.id ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">{{ t.label }}</button>
            </div>
            <p class="text-xs text-gray-500">{{ ayuda }}</p>
            <div :class="['grid gap-2', tipo === 'entrada' ? 'grid-cols-2' : 'grid-cols-1']">
              <div>
                <label for="exi-cant" class="block text-xs font-medium text-gray-600 mb-1">{{ tipo === 'conteo' ? `Hay (${unidad})` : `Cantidad (${unidad})` }}</label>
                <input v-numero="'decimal'" id="exi-cant" v-model="cantidad" type="text" placeholder="0"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div v-if="tipo === 'entrada'">
                <label for="exi-costo" class="block text-xs font-medium text-gray-600 mb-1">Costo por {{ unidad }}</label>
                <InputPesos id="exi-costo" v-model="costo" permite-vacio placeholder="Opcional"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>
            <div>
              <label for="exi-motivo" class="block text-xs font-medium text-gray-600 mb-1">{{ tipo === 'entrada' ? 'Nota (opcional)' : tipo === 'salida' ? 'Para qué salió' : 'Por qué se cuenta' }}</label>
              <input id="exi-motivo" v-model="motivo" type="text" maxlength="200"
                :placeholder="tipo === 'salida' ? 'Reparación de la silla de la tienda' : tipo === 'conteo' ? 'Conteo de fin de mes' : ''"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <button @click="anotar" :disabled="guardando"
              class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
              <IconoS v-if="guardando" class="w-4 h-4" />Anotar {{ TIPOS.find(t => t.id === tipo).label.toLowerCase() }}
            </button>
          </div>

          <!-- Mínimo -->
          <div>
            <label for="exi-min" class="block text-xs font-medium text-gray-600 mb-1">Avisar si lo libre baja de</label>
            <input v-numero="'decimal'" id="exi-min" v-model="minimo" @change="guardarMinimo" type="text" placeholder="Sin mínimo"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>

          <IconoS v-if="cargando" class="w-6 h-6 mx-auto" />

          <template v-else>
            <!-- Apartado por el taller -->
            <div v-if="apartado.length">
              <h4 class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1">Apartado por el taller</h4>
              <ul class="divide-y divide-gray-100 rounded-xl border border-gray-200">
                <li v-for="a in apartado" :key="a.id" class="flex items-center justify-between gap-2 px-3 py-2">
                  <div class="min-w-0">
                    <p class="text-sm text-gray-800 truncate">{{ a.detalle }}</p>
                    <p class="text-xs text-gray-500">{{ referencia(a) || 'Para la Reserva' }}</p>
                  </div>
                  <p class="text-sm font-semibold text-gray-900 tabular-nums shrink-0">{{ formatCantidad(a.cantidad) }}</p>
                </li>
              </ul>
            </div>

            <!-- Libro -->
            <div>
              <h4 class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1">Movimientos</h4>
              <p v-if="!movimientos.length" class="text-sm text-gray-400 py-3 text-center">Todavía no tiene movimientos.</p>
              <ul v-else class="divide-y divide-gray-100 rounded-xl border border-gray-200">
                <li v-for="m in movimientos" :key="m.id" class="flex items-start justify-between gap-2 px-3 py-2">
                  <div class="min-w-0">
                    <p class="text-sm text-gray-800">
                      <span class="font-semibold">{{ NOMBRE_TIPO[m.tipo] || m.tipo }}</span>
                      <template v-if="referencia(m)"> · {{ referencia(m) }}</template>
                    </p>
                    <p v-if="m.motivo" class="text-xs text-gray-500 line-clamp-2">{{ m.motivo }}</p>
                    <p class="text-xs text-gray-400">{{ cuando(m.created_at) }}<template v-if="m.usuario_nombre"> · {{ m.usuario_nombre }}</template></p>
                  </div>
                  <div class="text-right shrink-0">
                    <p v-if="m.tipo === 'ajuste_costo'" class="text-sm font-semibold tabular-nums text-amber-700">
                      {{ Number(m.costo_unitario) > 0 ? '+' : '' }}{{ formatPeso(m.costo_unitario) }} c/u
                    </p>
                    <p v-else :class="['text-sm font-semibold tabular-nums', Number(m.cantidad) < 0 ? 'text-red-600' : 'text-green-700']">
                      {{ Number(m.cantidad) > 0 ? '+' : '' }}{{ formatCantidad(m.cantidad) }}
                    </p>
                    <p class="text-xs text-gray-400 tabular-nums">Queda {{ formatCantidad(m.saldo) }}</p>
                  </div>
                </li>
              </ul>
            </div>

            <button @click="dejarDeLlevar" class="w-full py-2 text-xs font-semibold text-gray-500 hover:text-red-600">
              Dejar de llevar existencias de este material
            </button>
          </template>
        </div>
      </div>
    </div>
  </Teleport>
</template>
