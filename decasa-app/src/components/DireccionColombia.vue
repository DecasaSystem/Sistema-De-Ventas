<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { COLOMBIA } from '@/data/colombia'
import { MapPinIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  departamento:  { type: String, default: '' },
  ciudad:        { type: String, default: '' },
  direccion:     { type: String, default: '' },
  requerida:     { type: Boolean, default: false },
  // Dirección del cliente: se ofrece como atajo para no volver a escribirla.
  sugerencia:    { type: String, default: '' },
  sugerenciaLabel: { type: String, default: 'Usar la dirección del cliente' },
  // Facturación electrónica la usa para la dirección fiscal del cliente.
  titulo:        { type: String, default: 'Dirección de envío' },
  // Dejar escribir un corregimiento o vereda que no está en la lista. La
  // factura no lo usa: la DIAN solo acepta municipios de la lista oficial.
  permiteOtro:   { type: Boolean, default: false },
})

const emit = defineEmits(['update:departamento', 'update:ciudad', 'update:direccion'])

// `?? ''`: el default de la prop no cubre un null (una orden sin dirección, un
// respaldo viejo) y mostrarSugerencia hace .trim(): con null la pantalla quedaba en blanco.
const deptLocal   = ref(props.departamento ?? '')
const ciudadLocal = ref(props.ciudad ?? '')
const dirLocal    = ref(props.direccion ?? '')

watch(() => props.direccion,    v => { dirLocal.value = v ?? '' })

const municipios = computed(() => {
  if (!deptLocal.value) return []
  return COLOMBIA.find(d => d.departamento === deptLocal.value)?.municipios ?? []
})

// ── Corregimiento o vereda (usuario, 2026-12-15) ──────────────────────────────
// Muchas entregas van a uno que no está en la lista de municipios. Se escribe a
// mano y, si se sabe, se dice a qué municipio pertenece. Todo va en la misma
// ciudad de siempre, "Barcelona, Calarcá": así el mapa encuentra el lugar, sale
// en los papeles y la factura saca el municipio oficial (MunicipiosAlegra).
const OTRO = '__otro__'
const otro        = ref(false)
const lugar       = ref('')   // el corregimiento o la vereda
const perteneceA  = ref('')   // su municipio, de la lista
const lugarInput  = ref(null)

/** "Barcelona, Calarcá" guardado → sus dos partes. */
function leerCiudad() {
  const v = ciudadLocal.value.trim()
  otro.value = props.permiteOtro && !!v && !municipios.value.includes(v)
  if (!otro.value) { lugar.value = ''; perteneceA.value = ''; return }
  const coma = v.lastIndexOf(',')
  const mun  = coma > 0 ? v.slice(coma + 1).trim() : ''
  const esMunicipio = municipios.value.includes(mun)
  lugar.value      = esMunicipio ? v.slice(0, coma).trim() : v
  perteneceA.value = esMunicipio ? mun : ''
}
leerCiudad()

// Los dos a la vez: al seguir un borrador llegan juntos y el municipio se lee
// con su departamento. Lo que se acaba de escribir aquí vuelve igual y se deja.
watch(() => [props.departamento, props.ciudad], ([d, m]) => {
  if ((d ?? '') === deptLocal.value && (m ?? '') === ciudadLocal.value) return
  deptLocal.value   = d ?? ''
  ciudadLocal.value = m ?? ''
  leerCiudad()
})

function emitirLugar() {
  ciudadLocal.value = [lugar.value.trim(), perteneceA.value].filter(Boolean).join(', ')
  emit('update:ciudad', ciudadLocal.value)
}
function onLugar(e)    { lugar.value = e.target.value; emitirLugar() }
function onPertenece(e) { perteneceA.value = e.target.value; emitirLugar() }

function onDept(e) {
  deptLocal.value   = e.target.value
  ciudadLocal.value = ''
  otro.value = false
  lugar.value = ''
  perteneceA.value = ''
  emit('update:departamento', deptLocal.value)
  emit('update:ciudad', '')
}

async function onCiudad(e) {
  if (e.target.value === OTRO) {
    // Si ya había escogido el municipio, es de ahí el corregimiento.
    perteneceA.value = municipios.value.includes(ciudadLocal.value) ? ciudadLocal.value : ''
    lugar.value = ''
    otro.value  = true
    emitirLugar()
    await nextTick()
    lugarInput.value?.focus()
    return
  }
  otro.value = false
  ciudadLocal.value = e.target.value
  emit('update:ciudad', ciudadLocal.value)
}

function onDir(e) {
  dirLocal.value = e.target.value
  emit('update:direccion', dirLocal.value)
}

// Atajo: usar la dirección registrada del cliente. Solo se ofrece si hay una y
// no coincide ya con lo escrito.
const mostrarSugerencia = computed(() => {
  const s = (props.sugerencia ?? '').trim()
  return !!s && s !== dirLocal.value.trim()
})

function usarSugerencia() {
  dirLocal.value = (props.sugerencia ?? '').trim()
  emit('update:direccion', dirLocal.value)
}
</script>

