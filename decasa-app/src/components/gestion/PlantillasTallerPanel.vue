<script setup>
/**
 * Gestión → Ajustes → Taller: pasos y días por tipo de mueble.
 *
 * Usuario, 2026-12-14: al arrancar una pieza los pasos se escogían a mano cada
 * vez, y la fecha prometida no sabía cuánto tarda el taller. Aquí se dice, por
 * tipo de mueble (los de las especificaciones: sofá, comedor, cama…), qué pasos
 * lleva en orden y cuántos días de trabajo tarda. Producción arranca la pieza
 * con esos pasos marcados y Nueva orden sugiere la fecha (PlantillasTaller en el
 * servidor). Los pasos salen de Producción → Procesos.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { useToast } from '@/composables/useToast'
import { guardarAjustesSistema } from '@/api/ajustes'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { SPECS_TEMPLATES } from '@/constants/specsConfig'
import { WrenchScrewdriverIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ mapa: { type: Object, default: () => ({}) } })
const emit  = defineEmits(['guardado'])
const toast = useToast()

const { tipos, cargar, nombre } = useTiposProceso()
onMounted(() => cargar())

const muebles = Object.entries(SPECS_TEMPLATES).map(([clave, t]) => ({ clave, titulo: t.titulo }))
const escogido = ref(muebles[0]?.clave ?? null)

const plantilla = (clave) => props.mapa?.[clave] ?? { pasos: [], dias: null }
const actual    = computed(() => plantilla(escogido.value))
const tieneAlgo = (clave) => !!(plantilla(clave).pasos?.length || plantilla(clave).dias)

const disponibles = computed(() => [...tipos.value]
  .filter(t => t.activo && !actual.value.pasos?.includes(t.clave))
  .sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0)))

const guardando = ref(false)
const diasTexto = ref('')
const sincronizarDias = () => { diasTexto.value = actual.value.dias ? String(actual.value.dias) : '' }
watch(actual, sincronizarDias, { immediate: true })

async function guardar(nueva, aviso) {
  if (guardando.value) return
  guardando.value = true
  const mapa = { ...(props.mapa ?? {}) }
  if (nueva.pasos.length || nueva.dias) mapa[escogido.value] = nueva
  else delete mapa[escogido.value]
  try {
    const { data } = await guardarAjustesSistema({ plantillas_taller: mapa })
    useAjustesSistema().value = { ...useAjustesSistema().value, plantillas_taller: data.plantillas_taller }
    emit('guardado', data)
    toast.success(aviso)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = false
    sincronizarDias()
  }
}

const agregarPaso = (clave) => guardar({ ...actual.value, pasos: [...(actual.value.pasos ?? []), clave] }, 'Paso agregado.')
function quitarPaso(i) {
  const pasos = [...actual.value.pasos]
  pasos.splice(i, 1)
  guardar({ ...actual.value, pasos }, 'Paso quitado.')
}
function moverPaso(i, d) {
  const pasos = [...actual.value.pasos]
  const j = i + d
  if (j < 0 || j >= pasos.length) return
  ;[pasos[i], pasos[j]] = [pasos[j], pasos[i]]
  guardar({ ...actual.value, pasos }, 'Orden cambiado.')
}
function guardarDias() {
  const t = String(diasTexto.value ?? '').trim()   // type=number: Vue lo guarda como número
  const n = t === '' ? null : Number(t)
  if (n !== null && (!Number.isInteger(n) || n < 1 || n > 180)) {
    toast.error('Los días van de 1 a 180.')
    sincronizarDias()
    return
  }
  if (n === (actual.value.dias ?? null)) return
  guardar({ pasos: actual.value.pasos ?? [], dias: n }, n ? 'Días guardados.' : 'Se quitaron los días.')
}

function escoger(clave) {
  escogido.value = clave
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
        <WrenchScrewdriverIcon class="w-4 h-4 text-blue-600" />
        Taller: pasos y días por mueble
      </h3>
      <p class="text-xs text-gray-400 mt-0.5">
        Qué pasos lleva cada tipo de mueble y cuántos días de trabajo tarda. Producción arranca la pieza con
        esos pasos ya marcados y Nueva orden sugiere la fecha de entrega (con lo cargado que esté el taller
        y sin contar los días que no se abre).
      </p>
    </div>

    <div class="flex flex-wrap gap-1.5">
      <button
        v-for="m in muebles" :key="m.clave" type="button" @click="escoger(m.clave)"
        :class="['px-3 py-1.5 rounded-full text-xs font-semibold', escogido === m.clave ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
      >{{ m.titulo }}<span v-if="tieneAlgo(m.clave)" class="ml-1 opacity-75">✓</span></button>
    </div>

    <div class="space-y-3 pt-1">
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Días de trabajo que tarda</label>
        <div class="flex items-center gap-2">
          <input
            v-numero="'entero'"
            v-model="diasTexto" type="number" min="1" max="180" placeholder="Sin definir"
            @change="guardarDias" @keyup.enter="$event.target.blur()" :disabled="guardando"
            class="w-28 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <span class="text-xs text-gray-400">días abiertos, sin contar la espera del taller</span>
        </div>
      </div>

      <div>
        <p class="text-xs font-semibold text-gray-600 mb-1">Pasos, en orden</p>
        <ol v-if="actual.pasos?.length" class="space-y-1.5">
          <li
            v-for="(p, i) in actual.pasos" :key="p"
            class="flex items-center gap-2 rounded-lg border border-gray-200 px-3 py-2"
          >
            <span class="w-5 h-5 rounded-full bg-blue-600 text-white text-[11px] font-bold flex items-center justify-center shrink-0">{{ i + 1 }}</span>
            <span class="flex-1 min-w-0 text-sm text-gray-800 truncate">{{ nombre(p) }}</span>
            <button type="button" :disabled="guardando || i === 0" @click="moverPaso(i, -1)"
              class="w-7 h-7 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30" aria-label="Subir">↑</button>
            <button type="button" :disabled="guardando || i === actual.pasos.length - 1" @click="moverPaso(i, 1)"
              class="w-7 h-7 rounded-lg text-gray-500 hover:bg-gray-100 disabled:opacity-30" aria-label="Bajar">↓</button>
            <button type="button" :disabled="guardando" @click="quitarPaso(i)"
              class="w-7 h-7 rounded-lg text-gray-400 hover:text-red-500 hover:bg-gray-100 disabled:opacity-30" :aria-label="`Quitar ${nombre(p)}`">×</button>
          </li>
        </ol>
        <p v-else class="text-xs text-gray-400">Sin pasos: al arrancar la pieza se escogen a mano, como siempre.</p>
      </div>

      <div v-if="disponibles.length">
        <p class="text-xs text-gray-500 mb-1">Agregar paso</p>
        <div class="flex flex-wrap gap-1.5">
          <button
            v-for="t in disponibles" :key="t.clave" type="button" :disabled="guardando" @click="agregarPaso(t.clave)"
            class="px-3 py-1.5 rounded-full text-xs font-semibold border border-gray-300 bg-white text-gray-700 hover:border-blue-400 disabled:opacity-50"
          >+ {{ t.nombre }}</button>
        </div>
      </div>
    </div>
  </div>
</template>
