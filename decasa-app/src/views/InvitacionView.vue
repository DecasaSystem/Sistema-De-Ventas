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
import MarcoEntrada from '@/components/entrada/MarcoEntrada.vue'
import CampoClave from '@/components/entrada/CampoClave.vue'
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
  conGoogle.value = await ponerBotonGoogle(cajaGoogle.value, escogioGoogle, { texto: 'continue_with', ancho: cajaGoogle.value.parentElement.parentElement.offsetWidth })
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
  <MarcoEntrada v-if="cargando"><AppSpinner /></MarcoEntrada>

  <MarcoEntrada v-else-if="noSirve" titulo="Esta invitación no sirve" :texto="noSirve">
    <button type="button" @click="router.replace({ name: 'login' })" class="w-full rounded-xl bg-blue-600 py-3 text-base font-semibold text-white hover:bg-blue-700">Ir a la entrada</button>
  </MarcoEntrada>

  <MarcoEntrada v-else-if="pideCodigo">
    <PedirCodigo :reto="pideCodigo.reto" :dias="pideCodigo.dias" :al-enviar="conCodigo" @volver="router.replace({ name: 'login' })" />
  </MarcoEntrada>

  <MarcoEntrada v-else :titulo="`Hola, ${invitacion.nombre}`">
    <div class="space-y-5">
      <div class="space-y-2">
        <p class="text-base text-gray-600">
          {{ invitacion.empresa }} te invitó. Desde ahora entras con <span class="font-semibold text-gray-900 break-words">{{ invitacion.correo }}</span>.
          Si ya usabas el programa, todo lo tuyo sigue igual.
        </p>
        <p v-if="otraPersona" class="text-sm text-amber-700">En este aparato está abierta la cuenta de {{ otraPersona }}: se va a cambiar por la tuya.</p>
      </div>

      <!-- v-show: el botón lo dibuja Google adentro. -->
      <div v-show="conGoogle && !conClave && !credencial" class="space-y-2">
        <div ref="cajaGoogle" class="flex justify-center" />
        <p class="text-sm text-gray-500 text-center break-words">Escoge la cuenta {{ invitacion.correo }}</p>
      </div>

      <form v-if="pideClave && !(credencial && !invitacion.crea_clave)" @submit.prevent="aceptar" class="space-y-5">
        <p class="text-sm text-gray-600">
          <template v-if="credencial"><span class="font-semibold text-gray-800">Ya está tu cuenta de Google.</span> Falta tu contraseña: se te pide para pagar nómina o cambiar permisos.</template>
          <template v-else>Crea tu contraseña. Solo la sabes tú; la de antes deja de servir.</template>
        </p>
        <input type="email" :value="invitacion.correo" autocomplete="username" hidden />
        <CampoClave v-model="clave" etiqueta="Contraseña nueva" autocompletar="new-password" ayuda="Mínimo 8 caracteres." />
        <CampoClave v-model="repetida" etiqueta="Escríbela otra vez" autocompletar="new-password" />
        <button type="submit" :disabled="enviando" class="w-full rounded-xl bg-blue-600 py-3 text-base font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
          {{ enviando ? 'Entrando…' : 'Guardar y entrar' }}
        </button>
      </form>
      <p v-else-if="enviando" class="text-sm text-gray-600 text-center">Entrando…</p>

      <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>

      <button v-if="conGoogle && !credencial" type="button" @click="conClave = !conClave; error = ''" class="w-full py-2 text-sm font-semibold text-blue-600">
        {{ conClave ? 'Mejor con Google' : 'Prefiero crear una contraseña' }}
      </button>
    </div>
  </MarcoEntrada>
</template>
