<script setup>
/**
 * El correo con el que entra, en la ficha del trabajador: si está confirmado, y
 * el botón para invitarlo a entrar con el suyo de verdad. Hasta que acepta
 * sigue entrando como hoy; nada de lo suyo se mueve.
 */
import { ref, computed } from 'vue'
import { EnvelopeIcon } from '@heroicons/vue/24/outline'
import { invitarUsuario, anularInvitacion } from '@/api/usuarios'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'

const props = defineProps({ usuario: { type: Object, required: true } })
const toast = useToast()

const abierta  = ref(false)
const correo   = ref('')
const error    = ref('')
const enviando = ref('')   // 'correo' | 'whatsapp' mientras se hace
const enlace   = ref('')   // el que se pasa por WhatsApp: solo se ve aquí, una vez

const inv = computed(() => props.usuario.invitacion)
const puede = computed(() => props.usuario.activo && props.usuario.correo_confirmado !== null
  && (!props.usuario.no_lo_puedes_cambiar))
const dia = (f) => new Date(f).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', timeZone: 'America/Bogota' })

function abrir() {
  correo.value = inv.value?.correo ?? ''
  error.value = ''
  enlace.value = ''
  abierta.value = true
}

function poner(d) {
  props.usuario.invitacion = d.invitacion
  props.usuario.correo_confirmado = d.correo_confirmado
}

async function invitar(por) {
  if (enviando.value) return
  error.value = ''
  enviando.value = por
  try {
    const { data } = await invitarUsuario(props.usuario.id, correo.value.trim(), por)
    poner(data)
    if (data.enlace) { enlace.value = data.enlace; return }
    abierta.value = false
    toast.success(data.message)
  } catch (e) {
    const d = e.response?.data
    error.value = Object.values(d?.errors ?? {})[0]?.[0] ?? d?.message ?? 'No se pudo enviar. Intenta de nuevo.'
  } finally {
    enviando.value = ''
  }
}

// Sin número: WhatsApp pregunta a quién. El programa no guarda el celular del trabajador.
const porWhatsapp = computed(() => 'https://wa.me/?text=' + encodeURIComponent(
  `Hola ${props.usuario.nombre}. Con este enlace entras al programa con tu correo ${correo.value.trim()}:\n${enlace.value}\n\nÁbrelo y toca Google. Es solo para ti: no se lo pases a nadie. Vence en 7 días.`))

async function copiar() {
  try {
    await navigator.clipboard.writeText(enlace.value)
    toast.success('Enlace copiado.')
  } catch {
    toast.error('No se pudo copiar. Usa el botón de WhatsApp.')
  }
}

async function anular() {
  if (!await confirmar(`¿Anular la invitación a ${inv.value.correo}? El enlace que se le mandó deja de servir. ${props.usuario.nombre} sigue entrando como hoy.`, { boton: 'Anular', tono: 'aviso' })) return
  try {
    const { data } = await anularInvitacion(props.usuario.id)
    poner(data)
    toast.success(data.message)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo anular. Intenta de nuevo.')
  }
}
</script>

<template>
  <div class="flex items-start gap-3">
    <EnvelopeIcon class="w-5 h-5 text-gray-400 flex-shrink-0 mt-0.5" />
    <div class="min-w-0 flex-1">
      <p class="text-xs text-gray-400">Correo con el que entra</p>
      <p class="font-medium text-gray-800 break-words">{{ usuario.email || 'Sin correo' }}</p>
      <p v-if="usuario.correo_confirmado" class="text-xs text-blue-700">Confirmado: es suyo</p>
      <template v-else-if="usuario.correo_confirmado === false">
        <p v-if="inv" class="text-xs text-amber-700 break-words">
          {{ inv.vencida ? `La invitación a ${inv.correo} se venció` : `Invitado a ${inv.correo}, falta que acepte (vence el ${dia(inv.vence_at)})` }}
        </p>
        <p v-else class="text-xs text-amber-700">Sin confirmar: puede ser un correo inventado</p>
      </template>
      <p v-if="usuario.correo_confirmado && inv" class="text-xs text-amber-700 break-words">
        {{ inv.vencida ? `La invitación a ${inv.correo} se venció` : `Invitado a cambiarlo por ${inv.correo}, falta que acepte` }}
      </p>
      <div v-if="puede" class="flex gap-4 mt-1">
        <button type="button" @click="abrir" class="py-1 text-xs font-semibold text-blue-600">
          {{ inv ? 'Reenviar o cambiar' : usuario.correo_confirmado ? 'Cambiar por otro' : 'Invitar con su correo real' }}
        </button>
        <button v-if="inv" type="button" @click="anular" class="py-1 text-xs font-semibold text-red-600">Anular</button>
      </div>
    </div>

    <Teleport to="body">
      <Transition name="fade">
        <div v-if="abierta" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40" @click.self="abierta = false">
          <!-- Ya está el enlace: se le pasa a la persona. -->
          <div v-if="enlace" role="dialog" aria-modal="true" aria-labelledby="enlace-titulo"
            class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-5 space-y-4">
            <div>
              <h3 id="enlace-titulo" class="text-lg font-bold text-gray-800">Pásale el enlace a {{ usuario.nombre }}</h3>
              <p class="text-sm text-gray-600 mt-1">
                Mándaselo solo a esa persona: quien lo abra puede quedarse con la cuenta. Sirve una vez, vence en 7 días y no se vuelve a mostrar.
              </p>
            </div>
            <a :href="porWhatsapp" target="_blank" rel="noopener"
              class="block text-center bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700">Abrir WhatsApp</a>
            <div class="flex gap-3">
              <button type="button" @click="copiar" class="flex-1 bg-blue-50 text-blue-700 rounded-lg py-2.5 text-sm font-semibold">Copiar enlace</button>
              <button type="button" @click="abierta = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Listo</button>
            </div>
          </div>

          <form v-else @submit.prevent="invitar('whatsapp')" role="dialog" aria-modal="true" aria-labelledby="invitar-titulo"
            class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-5 space-y-4">
            <div>
              <h3 id="invitar-titulo" class="text-lg font-bold text-gray-800">Invitar a {{ usuario.nombre }}</h3>
              <p class="text-sm text-gray-600 mt-1">
                Le mandas un enlace para entrar con su cuenta de Google o crear su contraseña.
                Es la misma persona: sus ventas, bonificaciones y permisos no se mueven.
              </p>
            </div>
            <div>
              <label for="invitar-correo" class="block text-sm font-medium text-gray-700 mb-1">Su correo real</label>
              <input id="invitar-correo" v-model="correo" type="email" required autocomplete="off" placeholder="nombre@gmail.com"
                class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              <p class="text-xs text-gray-500 mt-1">
                Hasta que acepte sigue entrando con {{ usuario.email || 'lo de hoy' }}. Al aceptar, eso deja de servir y se le cierran las sesiones abiertas.
              </p>
            </div>
            <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
            <div class="space-y-3">
              <button type="submit" :disabled="!!enviando || !correo.trim()" class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
                {{ enviando === 'whatsapp' ? 'Haciendo el enlace…' : 'Mandar por WhatsApp' }}
              </button>
              <div class="flex gap-3">
                <button type="button" @click="abierta = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
                <button type="button" :disabled="!!enviando || !correo.trim()" @click="$event.target.form.reportValidity() && invitar('correo')"
                  class="flex-1 bg-blue-50 text-blue-700 rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50">
                  {{ enviando === 'correo' ? 'Enviando…' : 'Mandar por correo' }}
                </button>
              </div>
            </div>
          </form>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
