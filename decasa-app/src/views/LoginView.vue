<script setup>
import { ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import PedirCodigo from '@/components/segundoPaso/PedirCodigo.vue'

const router = useRouter()
const auth   = useAuthStore()

const email       = ref('')
const password    = ref('')
const error       = ref('')
const loading     = ref(false)
const mostrarPass = ref(false)

// Llegó aquí porque la sesión ya no servía (la app lo anota antes de traerlo).
const sesionCerrada = ref(sessionStorage.getItem('sesionCerrada') === '1')
sessionStorage.removeItem('sesionCerrada')
sessionStorage.removeItem('saliendo')

// La cuenta pide además el código de la app: { reto, dias }.
const pideCodigo = ref(null)
function noEntro(e, siNo) {
  if (e.response?.data?.segundo_paso) pideCodigo.value = e.response.data
  else error.value = e.response?.data?.message ?? siNo
}
async function conCodigo(datos) {
  await auth.loginConCodigo(datos)
  router.push({ name: 'dashboard' })
}
function volver() {
  pideCodigo.value = null
  password.value = ''
}

async function submit() {
  error.value   = ''
  loading.value = true
  try {
    await auth.login(email.value, password.value)
    router.push({ name: 'dashboard' })
  } catch (e) {
    noEntro(e, 'Credenciales incorrectas')
  } finally {
    loading.value = false
  }
}

// ── Entrar con Google ────────────────────────────────────────────────────────
//
// El botón lo dibuja Google, no nosotros: es el que la gente reconoce y el
// único que se puede usar según sus reglas de marca. Sin la clave configurada
// no aparece nada, y se entra con la contraseña de siempre.
const GOOGLE_CLIENT_ID = import.meta.env.VITE_GOOGLE_CLIENT_ID ?? ''
const botonGoogle      = ref(null)
const googleListo      = ref(false)

function cargarScriptGoogle() {
  return new Promise((resolve, reject) => {
    if (window.google?.accounts?.id) return resolve()
    const existente = document.getElementById('gsi-client')
    if (existente) {
      existente.addEventListener('load', () => resolve())
      existente.addEventListener('error', reject)
      return
    }
    const s = document.createElement('script')
    s.id     = 'gsi-client'
    s.src    = 'https://accounts.google.com/gsi/client'
    s.async  = true
    s.defer  = true
    s.onload  = () => resolve()
    s.onerror = reject
    document.head.appendChild(s)
  })
}

async function entrarConGoogle(respuesta) {
  error.value   = ''
  loading.value = true
  try {
    await auth.loginConGoogle(respuesta.credential)
    router.push({ name: 'dashboard' })
  } catch (e) {
    // El servidor dice exactamente qué pasó —correo sin cuenta, cuenta
    // inactiva—, y eso es más útil que un "no se pudo" genérico.
    noEntro(e, 'No se pudo entrar con Google.')
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  if (!GOOGLE_CLIENT_ID) return
  try {
    await cargarScriptGoogle()
    window.google.accounts.id.initialize({
      client_id: GOOGLE_CLIENT_ID,
      callback:  entrarConGoogle,
    })
    window.google.accounts.id.renderButton(botonGoogle.value, {
      theme: 'outline', size: 'large', width: 320,
      text: 'signin_with', shape: 'pill', locale: 'es',
    })
    googleListo.value = true
  } catch {
    // Sin internet hacia Google o con el script bloqueado: no se muestra el
    // botón y la contraseña sigue funcionando. Entrar nunca puede depender
    // de que un tercero responda.
    googleListo.value = false
  }
})
</script>

<template>
  <div class="min-h-screen bg-gray-50 flex items-center justify-center px-4">
    <div class="w-full max-w-sm">
      <div class="mb-8 text-center">
        <img src="/sodege_logo.png" alt="SODEGE" class="logo-app h-24 w-auto mx-auto mb-3 object-contain" />
        <h1 class="text-3xl font-bold text-gray-900">SODEGE</h1>
        <p class="mt-1 text-sm text-gray-500">Software De Gestion Empresarial</p>
      </div>

      <p v-if="sesionCerrada" class="mb-4 rounded-xl bg-white shadow-sm px-4 py-3 text-sm text-gray-600">
        <span class="font-semibold text-gray-800">Tu sesión se cerró.</span>
        Pasa cuando llevas varios días sin entrar, si cambió tu contraseña o si se cerró desde otro aparato. Vuelve a entrar.
      </p>

      <div v-if="pideCodigo" class="bg-white rounded-2xl shadow p-6">
        <PedirCodigo :key="pideCodigo.reto" :reto="pideCodigo.reto" :dias="pideCodigo.dias" :al-enviar="conCodigo" @volver="volver" />
      </div>

      <!-- v-show: el botón de Google ya está dibujado adentro. -->
      <form v-show="!pideCodigo" @submit.prevent="submit" class="bg-white rounded-2xl shadow p-6 space-y-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Correo</label>
          <input
            v-model="email"
            type="email"
            autocomplete="email"
            required
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Contraseña</label>
          <div class="relative">
            <input
              v-model="password"
              :type="mostrarPass ? 'text' : 'password'"
              autocomplete="current-password"
              required
              class="w-full rounded-lg border border-gray-300 px-3 py-2 pr-10 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
            <button
              type="button"
              @click="mostrarPass = !mostrarPass"
              class="absolute inset-y-0 right-0 flex items-center px-3 text-gray-400 hover:text-gray-600"
              tabindex="-1"
            >
              <svg v-if="mostrarPass" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21" />
              </svg>
              <svg v-else xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
            </button>
          </div>
        </div>

        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>

        <button
          type="submit"
          :disabled="loading"
          class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
        >
          {{ loading ? 'Ingresando...' : 'Ingresar' }}
        </button>

        <!-- Entrar con Google. El div lo llena Google con su propio botón; si
             no está configurado o no carga, esta parte no existe y nadie se
             queda sin poder entrar. -->
        <div v-show="googleListo" class="pt-1 space-y-3">
          <div class="flex items-center gap-3">
            <span class="h-px bg-gray-200 flex-1" />
            <span class="text-xs text-gray-400">o</span>
            <span class="h-px bg-gray-200 flex-1" />
          </div>
          <div ref="botonGoogle" class="flex justify-center" />
          <p class="text-[11px] text-gray-400 text-center">
            Con el mismo correo que tienes registrado en el programa.
          </p>
        </div>
      </form>
    </div>
  </div>
</template>
