<script setup>
/**
 * Gestión → Ajustes → Horario de cada tienda (usuario, 2026-12-12: "separar
 * horario por tiendas porque puede pasar que no todos los almacenes tengan
 * las mismas horas").
 *
 * Cada tienda usa el horario general o el suyo (`tiendas.horario`, misma forma
 * que el general; null = el general). Ya se podía poner en Tiendas → editar,
 * pero no se encontraba: aquí se ven todas juntas con lo que tiene cada una.
 * Lo leen Herramientas y los agentes de chat (SedesYHorario).
 */
import { ref, computed, onMounted } from 'vue'
import { useToast } from '@/composables/useToast'
import { getTiendas, actualizarTienda } from '@/api/tiendas'
import EditorHorario from './EditorHorario.vue'
import IconoS from '@/components/common/IconoS.vue'
import { copiaHorario, horarioParaGuardar, horarioValido, resumenHorario } from '@/utils/horario'
import { BuildingStorefrontIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ general: { type: Object, default: null } })
const toast = useToast()

const tiendas  = ref([])
const cargando = ref(true)

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getTiendas()
    tiendas.value = data.filter(t => !t.es_independientes)
  } catch {
    toast.error('No se pudieron cargar las tiendas.')
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

const nombre = (t) => t?.nombre_publico || t?.nombre || ''

// ── Hoja para cambiar el de una tienda ──────────────────────────────────
const abierta   = ref(null)          // la tienda
const propio    = ref(false)
const editable  = ref(null)
const guardando = ref(false)

function abrir(t) {
  abierta.value  = t
  propio.value   = !!t.horario
  // Al pasar a horario propio se arranca del general: casi siempre cambia poco.
  editable.value = copiaHorario(t.horario ?? props.general)
}

const cambio = computed(() => {
  if (!abierta.value) return false
  const antes = abierta.value.horario ? JSON.stringify(horarioParaGuardar(copiaHorario(abierta.value.horario))) : null
  const ahora = propio.value ? JSON.stringify(horarioParaGuardar(editable.value)) : null
  return antes !== ahora
})

async function guardar() {
  if (propio.value && !horarioValido(editable.value)) {
    toast.error('Revisa las horas marcadas en rojo.')
    return
  }
  guardando.value = true
  try {
    const { data } = await actualizarTienda(abierta.value.id, {
      horario: propio.value ? horarioParaGuardar(editable.value) : null,
    })
    const i = tiendas.value.findIndex(t => t.id === abierta.value.id)
    if (i >= 0) tiendas.value[i] = { ...tiendas.value[i], horario: data?.horario ?? (propio.value ? horarioParaGuardar(editable.value) : null) }
    toast.success(propio.value ? `${nombre(abierta.value)} quedó con su propio horario.` : `${nombre(abierta.value)} usa el horario general.`)
    abierta.value = null
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar el horario.')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
        <BuildingStorefrontIcon class="w-4 h-4 text-blue-600" />
        Horario de cada tienda
      </h3>
      <p class="text-xs text-gray-400 mt-0.5">
        Si un almacén abre distinto, ponle su propio horario. Las que no lo tienen usan el general de arriba.
      </p>
    </div>

    <div v-if="cargando" class="flex justify-center py-2"><IconoS class="w-5 h-5 text-blue-500" /></div>
    <ul v-else-if="tiendas.length" class="divide-y divide-gray-100">
      <li v-for="t in tiendas" :key="t.id" class="py-2.5 flex items-center gap-3">
        <div class="flex-1 min-w-0">
          <p class="text-sm font-semibold text-gray-800 truncate">{{ nombre(t) }}</p>
          <p class="text-xs text-gray-500 line-clamp-2">
            <span :class="['inline-block mr-1 px-2 py-0.5 rounded-full text-xs font-semibold',
              t.horario ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-500']">
              {{ t.horario ? 'Propio' : 'General' }}
            </span>
            {{ resumenHorario(t.horario ?? general) || 'Sin horario general todavía' }}
          </p>
          <p v-if="!t.visible_publico" class="text-xs text-gray-400">No se le dice al cliente</p>
        </div>
        <button type="button" @click="abrir(t)"
          class="flex-shrink-0 px-3 py-1.5 bg-gray-100 text-gray-700 rounded-lg text-xs font-semibold hover:bg-gray-200">
          Cambiar
        </button>
      </li>
    </ul>
    <p v-else class="text-xs text-gray-400">No hay tiendas abiertas.</p>

    <Teleport to="body">
      <Transition name="fade">
        <div v-if="abierta" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="abierta = null">
          <div class="absolute inset-0 bg-black/40" @click="abierta = null" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Horario de {{ nombre(abierta) }}</h3>
                <p class="text-xs text-gray-500 mt-0.5">Lo copia el asesor en Herramientas y lo usan los agentes de chat.</p>
              </div>
              <button type="button" @click="abierta = null" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="flex bg-gray-100 rounded-xl p-1">
              <button type="button" @click="propio = false"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold', !propio ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                Igual al general
              </button>
              <button type="button" @click="propio = true"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold', propio ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                Su propio horario
              </button>
            </div>

            <p v-if="!propio" class="text-xs text-gray-500">
              {{ resumenHorario(general) || 'Todavía no hay horario general: ponlo arriba.' }}
            </p>
            <EditorHorario v-else v-model="editable" />

            <div class="flex gap-3">
              <button type="button" @click="abierta = null" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardar" :disabled="!cambio || guardando"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="guardando" class="w-4 h-4" />
                {{ guardando ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
