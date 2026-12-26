<script setup>
/**
 * El enlace que le llega a un trabajador por correo para entrar con su cuenta
 * de verdad (App\Services\InvitarCuenta). Con Google basta un toque; quien
 * maneja plata o permisos crea además su contraseña, que se le vuelve a pedir
 * para lo grave. Sin sesión: la llave es el enlace.
 */
import { ref, computed, onMounted, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api from '@/api'
import { useAuthStore } from '@/stores/auth'
import { hayGoogle, ponerBotonGoogle } from '@/utils/botonGoogle'
import AppSpinner from '@/components/common/AppSpinner.vue'
import PedirCodigo from '@/components/segundoPaso/PedirCodigo.vue'

const route  = useRoute()
const router = useRouter()
const auth   = useAuthStore()

const cargando   = ref(true)
const invitacion = ref(null)
const noSirve    = ref('')
const error      = ref('')
const enviando   = ref(false)
const pideCodigo = ref(null)

const conGoogle    = ref(false)  // el botón de Google quedó a la vista
const cajaGoogle   = ref(null)
const credencial   = ref('')     // ya escogió su Google y falta la contraseña
const conClave     = ref(false)  // prefirió contraseña sin Google
const clave        = ref('')
const repetida     = ref('')
const mostrar      = ref(false)

const pideClave = computed(() => conClave.value || !conGoogle.value || !!credencial.value)
// En este aparato hay otra persona adentro: se va a cambiar por esta.
const otraPersona = computed(() => auth.isAuthenticated ? auth.usuario?.nombre : '')

const mensaje = (e, siNo) => {
  const d = e.response?.data
  return Object.values(d?.errors ?? {})[0]?.[0] ?? d?.message ?? siNo
}

onMounted(async () => {
  try {
    invitacion.value = (await api.get(`/auth/invitaciones/${route.params.llave}`, { silencioso: true })).data
  } catch (e) {
    noSirve.value = mensaje(e, 'No se pudo abrir la invitación. Mira la conexión e intenta de nuevo.')
  }
  cargando.value = false
  if (!invitacion.value?.google || !hayGoogle) return
  await nextTick()
  conGoogle.value = await ponerBotonGoogle(cajaGoogle.value, escogioGoogle, { texto: 'continue_with' })
})

function escogioGoogle(c) {
  credencial.value = c
  error.value = ''
  if (!invitacion.value.crea_clave) aceptar()
}

async function aceptar() {
  if (enviando.value) return
  error.value = ''
  const escribio = pideClave.value && (invitacion.value.crea_clave || !credencial.value)
  if (escribio) {
    if (clave.value.length < 8) { error.value = 'La contraseña debe tener al menos 8 caracteres.'; return }
    if (clave.value !== repetida.value) { error.value = 'Las contraseñas no coinciden.'; return }
  }
  enviando.value = true
  try {
    await auth.aceptarInvitacion(route.params.llave, {
      ...(credencial.value ? { credential: credencial.value } : {}),
      ...(escribio ? { password: clave.value, password_confirmation: repetida.value } : {}),
    }, invitacion.value.correo)
    router.replace({ name: 'dashboard' })
  } catch (e) {
    if (e.response?.data?.segundo_paso) pideCodigo.value = e.response.data
    else if (e.response?.status === 410) noSirve.value = mensaje(e)
    else {
      error.value = mensaje(e, 'No se pudo. Mira la conexión e intenta de nuevo.')
      // Escogió otra cuenta, o la de Google ya no vale: que vuelva a tocar el botón.
      if (credencial.value && (e.response?.data?.errors?.credential || !e.response?.data?.errors)) credencial.value = ''
    }
  } finally {
    enviando.value = false
  }
}

async function conCodigo(datos) {
  await auth.loginConCodigo(datos)
  router.replace({ name: 'dashboard' })
}
</script>

<template>
  <div class="min-h-screen bg-gray-50 flex items-center justify-center px-4 py-6">
    <div class="w-full max-w-sm">
      <div class="mb-6 text-center">
        <img src="/sodege_logo.png" alt="SODEGE" class="logo-app h-20 w-auto mx-auto mb-2 object-contain" />
        <p v-if="invitacion" class="text-sm text-gray-500">{{ invitacion.empresa }}</p>
      </div>

      <AppSpinner v-if="cargando" />

      <div v-else-if="noSirve" class="bg-white rounded-2xl shadow p-6 space-y-4 text-center">
        <p class="text-sm text-gray-700">{{ noSirve }}</p>
        <button type="button" @click="router.replace({ name: 'login' })" class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold">Ir a la entrada</button>
      </div>

      <div v-else-if="pideCodigo" class="bg-white rounded-2xl shadow p-6">
        <PedirCodigo :reto="pideCodigo.reto" :dias="pideCodigo.dias" :al-enviar="conCodigo" @volver="router.replace({ name: 'login' })" />
      </div>

      <div v-else class="bg-white rounded-2xl shadow p-6 space-y-4">
        <div>
          <h1 class="text-lg font-bold text-gray-800">Hola, {{ invitacion.nombre }}</h1>
          <p class="text-sm text-gray-600 mt-1">
            Desde ahora entras con <span class="font-semibold text-gray-800 break-words">{{ invitacion.correo }}</span>.
            Si ya usabas el programa, todo lo tuyo sigue igual.
          </p>
          <p v-if="otraPersona" class="text-xs text-amber-700 mt-2">En este aparato está abierta la cuenta de {{ otraPersona }}: se va a cambiar por la tuya.</p>
        </div>

        <!-- v-show: el botón lo dibuja Google adentro. -->
        <div v-show="conGoogle && !conClave && !credencial" class="space-y-2">
          <div ref="cajaGoogle" class="flex justify-center" />
          <p class="text-xs text-gray-500 text-center">Escoge la cuenta {{ invitacion.correo }}</p>
        </div>

        <form v-if="pideClave && !(credencial && !invitacion.crea_clave)" @submit.prevent="aceptar" class="space-y-3">
          <p class="text-sm text-gray-600">
            <template v-if="credencial"><span class="font-semibold text-gray-800">Ya está tu cuenta de Google.</span> Falta tu contraseña: se te pide para pagar nómina o cambiar permisos.</template>
            <template v-else>Crea tu contraseña. Solo la sabes tú; la de antes deja de servir.</template>
          </p>
          <input type="email" :value="invitacion.correo" autocomplete="username" hidden />
          <input v-model="clave" :type="mostrar ? 'text' : 'password'" autocomplete="new-password" placeholder="Mínimo 8 caracteres" aria-label="Tu contraseña nueva"
            class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          <input v-model="repetida" :type="mostrar ? 'text' : 'password'" autocomplete="new-password" placeholder="Escríbela otra vez" aria-label="Repite la contraseña"
            class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          <label class="flex items-center gap-2 text-sm text-gray-700"><input v-model="mostrar" type="checkbox" class="w-4 h-4" /> Ver lo que escribo</label>
          <button type="submit" :disabled="enviando" class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
            {{ enviando ? 'Entrando…' : 'Guardar y entrar' }}
          </button>
        </form>
        <p v-else-if="enviando" class="text-sm text-gray-600 text-center">Entrando…</p>

        <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>

        <button v-if="conGoogle && !credencial" type="button" @click="conClave = !conClave; error = ''" class="w-full text-xs font-semibold text-blue-600 py-1.5">
          {{ conClave ? 'Mejor con Google' : 'Prefiero crear una contraseña' }}
        </button>
      </div>
    </div>
  </div>
</template>
