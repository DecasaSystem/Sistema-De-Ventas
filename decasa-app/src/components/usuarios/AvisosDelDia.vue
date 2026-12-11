<script setup>
import IconoS from '@/components/common/IconoS.vue'
/**
 * Avisos repetitivos: uno por uno o un resumen al día.
 *
 * Pedido del usuario (2026-12-03): los productos atrasados llegaban uno por
 * uno ("a mí me molesta mucho"). Cada uno escoge, por tipo, si le siguen
 * llegando así o si le llega UNO al día ("5 órdenes atrasadas") con la lista
 * adentro: cada orden se despliega y se puede abrir. Las dos formas quedan; de
 * fábrica, uno por uno. La lista sale del servidor y trae solo lo que le llega
 * (NotificacionesUsuarioController, TiposNotificacion::RESUMIBLES).
 *
 * Sin `usuarioId` es lo de uno mismo (Perfil). Cada cambio guarda solo.
 */
import { ref, computed, onMounted } from 'vue'
import { getMisUrgentes, setMisResumen, getNotificacionesUsuario, setResumenUsuario } from '@/api/usuarios'
import { useToast } from '@/composables/useToast'
import { Squares2X2Icon, ChevronDownIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  usuarioId: { type: Number, default: null },   // null = yo
  incrustado: { type: Boolean, default: false },
})
const toast = useToast()

const lista     = ref([])
const cargando  = ref(true)
const error     = ref('')
const guardando = ref(null)
const abierto   = ref(false)

const esMio      = computed(() => props.usuarioId == null)
const enResumen  = computed(() => lista.value.filter(g => g.resumen))

async function recargar() {
  cargando.value = true
  error.value = ''
  try {
    const { data } = esMio.value ? await getMisUrgentes() : await getNotificacionesUsuario(props.usuarioId)
    lista.value = data.resumen ?? []
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudieron cargar los avisos del día.'
  } finally {
    cargando.value = false
  }
}

async function escoger(g, resumen) {
  if (guardando.value || g.resumen === resumen) return
  guardando.value = g.clave
  const antes = lista.value.map(x => ({ ...x }))
  g.resumen = resumen
  try {
    const cambio = { [g.clave]: resumen }
    const { data } = esMio.value ? await setMisResumen(cambio) : await setResumenUsuario(props.usuarioId, cambio)
    lista.value = data.resumen ?? lista.value
    toast.success(resumen ? `${g.nombre}: un resumen al día.` : `${g.nombre}: uno por uno.`)
  } catch (e) {
    lista.value = antes
    toast.error(e.response?.data?.message ?? 'No se pudo guardar. Intenta otra vez.')
  } finally {
    guardando.value = null
  }
}

onMounted(recargar)
defineExpose({ recargar })
</script>

<template>
  <div v-if="cargando || error || lista.length" :class="incrustado ? '' : 'bg-white rounded-xl shadow-sm'">
    <button
      v-if="!incrustado"
      type="button" @click="abierto = !abierto"
      class="w-full flex items-center gap-3 p-4 text-left"
    >
      <Squares2X2Icon class="w-5 h-5 text-blue-600 flex-shrink-0" />
      <div class="flex-1 min-w-0">
        <p class="text-xs font-semibold text-gray-500 uppercase">Avisos que se repiten</p>
        <div v-if="cargando" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>
        <p v-else-if="error" class="text-sm text-red-600">{{ error }}</p>
        <p v-else class="text-sm font-medium text-gray-800">
          <template v-if="!enResumen.length">Todos llegan uno por uno</template>
          <template v-else>{{ enResumen.length }} en un resumen al día</template>
        </p>
        <p v-if="!cargando && !error && enResumen.length && !abierto" class="text-xs text-gray-500 truncate">
          {{ enResumen.map(g => g.nombre).join(', ') }}
        </p>
      </div>
      <ChevronDownIcon :class="['w-4 h-4 text-gray-400 transition-transform', abierto ? 'rotate-180' : '']" />
    </button>

    <div v-if="(incrustado || abierto) && !cargando && !error" :class="incrustado ? 'space-y-3' : 'px-4 pb-4 space-y-3'">
      <p v-if="incrustado" class="text-xs font-semibold text-gray-500 uppercase">Avisos que se repiten</p>
      <p class="text-xs text-gray-500">
        Estos avisos salen cada mañana, uno por cada producto u orden. Con
        <span class="font-semibold">Resumen del día</span>
        {{ esMio ? 'te llega' : 'le llega' }} uno solo con la lista: cada orden se despliega y se puede abrir.
      </p>

      <div class="divide-y divide-gray-100">
        <div v-for="g in lista" :key="g.clave" class="py-2.5 space-y-2">
          <div>
            <p class="text-sm text-gray-800">{{ g.nombre }}</p>
            <p class="text-xs text-gray-400 mt-0.5">{{ g.descripcion }}</p>
          </div>
          <div class="flex bg-gray-100 rounded-xl p-1 text-xs font-semibold">
            <button
              type="button"
              :disabled="!!guardando"
              @click="escoger(g, false)"
              :class="['flex-1 py-1.5 rounded-lg transition-colors disabled:opacity-60',
                !g.resumen ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']"
            >Uno por uno</button>
            <button
              type="button"
              :disabled="!!guardando"
              @click="escoger(g, true)"
              :class="['flex-1 py-1.5 rounded-lg transition-colors disabled:opacity-60',
                g.resumen ? 'bg-white shadow-sm text-blue-600' : 'text-gray-500']"
            >Resumen del día</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
