<script setup>
/** Configuración → Seguridad → Código para entrar. */
import { ref, computed, onMounted } from 'vue'
import AppSpinner from '@/components/common/AppSpinner.vue'
import HojaSegundoPaso from './HojaSegundoPaso.vue'
import ComoSeActiva from './ComoSeActiva.vue'
import CodigosDeRespaldo from './CodigosDeRespaldo.vue'
import { getSegundoPaso, nuevosRespaldos, quitarSegundoPaso, olvidarAparatos } from '@/api/segundoPaso'
import { useAuthStore } from '@/stores/auth'
import { confirmar } from '@/composables/useConfirmar'
import { useToast } from '@/composables/useToast'

const auth  = useAuthStore()
const toast = useToast()
const datos    = ref(null)
const cargando = ref(true)
const error    = ref('')
const hoja     = ref(false)
const pide     = ref('')      // 'respaldos' | 'quitar': qué se hace con el código que se escriba
const codigo   = ref('')
const errCodigo = ref('')
const respaldos = ref(null)
const ocupado  = ref(false)

const estado = computed(() => {
  const d = datos.value
  if (d.activo) return 'Activado. Al entrar se pide el código de tu app además de la contraseña.'
  if (!d.obligatorio) return 'Opcional: además de la contraseña, un código que solo sale en tu celular.'
  return d.dias > 1 ? `Tu cuenta lo necesita. Tienes ${d.dias} días para activarlo.` : 'Tu cuenta lo necesita. Hoy es el último día para activarlo.'
})

async function cargar() {
  error.value = ''
  try {
    datos.value = (await getSegundoPaso()).data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudo cargar.'
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

function pedir(que) {
  pide.value = pide.value === que ? '' : que
  codigo.value = ''
  errCodigo.value = ''
}

async function seguir() {
  ocupado.value = true
  errCodigo.value = ''
  try {
    if (pide.value === 'respaldos') {
      respaldos.value = (await nuevosRespaldos(codigo.value)).data.respaldos
    } else {
      await quitarSegundoPaso(codigo.value)
      toast.success('Listo: ya no se pide el código.')
      auth.fetchMe()
    }
    pide.value = ''
    await cargar()
  } catch (e) {
    errCodigo.value = e.response?.data?.message ?? 'No se pudo. Intenta de nuevo.'
    codigo.value = ''
  } finally {
    ocupado.value = false
  }
}

async function olvidar() {
  if (!await confirmar('¿Pedir el código en todos los aparatos? La próxima vez que entres en cualquiera se te pide de nuevo. No cierra tus sesiones.', { boton: 'Pedirlo en todos', tono: 'aviso' })) return
  try {
    await olvidarAparatos()
    toast.success('Listo: se pide el código en todos.')
    cargar()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo. Intenta de nuevo.')
  }
}
function terminada() {
  hoja.value = false
  cargar()
}
</script>

<template>
  <div v-if="cargando || error || datos?.disponible" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <p class="text-sm font-semibold text-gray-800">Código para entrar</p>
    <AppSpinner v-if="cargando" />
    <div v-else-if="error" class="text-sm text-red-600 space-y-2">
      <p>{{ error }}</p>
      <button type="button" @click="cargar" class="text-xs font-semibold text-blue-600">Volver a intentar</button>
    </div>
    <CodigosDeRespaldo v-else-if="respaldos" :codigos="respaldos" @listo="respaldos = null" />

    <template v-else>
      <p class="text-xs text-gray-500">{{ estado }}</p>
      <template v-if="!datos.activo">
        <button type="button" @click="hoja = true"
          class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold">Activar</button>
        <ComoSeActiva />
      </template>

      <template v-else>
        <div class="divide-y divide-gray-100 text-sm">
          <div class="flex items-center justify-between gap-3 py-2.5">
            <span class="text-gray-800">Celular de los códigos</span>
            <button type="button" @click="hoja = true" class="text-xs font-semibold text-blue-600 px-2 py-1.5">Cambiar de celular</button>
          </div>
          <div class="flex items-center justify-between gap-3 py-2.5">
            <span :class="datos.respaldos < 3 ? 'text-red-600' : 'text-gray-800'">
              {{ datos.respaldos === 1 ? 'Te queda 1 código de respaldo' : `Te quedan ${datos.respaldos} códigos de respaldo` }}
            </span>
            <button type="button" @click="pedir('respaldos')" class="text-xs font-semibold text-blue-600 px-2 py-1.5">Sacar nuevos</button>
          </div>
          <div v-if="datos.aparatos.length" class="flex items-center justify-between gap-3 py-2.5">
            <span class="text-gray-800">{{ datos.aparatos.length === 1 ? 'No se pide en 1 aparato' : `No se pide en ${datos.aparatos.length} aparatos` }}</span>
            <button type="button" @click="olvidar" class="text-xs font-semibold text-blue-600 px-2 py-1.5">Pedirlo en todos</button>
          </div>
          <div v-if="!datos.obligatorio" class="flex items-center justify-between gap-3 py-2.5">
            <span class="text-gray-800">Dejar de pedirlo</span>
            <button type="button" @click="pedir('quitar')" class="text-xs font-semibold text-red-600 px-2 py-1.5">Quitar</button>
          </div>
        </div>
        <form v-if="pide" @submit.prevent="seguir" class="space-y-2">
          <label class="block text-xs font-semibold text-gray-600">
            {{ pide === 'quitar' ? 'Escribe un código de tu app para quitarlo' : 'Escribe un código de tu app. Los códigos de respaldo de antes dejan de servir' }}
          </label>
          <div class="flex gap-2">
            <input v-model="codigo" type="text" autocomplete="one-time-code" placeholder="000000" aria-label="Código de tu app"
              class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            <button type="submit" :disabled="ocupado || !codigo"
              class="px-4 rounded-lg bg-blue-600 text-white text-xs font-semibold disabled:opacity-50">{{ pide === 'quitar' ? 'Quitar' : 'Sacar nuevos' }}</button>
          </div>
          <p v-if="errCodigo" role="alert" class="text-xs text-red-600">{{ errCodigo }}</p>
        </form>
      </template>
    </template>
    <HojaSegundoPaso v-if="hoja" @cerrar="terminada" @listo="terminada" />
  </div>
</template>
