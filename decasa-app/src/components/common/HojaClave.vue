<script setup>
/** Confirma con tu contraseña. Montada una sola vez en App.vue (ver usePedirClave). */
import { ref, nextTick, watch, onMounted, onBeforeUnmount } from 'vue'
import { LockClosedIcon, EyeIcon, EyeSlashIcon } from '@heroicons/vue/24/outline'
import api from '@/api'
import { claveAbierta, responderClave } from '@/composables/usePedirClave'

const clave   = ref('')
const mostrar = ref(false)
const error   = ref('')
const ocupado = ref(false)
const campo   = ref(null)

watch(claveAbierta, async (si) => {
  clave.value = ''
  mostrar.value = false
  error.value = ''
  if (si) { await nextTick(); campo.value?.focus() }
})

async function confirmar() {
  if (ocupado.value || !clave.value) return
  ocupado.value = true
  error.value = ''
  try {
    await api.post('/auth/confirmar-clave', { password: clave.value })
    responderClave(true)
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudo revisar. Mira la conexión e intenta de nuevo.'
    clave.value = ''
    nextTick(() => campo.value?.focus())
  } finally {
    ocupado.value = false
  }
}

function alTeclear(e) {
  if (claveAbierta.value && e.key === 'Escape' && !ocupado.value) { e.preventDefault(); e.stopPropagation(); responderClave(false) }
}
onMounted(() => window.addEventListener('keydown', alTeclear, true))
onBeforeUnmount(() => window.removeEventListener('keydown', alTeclear, true))
</script>

<template>
  <!-- Encima de la hoja o el modal que guardó; debajo de los avisos (200). No se
       cierra tocando afuera: se perdería lo que se estaba guardando. -->
  <Teleport to="body">
    <Transition enter-active-class="transition-opacity duration-150" enter-from-class="opacity-0"
                leave-active-class="transition-opacity duration-100" leave-to-class="opacity-0">
      <div v-if="claveAbierta" class="fixed inset-0 z-[185] flex items-end sm:items-center justify-center bg-black/40">
        <form @submit.prevent="confirmar" role="dialog" aria-modal="true" aria-labelledby="hoja-clave-titulo"
          class="bg-white w-full sm:max-w-sm rounded-t-2xl sm:rounded-2xl shadow-xl p-5 space-y-4">
          <div class="flex gap-3">
            <div class="w-10 h-10 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center shrink-0"><LockClosedIcon class="w-5 h-5" /></div>
            <div class="min-w-0 flex-1 pt-0.5">
              <h3 id="hoja-clave-titulo" class="text-base font-bold text-gray-800">Confirma que eres tú</h3>
              <p class="mt-1 text-sm text-gray-600">Escribe tu contraseña para seguir. No se te vuelve a pedir en 15 minutos.</p>
            </div>
          </div>
          <div class="relative">
            <input ref="campo" v-model="clave" :type="mostrar ? 'text' : 'password'" autocomplete="current-password"
              placeholder="Tu contraseña" aria-label="Tu contraseña"
              class="w-full rounded-lg border border-gray-300 px-3 py-2.5 pr-10 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            <button type="button" @click="mostrar = !mostrar" :aria-label="mostrar ? 'Ocultar la contraseña' : 'Ver la contraseña'"
              class="absolute inset-y-0 right-0 px-3 text-gray-500">
              <EyeSlashIcon v-if="mostrar" class="w-4 h-4" /><EyeIcon v-else class="w-4 h-4" />
            </button>
          </div>
          <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
          <div class="flex gap-2">
            <button type="button" @click="responderClave(false)" :disabled="ocupado"
              class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm text-gray-600 disabled:opacity-50">Cancelar</button>
            <button type="submit" :disabled="ocupado || !clave"
              class="flex-1 py-2.5 rounded-xl bg-blue-600 text-white text-sm font-semibold disabled:opacity-50">{{ ocupado ? 'Revisando…' : 'Confirmar' }}</button>
          </div>
        </form>
      </div>
    </Transition>
  </Teleport>
</template>
