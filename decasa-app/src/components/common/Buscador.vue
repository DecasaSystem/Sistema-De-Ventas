<script setup>
/**
 * El buscador de toda la app (usuario, 2026-12-24): sugiere mientras se escribe,
 * perdona errores de dedo y, si no hay nada, propone "¿Quizás quisiste decir?".
 *
 *   <Buscador v-model="busqueda" fuente="ordenes" :sin-resultados="…" @buscar="buscar" />
 *   <Buscador v-model="busqueda" :nombres="lista.map(p => p.nombre)" :sin-resultados="…" />
 *
 * - `fuente`: de dónde salen los nombres (GET /buscador/{fuente}). `nombres`: si
 *   la pantalla ya los tiene cargados (no se pide nada).
 * - `buscar` sale cuando se deja de escribir, o de una al dar Enter, escoger o
 *   limpiar. La pantalla NO pone su propio `watch` con espera.
 *
 * El menú va encima de la pantalla: dentro de una hoja con scroll no se usa
 * (quedaría cortado); ahí va `QuisisteDecir` suelto.
 */
import { computed, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue'
import { MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import QuisisteDecir from './QuisisteDecir.vue'
import { nombresDe, normalizar, preparar, sugerir } from '@/utils/nombresBuscador'

const props = defineProps({
  modelValue:    { type: String, default: '' },
  placeholder:   { type: String, default: 'Buscar…' },
  fuente:        { type: String, default: '' },
  nombres:       { type: Array, default: null },
  sinResultados: { type: Boolean, default: false },
  espera:        { type: Number, default: 300 },
})
const emit = defineEmits(['update:modelValue', 'buscar'])

const id = useId()
const campo   = ref(null)
const abierto = ref(false)
const marcado = ref(-1)
const listos  = shallowRef([])

async function prender() {
  if (props.fuente) listos.value = await nombresDe(props.fuente)
}
watch(() => props.nombres, (n) => { if (n) listos.value = preparar(n) }, { immediate: true })

const sugeridos = computed(() => {
  if (!abierto.value) return { lista: [], parecidos: false }
  const r = sugerir(props.modelValue, listos.value)
  // Ya está escrito completo: no hay nada que sugerir.
  if (r.lista.length === 1 && normalizar(r.lista[0].nombre) === normalizar(props.modelValue.trim())) return { lista: [], parecidos: false }
  return r
})

let reloj = null
function avisar(ya) {
  clearTimeout(reloj)
  if (ya) emit('buscar')
  else reloj = setTimeout(() => emit('buscar'), props.espera)
}
onBeforeUnmount(() => clearTimeout(reloj))

function escribir(e) {
  if (!listos.value.length) prender()
  emit('update:modelValue', e.target.value)
  abierto.value = true
  marcado.value = -1
  avisar(false)
}
function usar(nombre) {
  emit('update:modelValue', nombre)
  abierto.value = false
  marcado.value = -1
  avisar(true)
}
function limpiar() {
  usar('')
  campo.value?.focus()
}
function mover(paso) {
  const n = sugeridos.value.lista.length
  if (!n) { abierto.value = true; return }
  marcado.value = (marcado.value + paso + (marcado.value < 0 && paso < 0 ? n + 1 : n)) % n
}
function enter() {
  const s = sugeridos.value.lista[marcado.value]
  if (s) return usar(s.nombre)
  abierto.value = false
  avisar(true)
  campo.value?.blur()   // en el celular baja el teclado y se ve la lista
}

/** El nombre partido para resaltar lo que ya se escribió. */
function partes(nombre) {
  const q = normalizar(props.modelValue.trim())
  const n = normalizar(nombre)
  const i = q && n.length === nombre.length ? n.indexOf(q) : -1
  return i < 0 ? ['', '', nombre] : [nombre.slice(0, i), nombre.slice(i, i + q.length), nombre.slice(i + q.length)]
}
</script>

<template>
  <div class="space-y-2">
    <div class="relative">
      <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400 pointer-events-none" />
      <input
        ref="campo"
        :value="modelValue"
        type="text" inputmode="search" enterkeyhint="search" autocomplete="off" autocapitalize="off" spellcheck="false"
        role="combobox" aria-autocomplete="list" :aria-expanded="sugeridos.lista.length > 0" :aria-controls="id"
        :aria-activedescendant="marcado >= 0 ? `${id}-${marcado}` : undefined"
        :aria-label="placeholder"
        :placeholder="placeholder"
        @input="escribir"
        @focus="prender"
        @blur="abierto = false"
        @keydown.down.prevent="mover(1)"
        @keydown.up.prevent="mover(-1)"
        @keydown.enter.prevent="enter"
        @keydown.esc="abierto = false"
        class="w-full rounded-lg border border-gray-300 bg-white pl-10 pr-10 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
      />
      <button
        v-if="modelValue" type="button" @click="limpiar" aria-label="Limpiar la búsqueda"
        class="absolute right-1 top-1/2 -translate-y-1/2 p-2 text-gray-400 hover:text-gray-600"
      ><XMarkIcon class="w-5 h-5" /></button>

      <!-- mousedown.prevent: que tocar una no le quite el foco al campo (se cerraría antes del clic). -->
      <div
        v-if="sugeridos.lista.length" :id="id" role="listbox" @mousedown.prevent
        class="menu absolute z-30 inset-x-0 top-full mt-1 bg-white border border-gray-200 rounded-xl shadow-lg overflow-hidden"
      >
        <p v-if="sugeridos.parecidos" class="px-3 pt-2 text-xs text-gray-500">¿Quizás quisiste decir?</p>
        <button
          v-for="(s, i) in sugeridos.lista" :key="s.clave" :id="`${id}-${i}`"
          type="button" role="option" tabindex="-1" :aria-selected="i === marcado"
          @click="usar(s.nombre)" @mousemove="marcado = i"
          :class="['w-full flex items-baseline justify-between gap-3 px-3 py-2.5 text-left text-sm', i === marcado ? 'bg-blue-50' : '']"
        >
          <span class="min-w-0 text-gray-800"><template v-for="(p, k) in partes(s.nombre)" :key="k"><b v-if="k === 1">{{ p }}</b><template v-else>{{ p }}</template></template></span>
          <span v-if="s.detalle" class="shrink-0 text-xs text-gray-500">{{ s.detalle }}</span>
        </button>
      </div>
    </div>
    <QuisisteDecir
      v-if="sinResultados && modelValue.trim()"
      :texto="modelValue" :fuente="fuente" :nombres="nombres" @usar="usar"
    />
  </div>
</template>
