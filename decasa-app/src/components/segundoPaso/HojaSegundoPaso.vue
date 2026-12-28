<script setup>
/**
 * Hoja para activar el código. Con `obligada` ocupa toda la pantalla y no se
 * cierra: se acabó el plazo y el servidor ya no contesta nada más.
 */
import { ref } from 'vue'
import { XMarkIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline'
import ActivarCodigo from './ActivarCodigo.vue'
import ComoSeActiva from './ComoSeActiva.vue'

const props = defineProps({
  obligada: { type: Boolean, default: false },
  invita:   { type: Boolean, default: false }, // primero explica y deja decidir
  dias:     { type: Number, default: null },
  otroPerfil: { type: String, default: '' },
})
const emit = defineEmits(['cerrar', 'listo', 'salir', 'cambiar-perfil', 'empezo'])
const activando = ref(!props.obligada && !props.invita)
// Con los códigos de respaldo a la vista no hay X ni salida: no se vuelven a mostrar.
const conRespaldos = ref(false)
function empezar() {
  activando.value = true
  emit('empezo')
}
</script>

<template>
  <Teleport to="body">
    <div :class="['fixed inset-0 z-[170] flex overflow-y-auto', obligada ? 'bg-gray-50 items-start sm:items-center justify-center p-4' : 'bg-black/40 items-end sm:items-center justify-center']">
      <div role="dialog" aria-modal="true" aria-labelledby="segundo-paso-titulo"
        :class="['bg-white w-full sm:max-w-sm shadow-xl p-5 space-y-4', obligada ? 'rounded-2xl my-auto' : 'rounded-t-2xl sm:rounded-2xl max-h-[92vh] overflow-y-auto']">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center shrink-0"><ShieldCheckIcon class="w-5 h-5" /></div>
          <h3 id="segundo-paso-titulo" class="flex-1 min-w-0 text-base font-bold text-gray-800 pt-2">Código para entrar</h3>
          <button v-if="!obligada && activando && !conRespaldos" type="button" @click="emit('cerrar')" aria-label="Cerrar" class="p-2 text-gray-500"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <template v-if="!activando">
          <p class="text-sm text-gray-600">
            Eres super admin: tu cuenta puede cambiarlo todo. Con esto, aunque alguien sepa tu contraseña, no puede entrar sin tu celular.
          </p>
          <p class="text-sm text-gray-600">Se hace una vez y toma unos dos minutos. En tus aparatos se pide cada 30 días.</p>
          <p v-if="!obligada" class="text-sm font-semibold text-gray-800">
            {{ dias > 1 ? `Tienes ${dias} días para activarlo.` : 'Hoy es el último día para activarlo.' }}
          </p>
          <p v-else class="text-sm font-semibold text-gray-800">Se acabó el plazo: actívalo para seguir.</p>
          <button type="button" @click="empezar" class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold">Activar ahora</button>
          <ComoSeActiva />
          <button v-if="!obligada" type="button" @click="emit('cerrar')" class="w-full py-2 text-sm font-semibold text-gray-600">Después</button>
        </template>
        <ActivarCodigo v-else @respaldos="conRespaldos = true" @listo="emit('listo')" />

        <div v-if="obligada && !conRespaldos" class="border-t border-gray-100 pt-3 flex items-center justify-between gap-3">
          <button type="button" @click="emit('salir')" class="text-xs font-semibold text-gray-600 py-1.5">Cerrar sesión</button>
          <button v-if="otroPerfil" type="button" @click="emit('cambiar-perfil')" class="text-xs font-semibold text-blue-600 py-1.5 text-right">Pasar a {{ otroPerfil }}</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
