<script setup>
/**
 * "¿Qué se gastó?" (orden de producción, 2026-12-22). Al terminar el último paso del taller se
 * abre con la receta llena; se deja igual o se corrige (más tablas, otra espuma) y se agrega lo
 * que no estaba. Eso es lo que se descuenta de las existencias y con lo que se saca el costo real.
 * Se puede volver a abrir para corregir: el servidor mueve solo la diferencia.
 * Sin plata: la ve el taller.
 */
import { ref, computed, onMounted } from 'vue'
import { XMarkIcon, PlusIcon, TrashIcon, ArrowUturnLeftIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import AppSpinner from '@/components/common/AppSpinner.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { useToast } from '@/composables/useToast'
import { getOrdenProduccion, confirmarConsumo, getMaterialesTaller } from '@/api/produccion'
import { cantidad, numero } from '@/components/compras/comprasUtil'

const props = defineProps({
  produccionId: { type: Number, required: true },
})
const emit = defineEmits(['cerrar', 'guardado'])
const toast = useToast()

const op        = ref(null)
const lineas    = ref([])
const cargando  = ref(true)
const guardando = ref(false)
const error     = ref('')

// Agregar algo que no estaba en la receta
const agregando  = ref(false)
const materiales = ref([])
const escogido   = ref('')

onMounted(async () => {
  try {
    const { data } = await getOrdenProduccion(props.produccionId)
    op.value = data
    const base = data.consumo_confirmado ? data.consumo : data.planeado
    lineas.value = base.map(l => ({
      material_id: l.material_id, descripcion: l.descripcion, unidad: l.unidad || 'und',
      receta: l.cantidad_receta ?? l.cantidad, cant: String(+Number(l.cantidad).toFixed(2)).replace('.', ','),
      existencias: l.lleva_existencias, extra: false,
    }))
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudo abrir la orden de producción.'
  } finally {
    cargando.value = false
  }
})

const cambio = (l) => numero(l.cant) - Number(l.receta || 0)

const opcionesMateriales = computed(() => {
  const ya = new Set(lineas.value.map(l => l.material_id).filter(Boolean))
  return materiales.value.filter(m => !ya.has(m.id)).map(m => ({
    id: m.id, nombre: m.nombre, detalle: m.unidad || 'Sin unidad',
    chip: m.lleva_existencias ? 'Existencias' : null, chipTono: 'azul',
  }))
})

async function abrirAgregar() {
  agregando.value = true
  if (materiales.value.length) return
  try {
    const { data } = await getMaterialesTaller()
    materiales.value = data
  } catch {
    toast.error('No se pudo cargar la lista de materiales.')
    agregando.value = false
  }
}

function agregar(id) {
  const m = materiales.value.find(x => x.id === id)
  if (!m) return
  lineas.value.push({ material_id: m.id, descripcion: m.nombre, unidad: m.unidad || 'und', receta: 0, cant: '', existencias: m.lleva_existencias, extra: true })
  agregando.value = false
  escogido.value = ''
}

async function guardar() {
  if (lineas.value.some(l => String(l.cant).trim() === '' || numero(l.cant) < 0)) {
    toast.error('Falta la cantidad de algún material (si no se usó, ponga 0).')
    return
  }
  guardando.value = true
  try {
    const { data } = await confirmarConsumo(props.produccionId, lineas.value.map(l => ({
      material_id: l.material_id, descripcion: l.material_id ? null : l.descripcion, cantidad: numero(l.cant),
    })))
    toast.success('Quedó anotado lo que se gastó.')
    emit('guardado', data)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[94vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100 shrink-0">
          <div class="min-w-0">
            <h3 class="font-bold text-gray-900 truncate">¿Qué se gastó?</h3>
            <p class="text-xs text-gray-500 truncate">
              <template v-if="op">{{ op.referencia }} · {{ op.producto }} × {{ cantidad(op.cantidad) }}</template>
              <template v-else>Orden de producción</template>
            </p>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <AppSpinner v-if="cargando" />
        <p v-else-if="error" class="p-6 text-center text-sm text-red-600">{{ error }}</p>

        <template v-else>
          <div class="overflow-y-auto p-4 space-y-3">
            <p v-if="!op.puede_confirmar" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">{{ op.por_que_no }}</p>
            <p v-else class="text-xs text-gray-500">
              Viene lo que dice la receta. Cambie lo que de verdad se usó; si algo no se usó, ponga 0.
              <template v-if="!op.automatico"> (Las existencias se manejan a mano: esto solo cuenta para el costo.)</template>
            </p>

            <ul class="divide-y divide-gray-100 rounded-xl border border-gray-200">
              <li v-for="(l, i) in lineas" :key="(l.material_id ?? 't') + '-' + i" class="flex items-center gap-3 px-3 py-2.5">
                <div class="min-w-0 flex-1">
                  <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ l.descripcion }}</p>
                  <p class="text-xs text-gray-500">
                    <template v-if="l.extra">No estaba en la receta</template>
                    <template v-else>Receta: {{ cantidad(l.receta) }} {{ l.unidad }}</template>
                    <span v-if="!l.extra && l.cant !== '' && Math.abs(cambio(l)) > 0.0001"
                      :class="['ml-1 font-semibold', cambio(l) > 0 ? 'text-amber-700' : 'text-green-700']">
                      {{ cambio(l) > 0 ? '+' : '' }}{{ cantidad(cambio(l)) }}
                    </span>
                  </p>
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                  <input v-numero="'decimal'" v-model="l.cant" :disabled="!op.puede_confirmar" :aria-label="`Cantidad de ${l.descripcion}`"
                    class="w-20 rounded-lg border border-gray-300 px-2 py-2 text-right text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-50" />
                  <span class="w-10 text-xs text-gray-500 truncate">{{ l.unidad }}</span>
                  <span class="w-7 flex justify-center">
                    <button v-if="l.extra" @click="lineas.splice(i, 1)" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Quitar"><TrashIcon class="w-4 h-4" /></button>
                    <button v-else-if="l.cant !== '' && numero(l.cant) !== Number(l.receta)" @click="l.cant = String(+Number(l.receta).toFixed(2)).replace('.', ',')"
                      class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Volver a lo de la receta" title="Volver a lo de la receta"><ArrowUturnLeftIcon class="w-4 h-4" /></button>
                  </span>
                </div>
              </li>
              <li v-if="!lineas.length" class="px-3 py-6 text-center text-sm text-gray-400">La receta no tiene materiales. Agregue lo que se usó.</li>
            </ul>

            <div v-if="op.puede_confirmar">
              <button v-if="!agregando" @click="abrirAgregar" class="flex items-center gap-1 text-sm font-semibold text-blue-600">
                <PlusIcon class="w-4 h-4" /> Algo que no estaba en la receta
              </button>
              <div v-else class="space-y-2 rounded-xl border border-gray-200 p-3 min-w-0">
                <div class="flex items-center justify-between">
                  <p class="text-sm font-semibold text-gray-800">¿Qué material?</p>
                  <button @click="agregando = false" class="text-xs font-semibold text-gray-500">Cancelar</button>
                </div>
                <AppSpinner v-if="!materiales.length" />
                <ListaEscoger v-else v-model="escogido" :opciones="opcionesMateriales" placeholder="Buscar material…" etiqueta="Material"
                  @update:model-value="agregar" />
              </div>
            </div>

            <p v-if="op.consumo_confirmado" class="text-xs text-gray-500">
              Ya lo anotó {{ op.consumo_confirmado_por || 'alguien' }}. Si lo corrige, solo se mueve la diferencia.
            </p>
          </div>

          <div class="flex gap-2 px-4 py-3 border-t border-gray-100 shrink-0">
            <button @click="emit('cerrar')" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5">
              {{ op.consumo_confirmado ? 'Cerrar' : 'Después' }}
            </button>
            <button v-if="op.puede_confirmar" @click="guardar" :disabled="guardando"
              class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50 flex items-center justify-center gap-1.5">
              <IconoS v-if="guardando" class="w-4 h-4 text-white" /> {{ op.consumo_confirmado ? 'Corregir' : 'Así se gastó' }}
            </button>
          </div>
        </template>
      </div>
    </div>
  </Teleport>
</template>
