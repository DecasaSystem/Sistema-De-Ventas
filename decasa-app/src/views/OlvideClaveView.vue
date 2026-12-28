<script setup>
/**
 * "Olvidé mi contraseña": pide el enlace. Contesta lo mismo haya o no una cuenta
 * con ese correo, así que aquí se dice también qué hacer si no llega: a los
 * correos sin confirmar no se les manda (App\Jobs\EnviarRecuperarClave).
 */
import { ref } from 'vue'
import { EnvelopeIcon } from '@heroicons/vue/24/outline'
import { pedirClaveNueva } from '@/api/auth'
import MarcoEntrada from '@/components/entrada/MarcoEntrada.vue'

// Lo que ya había escrito en la entrada. Por el historial y no en la dirección.
const correo   = ref(String(history.state?.correo ?? ''))
const minutos  = ref(0)   // > 0 = ya se pidió
const enviando = ref(false)
const error    = ref('')

async function enviar() {
  if (enviando.value) return
  error.value = ''
  enviando.value = true
  try {
    minutos.value = (await pedirClaveNueva(correo.value.trim())).data.minutos
  } catch (e) {
    const d = e.response?.data
    error.value = d?.errors?.email?.[0] ?? d?.message ?? 'No se pudo pedir. Mira la conexión e intenta de nuevo.'
  } finally {
    enviando.value = false
  }
}
</script>

<template>
  <MarcoEntrada v-if="!minutos" titulo="¿Olvidaste tu contraseña?" texto="Escribe el correo con el que entras y te mandamos un enlace para crear otra.">
    <form @submit.prevent="enviar" class="space-y-5">
      <div>
        <label for="correo" class="block mb-1.5 text-sm font-semibold text-gray-700">Correo</label>
        <input id="correo" v-model="correo" type="email" autocomplete="email" required
          class="w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500" />
      </div>
      <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
      <button type="submit" :disabled="enviando" class="w-full rounded-xl bg-blue-600 py-3 text-base font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
        {{ enviando ? 'Enviando…' : 'Enviar enlace' }}
      </button>
      <RouterLink :to="{ name: 'login' }" class="block py-2 text-center text-sm font-semibold text-blue-600">Volver a la entrada</RouterLink>
    </form>
  </MarcoEntrada>

  <MarcoEntrada v-else titulo="Revisa tu correo">
    <div class="space-y-5" role="status">
      <div class="flex items-start gap-3">
        <EnvelopeIcon class="w-6 h-6 shrink-0 text-blue-600" />
        <p class="min-w-0 text-base text-gray-700">
          Si <span class="font-semibold text-gray-900 break-words">{{ correo }}</span> tiene cuenta, en unos minutos le llega el enlace. Vence en {{ minutos }} minutos.
        </p>
      </div>
      <div class="border-t border-gray-200 pt-5 space-y-2 text-sm text-gray-600">
        <p class="font-semibold text-gray-800">¿No te llega?</p>
        <p>Mira en correo no deseado y que esté bien escrito.</p>
        <p>Si nunca has confirmado ese correo, no te lo podemos mandar ahí: le avisamos al super admin. Pídele que te mande la invitación por WhatsApp.</p>
      </div>
      <RouterLink :to="{ name: 'login' }" class="block w-full rounded-xl bg-blue-600 py-3 text-center text-base font-semibold text-white hover:bg-blue-700">Volver a la entrada</RouterLink>
      <button type="button" @click="minutos = 0" class="block w-full py-2 text-sm font-semibold text-blue-600">Escribir otro correo</button>
    </div>
  </MarcoEntrada>
</template>
