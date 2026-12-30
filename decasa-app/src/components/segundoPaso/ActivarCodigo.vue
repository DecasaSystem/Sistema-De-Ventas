<script setup>
/**
 * Los pasos para activar el código (o pasarlo a otro celular): contraseña o
 * código de ahora si hace falta, QR, primer código y los de respaldo.
 * El QR se dibuja en el aparato: el secreto no sale hacia nadie más.
 */
import { ref, onMounted, nextTick } from 'vue'
import QRCode from 'qrcode'
import AppSpinner from '@/components/common/AppSpinner.vue'
import ComoSeActiva from './ComoSeActiva.vue'
import CodigosDeRespaldo from './CodigosDeRespaldo.vue'
import { getSegundoPaso, prepararSegundoPaso, activarSegundoPaso } from '@/api/segundoPaso'
import { guardarConfianza } from '@/utils/paseAparato'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'

const emit = defineEmits(['listo', 'respaldos'])
const auth  = useAuthStore()
const toast = useToast()

const paso      = ref('cargando') // cargando | llave | qr | respaldos | error
const cambia    = ref(false)      // ya lo tiene: lo pasa a otro celular
const llave     = ref('')
const datos     = ref(null)
const codigo    = ref('')
const confiar   = ref(true)
const respaldos = ref([])
const error     = ref('')
const ocupado   = ref(false)
const lienzo    = ref(null)
const enCelular = /Android|iPhone|iPad/i.test(navigator.userAgent)

const mensaje = (e) => e.response?.data?.message ?? 'No se pudo. Revisa la conexión e intenta de nuevo.'

async function empezar() {
  paso.value = 'cargando'
  error.value = ''
  try {
    const { data } = await getSegundoPaso()
    cambia.value = data.activo
    if (data.activo || data.pide_clave) paso.value = 'llave'
    else await preparar()
  } catch (e) {
    error.value = mensaje(e)
    paso.value = 'error'
  }
}
onMounted(empezar)

async function preparar() {
  error.value = ''
  ocupado.value = true
  try {
    const clave = cambia.value ? { codigo: llave.value } : { password: llave.value }
    datos.value = (await prepararSegundoPaso(llave.value ? clave : {})).data
    llave.value = ''
    codigo.value = ''
    paso.value = 'qr'
    await nextTick()
    await QRCode.toCanvas(lienzo.value, datos.value.enlace, { errorCorrectionLevel: 'M', margin: 2, width: 200 })
  } catch (e) {
    error.value = mensaje(e)
    if (paso.value === 'cargando') paso.value = 'error'
  } finally {
    ocupado.value = false
  }
}

async function copiarClave() {
  try {
    await navigator.clipboard.writeText(datos.value.secreto)
    toast.success('Clave copiada.')
  } catch {
    toast.error('No se pudo copiar. Escríbela a mano.')
  }
}

async function activar() {
  if (ocupado.value) return
  error.value = ''
  ocupado.value = true
  try {
    const { data } = await activarSegundoPaso({ preparacion: datos.value.preparacion, codigo: codigo.value, confiar: confiar.value })
    guardarConfianza(auth.usuario?.id, data.confianza)
    respaldos.value = data.respaldos
    paso.value = 'respaldos'
    emit('respaldos')
  } catch (e) {
    error.value = mensaje(e)
    codigo.value = ''
  } finally {
    ocupado.value = false
  }
}

// La sesión se pone al día al final: si se hiciera antes, la pantalla del
// plazo se cerraría con los códigos de respaldo todavía sin guardar.
async function terminar() {
  await auth.fetchMe()
  emit('listo')
}
const enClaro = (s) => s.match(/.{1,4}/g).join(' ')
</script>

<template>
  <AppSpinner v-if="paso === 'cargando'" />

  <div v-else-if="paso === 'error'" class="space-y-3">
    <p class="text-sm text-red-600">{{ error }}</p>
    <button type="button" @click="empezar" class="text-sm font-semibold text-blue-600">Volver a intentar</button>
  </div>

  <form v-else-if="paso === 'llave'" @submit.prevent="preparar" class="space-y-3">
    <p class="text-sm text-gray-600">
      {{ cambia ? 'Escribe un código del celular de ahora, o uno de los de respaldo si ya no lo tienes.' : 'Primero confirma que eres tú.' }}
    </p>
    <input v-if="cambia" v-model="llave" type="text" autocomplete="one-time-code" aria-label="Código de ahora" placeholder="Código"
      class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
    <input v-else v-model="llave" type="password" autocomplete="current-password" aria-label="Tu contraseña" placeholder="Tu contraseña"
      class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
    <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
    <button type="submit" :disabled="ocupado || !llave"
      class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold disabled:opacity-50">{{ ocupado ? 'Revisando…' : 'Seguir' }}</button>
  </form>

  <form v-else-if="paso === 'qr'" @submit.prevent="activar" class="space-y-4">
    <ComoSeActiva />
    <ol class="space-y-4 text-sm text-gray-700">
      <li>
        <span class="font-semibold">1.</span> Instala en tu celular una app de códigos, por ejemplo <span class="font-semibold">Google Authenticator</span>. Es gratis y funciona sin internet.
      </li>
      <li class="space-y-2">
        <p><span class="font-semibold">2.</span> {{ enCelular ? 'Pasa la cuenta a esa app:' : 'En esa app toca + y escanea este código:' }}</p>
        <a v-if="enCelular" :href="datos.enlace"
          class="block text-center py-2.5 rounded-lg border border-blue-300 text-sm font-semibold text-blue-600">Abrir en la app de códigos</a>
        <canvas ref="lienzo" class="mx-auto rounded-lg bg-white" />
        <p class="text-xs text-gray-500">
          {{ enCelular ? 'Si no abre, escanea el código desde otro celular o copia esta clave' : '¿No se puede escanear? Escribe esta clave' }}
          en la app ("Ingresar clave de configuración"):
        </p>
        <div class="flex items-center gap-2">
          <code class="flex-1 min-w-0 break-words text-xs font-semibold text-gray-800">{{ enClaro(datos.secreto) }}</code>
          <button type="button" @click="copiarClave" class="text-xs font-semibold text-blue-600 px-2 py-1.5">Copiar</button>
        </div>
      </li>
      <li class="space-y-2">
        <p><span class="font-semibold">3.</span> Escribe los 6 números que te muestra:</p>
        <input v-model="codigo" v-numero="'entero'" type="text" maxlength="6" autocomplete="one-time-code" placeholder="000000" aria-label="Código de 6 números"
          class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-center text-lg font-semibold tracking-widest focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </li>
    </ol>
    <label class="flex items-center gap-2 text-sm text-gray-700">
      <input v-model="confiar" type="checkbox" class="w-4 h-4" /> Confiar en este aparato por 30 días
    </label>
    <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
    <button type="submit" :disabled="ocupado || codigo.length !== 6"
      class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold disabled:opacity-50">{{ ocupado ? 'Activando…' : 'Activar' }}</button>
  </form>

  <CodigosDeRespaldo v-else :codigos="respaldos" @listo="terminar" />
</template>
