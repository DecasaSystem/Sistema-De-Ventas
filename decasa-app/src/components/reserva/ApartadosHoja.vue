<script setup>
/** Crear, renombrar y eliminar apartados de la Reserva. */
import { ref, watch } from 'vue'
import { XMarkIcon, TrashIcon, PlusIcon, CheckIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { crearSeccion, renombrarSeccion, eliminarSeccion } from '@/api/reserva'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'

const props = defineProps({ show: { type: Boolean, default: false } })
const emit  = defineEmits(['close'])

const { secciones, cargar } = useSeccionesReserva()
const toast = useToast()
const nuevo      = ref('')
const nombres    = ref({})     // { id: lo que se está escribiendo }
const guardando  = ref(null)   // id o 'nuevo'
const error      = ref('')
const primerError = (e) => e.response?.data?.message || Object.values(e.response?.data?.errors || {})[0]?.[0]

const copiarNombres = () => { nombres.value = Object.fromEntries(secciones.value.map(s => [s.id, s.nombre])) }
watch(() => props.show, (v) => { if (v) { nuevo.value = ''; error.value = ''; copiarNombres() } })

const cambio = (s) => (nombres.value[s.id] ?? '').trim() !== '' && nombres.value[s.id].trim() !== s.nombre

async function hacer(quien, accion) {
  if (guardando.value) return
  guardando.value = quien
  error.value = ''
  try {
    await accion()
    await cargar()
    copiarNombres()
  } catch (e) {
    error.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    guardando.value = null
  }
}

function agregar() {
  const nombre = nuevo.value.trim()
  if (!nombre) return
  hacer('nuevo', async () => { await crearSeccion(nombre); nuevo.value = '' })
}

function renombrar(s) {
  if (!cambio(s)) return
  hacer(s.id, () => renombrarSeccion(s.id, nombres.value[s.id].trim()))
}

async function eliminar(s) {
  const tiene = s.terminados + s.prefabricados
  const texto = tiene
    ? `¿Eliminar "${s.nombre}"? Sus ${tiene} unidad${tiene === 1 ? '' : 'es'} quedan Sin apartado; no se pierde ninguna.`
    : `¿Eliminar "${s.nombre}"? Está vacío.`
  if (!await confirmar(texto, { boton: 'Eliminar', tono: 'peligro' })) return
  hacer(s.id, async () => {
    const { data } = await eliminarSeccion(s.id)
    toast.success(data.message)
  })
}
</script>

<template>
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="show" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="emit('close')">
        <div class="absolute inset-0 bg-black/40" @click="emit('close')" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm max-h-[90vh] overflow-y-auto overscroll-contain p-5 space-y-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <h3 class="text-base font-bold text-gray-800">Apartados de la reserva</h3>
              <p class="text-xs text-gray-500 mt-0.5">Ponle a cada sala o bodega el nombre que ustedes usan. Sirven para Terminados y para Prefabricados.</p>
            </div>
            <button type="button" @click="emit('close')" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
          </div>

          <ul v-if="secciones.length" class="space-y-2">
            <li v-for="s in secciones" :key="s.id" class="flex items-center gap-2">
              <input v-model="nombres[s.id]" type="text" maxlength="60" :aria-label="'Nombre de ' + s.nombre" @keyup.enter="renombrar(s)"
                class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              <button v-if="cambio(s)" type="button" @click="renombrar(s)" :disabled="!!guardando"
                class="flex-shrink-0 flex items-center gap-1 bg-blue-600 text-white rounded-lg px-3 py-2 text-xs font-semibold disabled:opacity-50">
                <IconoS v-if="guardando === s.id" class="w-4 h-4" /><CheckIcon v-else class="w-4 h-4" /> Guardar
              </button>
              <button v-else type="button" @click="eliminar(s)" :disabled="!!guardando"
                class="flex-shrink-0 text-red-600 bg-red-50 rounded-lg p-2 disabled:opacity-50" :aria-label="'Eliminar ' + s.nombre">
                <IconoS v-if="guardando === s.id" class="w-4 h-4" /><TrashIcon v-else class="w-4 h-4" />
              </button>
            </li>
          </ul>

          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1" for="apartado-nuevo">Nuevo apartado</label>
            <div class="flex items-center gap-2">
              <input id="apartado-nuevo" v-model="nuevo" type="text" maxlength="60" placeholder="Ej: Sala de abajo" @keyup.enter="agregar"
                class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              <button type="button" @click="agregar" :disabled="!nuevo.trim() || !!guardando"
                class="flex-shrink-0 flex items-center gap-1 bg-blue-600 text-white rounded-lg px-3 py-2 text-xs font-semibold disabled:opacity-50">
                <IconoS v-if="guardando === 'nuevo'" class="w-4 h-4" /><PlusIcon v-else class="w-4 h-4" /> Crear
              </button>
            </div>
          </div>

          <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
          <button type="button" @click="emit('close')" class="w-full bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Listo</button>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
