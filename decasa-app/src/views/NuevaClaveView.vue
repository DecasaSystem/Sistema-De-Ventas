<script setup>
/**
 * El enlace del correo de "olvidé mi contraseña". La llave viene después del #:
 * así el navegador no la manda a ningún servidor ni queda en sus registros.
 */
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { verClaveNueva } from '@/api/auth'
import { useAuthStore } from '@/stores/auth'
import AppSpinner from '@/components/common/AppSpinner.vue'
import MarcoEntrada from '@/components/entrada/MarcoEntrada.vue'
import CampoClave from '@/components/entrada/CampoClave.vue'
import PedirCodigo from '@/components/segundoPaso/PedirCodigo.vue'

const router = useRouter()
const auth   = useAuthStore()
const llave  = useRoute().hash.slice(1)

const cuenta     = ref(null)
const cargando   = ref(true)
const noSirve    = ref('')
const error      = ref('')
const enviando   = ref(false)
const pideCodigo = ref(null)
const clave      = ref('')
const repetida   = ref('')

// En este aparato hay otra persona adentro: se va a cambiar por esta.
const otraPersona = computed(() => auth.isAuthenticated && auth.usuario?.nombre !== cuenta.value?.nombre ? auth.usuario?.nombre : '')
const mensaje = (e, siNo) => Object.values(e.response?.data?.errors ?? {})[0]?.[0] ?? e.response?.data?.message ?? siNo

onMounted(async () => {
  try {
    if (!llave) noSirve.value = 'A este enlace le falta una parte. Ábrelo desde el botón del correo, o pide otro.'
    else cuenta.value = (await verClaveNueva(llave)).data
  } catch (e) {
    noSirve.value = mensaje(e, 'No se pudo abrir el enlace. Mira la conexión y ábrelo otra vez.')
  }
  cargando.value = false
})

async function guardar() {
  if (enviando.value) return
  error.value = ''
  if (clave.value.length < 8) { error.value = 'La contraseña debe tener al menos 8 caracteres.'; return }
  if (clave.value !== repetida.value) { error.value = 'Las contraseñas no coinciden.'; return }
  enviando.value = true
  try {
    await auth.crearClaveNueva({ llave, password: clave.value, password_confirmation: repetida.value }, cuenta.value.correo)
    router.replace({ name: 'dashboard' })
  } catch (e) {
    if (e.response?.data?.segundo_paso) pideCodigo.value = e.response.data
    else if (e.response?.status === 410) noSirve.value = mensaje(e)
    else error.value = mensaje(e, 'No se pudo guardar. Mira la conexión e intenta de nuevo.')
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

  <MarcoEntrada v-else-if="noSirve" titulo="Este enlace no sirve" :texto="noSirve">
    <div class="space-y-3">
      <RouterLink :to="{ name: 'olvide-clave' }" class="block w-full rounded-xl bg-blue-600 py-3 text-center text-base font-semibold text-white hover:bg-blue-700">Pedir otro enlace</RouterLink>
      <RouterLink :to="{ name: 'login' }" class="block py-2 text-center text-sm font-semibold text-blue-600">Volver a la entrada</RouterLink>
    </div>
  </MarcoEntrada>

  <MarcoEntrada v-else-if="pideCodigo">
    <p class="mb-5 text-sm text-gray-600">Tu contraseña ya cambió. Falta el código para entrar.</p>
    <PedirCodigo :reto="pideCodigo.reto" :dias="pideCodigo.dias" :al-enviar="conCodigo" @volver="router.replace({ name: 'login' })" />
  </MarcoEntrada>

  <MarcoEntrada v-else titulo="Crea tu contraseña nueva" :texto="`Hola, ${cuenta.nombre}. Con ella entras desde ahora; la de antes deja de servir.`">
    <form @submit.prevent="guardar" class="space-y-5">
      <!-- Para que el celular guarde la contraseña con su correo. -->
      <input type="email" :value="cuenta.correo" autocomplete="username" hidden />
      <CampoClave v-model="clave" etiqueta="Contraseña nueva" autocompletar="new-password" ayuda="Mínimo 8 caracteres. Que no sea la de otro sitio." />
      <CampoClave v-model="repetida" etiqueta="Escríbela otra vez" autocompletar="new-password" />
      <p v-if="otraPersona" class="text-sm text-amber-700">En este aparato está abierta la cuenta de {{ otraPersona }}: se va a cambiar por la tuya.</p>
      <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
      <button type="submit" :disabled="enviando" class="w-full rounded-xl bg-blue-600 py-3 text-base font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
        {{ enviando ? 'Guardando…' : 'Guardar y entrar' }}
      </button>
    </form>
  </MarcoEntrada>
</template>
