<script setup>
import { ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { ponerBotonGoogle } from '@/utils/botonGoogle'
import MarcoEntrada from '@/components/entrada/MarcoEntrada.vue'
import CampoClave from '@/components/entrada/CampoClave.vue'
import PedirCodigo from '@/components/segundoPaso/PedirCodigo.vue'

const router = useRouter()
const auth   = useAuthStore()

const email       = ref('')
const password    = ref('')
const error       = ref('')
const loading     = ref(false)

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
// Sin la clave configurada, o si Google no carga, no aparece nada y se entra
// con la contraseña de siempre (utils/botonGoogle.js).
const botonGoogle = ref(null)
const googleListo = ref(false)
const formulario  = ref(null)

async function entrarConGoogle(credencial) {
  error.value   = ''
  loading.value = true
  try {
    await auth.loginConGoogle(credencial)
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
  googleListo.value = await ponerBotonGoogle(botonGoogle.value, entrarConGoogle, { ancho: formulario.value.offsetWidth })
})
</script>

<template>
  <MarcoEntrada :titulo="pideCodigo ? '' : 'Entra a tu cuenta'">
    <p v-if="sesionCerrada && !pideCodigo" class="mb-6 rounded-xl bg-gray-100 px-4 py-3 text-sm text-gray-600">
      <span class="font-semibold text-gray-800">Tu sesión se cerró.</span>
      Pasa cuando llevas varios días sin entrar, si cambió tu contraseña o si se cerró desde otro aparato. Vuelve a entrar.
    </p>

    <PedirCodigo v-if="pideCodigo" :key="pideCodigo.reto" :reto="pideCodigo.reto" :dias="pideCodigo.dias" :al-enviar="conCodigo" @volver="volver" />

    <!-- v-show: el botón de Google ya está dibujado adentro. -->
    <form v-show="!pideCodigo" ref="formulario" @submit.prevent="submit" class="space-y-5">
      <div>
        <label for="correo" class="block mb-1.5 text-sm font-semibold text-gray-700">Correo</label>
        <input id="correo" v-model="email" type="email" autocomplete="email" required
          class="w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500" />
      </div>

      <div>
        <CampoClave v-model="password" etiqueta="Contraseña" />
        <!-- Debajo y no al lado del título: con el teclado se pasa del correo a la contraseña sin caer aquí. -->
        <RouterLink :to="{ name: 'olvide-clave', state: { correo: email } }" class="inline-block mt-1 py-2 text-sm font-semibold text-blue-600 hover:text-blue-700">Olvidé mi contraseña</RouterLink>
      </div>

      <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>

      <button type="submit" :disabled="loading" class="w-full rounded-xl bg-blue-600 py-3 text-base font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
        {{ loading ? 'Entrando…' : 'Entrar' }}
      </button>

      <!-- Entrar con Google. El div lo llena Google con su propio botón; si
           no está configurado o no carga, esta parte no existe y nadie se
           queda sin poder entrar. -->
      <div v-show="googleListo" class="space-y-4">
        <div class="flex items-center gap-3 text-sm text-gray-500">
          <span class="h-px bg-gray-200 flex-1" />o<span class="h-px bg-gray-200 flex-1" />
        </div>
        <div ref="botonGoogle" class="flex justify-center" />
        <p class="text-sm text-gray-500 text-center">Con el mismo correo que tienes en el programa.</p>
      </div>
    </form>
  </MarcoEntrada>
</template>
