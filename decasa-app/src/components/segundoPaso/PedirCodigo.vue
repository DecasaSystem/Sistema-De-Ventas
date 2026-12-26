<script setup>
/**
 * El código de la app, después de acertar la contraseña o entrar con Google.
 * Lo usan la entrada y Varios perfiles; `alEnviar(datos)` es quien entra.
 */
import { ref, nextTick, onMounted } from 'vue'

const props = defineProps({
  reto:     { type: String, required: true },
  dias:     { type: Number, default: 30 },
  alEnviar: { type: Function, required: true },
})
const emit = defineEmits(['volver'])

const codigo   = ref('')
const confiar  = ref(false)
const respaldo = ref(false)
const error    = ref('')
const vencido  = ref(false)
const enviando = ref(false)
const campo    = ref(null)

const enfocar = () => nextTick(() => campo.value?.focus())
onMounted(enfocar)

function cambiar() {
  respaldo.value = !respaldo.value
  codigo.value = ''
  error.value = ''
  enfocar()
}

function alEscribir(e) {
  codigo.value = respaldo.value ? e.target.value.toUpperCase() : e.target.value.replace(/\D/g, '').slice(0, 6)
  e.target.value = codigo.value
}

async function enviar() {
  if (enviando.value || !codigo.value) return
  error.value = ''
  enviando.value = true
  try {
    await props.alEnviar({ reto: props.reto, codigo: codigo.value, confiar: confiar.value })
  } catch (e) {
    vencido.value = !!e.response?.data?.reto_vencido
    error.value = e.response?.data?.message ?? e.message ?? 'No se pudo revisar el código. Intenta de nuevo.'
    codigo.value = ''
    enviando.value = false
    enfocar()
    return
  }
  enviando.value = false
}
</script>

<template>
  <form @submit.prevent="enviar" class="space-y-4">
    <div>
      <p class="text-base font-bold text-gray-800">Código para entrar</p>
      <p class="text-sm text-gray-600 mt-1">
        {{ respaldo ? 'Escribe uno de los códigos de respaldo que guardaste. Cada uno sirve una sola vez.'
                    : 'Abre tu app de códigos y escribe los 6 números que salen para SODEGE.' }}
      </p>
    </div>

    <input
      ref="campo" :value="codigo" @input="alEscribir" type="text" :disabled="enviando || vencido"
      :inputmode="respaldo ? 'text' : 'numeric'" :autocomplete="respaldo ? 'off' : 'one-time-code'"
      :maxlength="respaldo ? 12 : 6" :placeholder="respaldo ? 'ABCDE-FGHJK' : '000000'"
      :aria-label="respaldo ? 'Código de respaldo' : 'Código de 6 números'"
      class="w-full rounded-lg border border-gray-300 px-3 py-3 text-center text-xl font-semibold tracking-widest focus:outline-none focus:ring-2 focus:ring-blue-500"
    />

    <label class="flex items-start gap-2 text-sm text-gray-700">
      <input v-model="confiar" type="checkbox" class="mt-0.5 w-4 h-4" />
      <span>Confiar en este aparato por {{ dias }} días
        <span class="block text-xs text-gray-500">Solo si es tuyo: aquí no te lo vuelve a pedir en ese tiempo.</span>
      </span>
    </label>

    <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>

    <button v-if="!vencido" type="submit" :disabled="enviando || !codigo"
      class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
      {{ enviando ? 'Revisando…' : 'Entrar' }}
    </button>

    <div class="flex items-center justify-between gap-3">
      <button type="button" @click="emit('volver')" class="text-xs font-semibold text-gray-600 py-1.5">Volver</button>
      <button v-if="!vencido" type="button" @click="cambiar" class="text-xs font-semibold text-blue-600 py-1.5 text-right">
        {{ respaldo ? 'Usar la app de códigos' : 'No tengo el celular' }}
      </button>
    </div>
    <p v-if="respaldo" class="text-xs text-gray-500">
      ¿Tampoco tienes los de respaldo? Pídele al super admin que te quite el código desde Trabajadores.
    </p>
  </form>
</template>