<template>
  <div class="rounded-xl border border-gray-200 bg-gray-50 p-3 space-y-3">

    <!-- Encabezado -->
    <div class="flex items-center gap-1.5">
      <MapPinIcon class="w-4 h-4 text-blue-500 flex-shrink-0" />
      <span class="text-sm font-semibold text-gray-700">{{ titulo }}</span>
      <span v-if="!requerida" class="ml-auto text-xs text-gray-400 font-normal">opcional</span>
    </div>

    <!-- Departamento + Municipio en fila -->
    <div class="grid grid-cols-2 gap-2">

      <!-- Departamento -->
      <div class="space-y-1">
        <label class="text-xs font-medium text-gray-500 uppercase tracking-wide">Departamento</label>
        <div class="relative">
          <select
            :value="deptLocal"
            @change="onDept"
            class="w-full appearance-none rounded-lg border border-gray-300 bg-white px-3 py-2 pr-8 text-sm text-gray-800 shadow-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100 transition"
          >
            <option value="">Elegir...</option>
            <option v-for="d in COLOMBIA" :key="d.departamento" :value="d.departamento">
              {{ d.departamento }}
            </option>
          </select>
        </div>
      </div>

      <!-- Municipio -->
      <div class="space-y-1">
        <label class="text-xs font-medium text-gray-500 uppercase tracking-wide">Municipio</label>
        <div class="relative">
          <select
            :value="otro ? OTRO : ciudadLocal"
            @change="onCiudad"
            :disabled="!deptLocal"
            class="w-full appearance-none rounded-lg border border-gray-300 bg-white px-3 py-2 pr-8 text-sm text-gray-800 shadow-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100 transition disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed"
          >
            <option value="">{{ deptLocal ? 'Elegir...' : '—' }}</option>
            <!-- De primero: al final de 100 municipios nadie la encuentra -->
            <option v-if="permiteOtro && deptLocal" :value="OTRO">Vereda u otro…</option>
            <option v-for="m in municipios" :key="m" :value="m">{{ m }}</option>
          </select>
        </div>
      </div>

    </div>

    <!-- Corregimiento o vereda que no está en la lista -->
    <div v-if="otro" class="grid grid-cols-1 sm:grid-cols-2 gap-2">
      <div class="space-y-1">
        <label for="envio-lugar" class="text-xs font-medium text-gray-500 uppercase tracking-wide">Corregimiento o vereda</label>
        <input
          id="envio-lugar"
          ref="lugarInput"
          :value="lugar"
          @input="onLugar"
          type="text"
          maxlength="60"
          placeholder="Ej. Barcelona, vereda La Bella"
          class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 shadow-sm placeholder:text-gray-400 focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100 transition"
        />
      </div>
      <div class="space-y-1">
        <label for="envio-pertenece" class="text-xs font-medium text-gray-500 uppercase tracking-wide">¿De qué municipio?</label>
        <div class="relative">
          <select
            id="envio-pertenece"
            :value="perteneceA"
            @change="onPertenece"
            class="w-full appearance-none rounded-lg border border-gray-300 bg-white px-3 py-2 pr-8 text-sm text-gray-800 shadow-sm focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100 transition"
          >
            <option value="">No sé / no aplica</option>
            <option v-for="m in municipios" :key="m" :value="m">{{ m }}</option>
          </select>
        </div>
      </div>
      <p class="sm:col-span-2 text-xs text-gray-500">Con el municipio, el conductor lo encuentra más fácil en el mapa.</p>
    </div>

    <!-- Dirección específica -->
    <div class="space-y-1">
      <div class="flex items-center justify-between gap-2">
        <label class="text-xs font-medium text-gray-500 uppercase tracking-wide">
          Dirección específica<span v-if="requerida" class="text-red-500 ml-0.5">*</span>
        </label>
        <button
          v-if="mostrarSugerencia"
          type="button"
          @click="usarSugerencia"
          class="flex items-center gap-1 text-xs font-medium text-blue-600 hover:text-blue-700 hover:underline"
          :title="sugerencia"
        >
          <MapPinIcon class="w-3.5 h-3.5" />
          {{ sugerenciaLabel }}
        </button>
      </div>
      <input
        :value="dirLocal"
        @input="onDir"
        type="text"
        placeholder="Barrio, calle, número, piso, apartamento..."
        class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 shadow-sm placeholder:text-gray-400 focus:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-100 transition"
        maxlength="300"
      />
      <p v-if="deptLocal && ciudadLocal && !dirLocal && requerida"
        class="text-xs text-red-500 flex items-center gap-1">
        <span>La dirección específica es obligatoria</span>
      </p>
    </div>

    <!-- Resumen -->
    <div v-if="deptLocal && ciudadLocal"
      class="flex items-start gap-2 rounded-lg bg-blue-50 border border-blue-100 px-3 py-2">
      <MapPinIcon class="w-3.5 h-3.5 text-blue-500 flex-shrink-0 mt-0.5" />
      <p class="text-xs text-blue-700 leading-snug">
        <span class="font-semibold">{{ ciudadLocal }}, {{ deptLocal }}</span>
        <span v-if="dirLocal" class="text-blue-500"> · {{ dirLocal }}</span>
      </p>
    </div>

  </div>
</template>
