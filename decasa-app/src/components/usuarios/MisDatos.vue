<script setup>
/** Configuración → Mi cuenta: los datos de la persona, para que ella misma los ponga al día. */
import { ref, computed, onMounted } from 'vue'
import { getMisDatos, guardarMisDatos } from '@/api/usuarios'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import AppSpinner from '@/components/common/AppSpinner.vue'

const auth  = useAuthStore()
const toast = useToast()

const CAMPOS = [
  { clave: 'nombre',   etiqueta: 'Nombre completo', autocompletar: 'name', ayuda: 'Sale en tus órdenes y en tus pagos.' },
  { clave: 'cedula',   etiqueta: 'Documento',       numero: 'documento', ayuda: 'Sin puntos. Sale en tus pagos y certificados.' },
  { clave: 'telefono', etiqueta: 'Teléfono',        numero: 'tel', autocompletar: 'tel' },
]
const EMERGENCIA = [
  { clave: 'emergencia_nombre',   etiqueta: 'A quién llamar', ejemplo: 'Ej. Marta, mi mamá' },
  { clave: 'emergencia_telefono', etiqueta: 'Su teléfono', numero: 'tel' },
]

const guardados = ref(null)
const form      = ref({})
const errores   = ref({})
const fallo     = ref('')
const guardando = ref(false)

const cambios = computed(() => Object.fromEntries(
  Object.entries(form.value).filter(([c, v]) => v.trim() !== (guardados.value?.[c] ?? ''))))
const hayCambios = computed(() => Object.keys(cambios.value).length > 0)

function poner(datos) {
  guardados.value = datos
  form.value = Object.fromEntries([...CAMPOS, ...EMERGENCIA].map(({ clave }) => [clave, datos[clave] ?? '']))
}

async function cargar() {
  fallo.value = ''
  try { poner((await getMisDatos()).data) }
  catch { fallo.value = 'No se pudieron cargar tus datos.' }
}
onMounted(cargar)

async function guardar() {
  if (guardando.value || !hayCambios.value) return
  errores.value = {}
  guardando.value = true
  try {
    const { data } = await guardarMisDatos(cambios.value)
    poner(data)
    auth.setNombre(data.nombre)
    toast.success('Datos guardados')
  } catch (e) {
    errores.value = e.response?.data?.errors ?? {}
    if (!Object.keys(errores.value).length) toast.error(e.response?.data?.message ?? 'No se pudo guardar. Mira la conexión e intenta de nuevo.')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4">
    <div v-if="fallo" class="space-y-2 text-sm text-red-600">
      <p>{{ fallo }}</p>
      <button type="button" @click="cargar" class="py-1 text-sm font-semibold text-blue-600">Volver a intentar</button>
    </div>
    <AppSpinner v-else-if="!guardados" />

    <form v-else @submit.prevent="guardar" class="space-y-4">
      <template v-for="(grupo, i) in [CAMPOS, EMERGENCIA]" :key="i">
        <p v-if="i" class="border-t border-gray-100 pt-4 text-sm font-semibold text-gray-800">En una emergencia</p>
        <div v-for="c in grupo" :key="c.clave">
          <label :for="`dato-${c.clave}`" class="block mb-1 text-sm font-medium text-gray-700">{{ c.etiqueta }}</label>
          <input :id="`dato-${c.clave}`" v-model="form[c.clave]" v-numero="c.numero ?? null" type="text" maxlength="100"
            :autocomplete="c.autocompletar ?? 'off'" :placeholder="c.ejemplo" :aria-invalid="!!errores[c.clave]"
            :class="['w-full rounded-lg border px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500', errores[c.clave] ? 'border-red-400' : 'border-gray-300']" />
          <p v-if="errores[c.clave]" role="alert" class="mt-1 text-sm text-red-600">{{ errores[c.clave][0] }}</p>
          <p v-else-if="c.ayuda" class="mt-1 text-xs text-gray-500">{{ c.ayuda }}</p>
        </div>
      </template>
      <button type="submit" :disabled="guardando || !hayCambios" class="w-full rounded-lg bg-blue-600 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
        {{ guardando ? 'Guardando…' : 'Guardar cambios' }}
      </button>
    </form>
  </div>
</template>
