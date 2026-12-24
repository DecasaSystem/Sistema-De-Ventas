<script setup>
/**
 * Escoger UNA cosa de una lista, con buscador. Reemplaza al <select> nativo
 * donde la gente tiene que decidir algo con cuidado (usuario, 2026-12-09: "algo
 * más bonito y estético que un select todo feo, mejor una lista con buscador").
 * Primero se usó en "reemplazar por…" de variantes y tipos.
 *
 * Cada opción: { id, nombre, detalle?, foto?, chip?, chipTono?, buscar? }
 *   - detalle: línea gris debajo del nombre (stock, precio…).
 *   - foto: miniatura. Si ninguna trae foto no hay columna de miniaturas
 *     (una inicial "1" en un cuadrito para "1.40" no dice nada).
 *   - chip / chipTono ('azul' | 'ambar' | 'verde' | 'gris'): etiqueta a la derecha.
 *   - buscar: texto extra que también encuentra la opción.
 * El buscador sale solo cuando hay más de `buscarDesde` opciones; con pocas
 * estorba más de lo que ayuda.
 */
import QuisisteDecir from './QuisisteDecir.vue'
import { ref, computed, nextTick } from 'vue'
import { MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { CheckCircleIcon } from '@heroicons/vue/24/solid'
import { cloudinaryOpt } from '@/utils/cloudinary'

const props = defineProps({
  modelValue:  { type: [Number, String], default: '' },
  opciones:    { type: Array, required: true },
  placeholder: { type: String, default: 'Buscar…' },
  buscarDesde: { type: Number, default: 5 },
  etiqueta:    { type: String, default: '' },   // para lectores de pantalla
})
const emit = defineEmits(['update:modelValue'])

const texto = ref('')
const lista = ref(null)

// Sin tildes ni mayúsculas: "sofa" encuentra "Sofá".
const normal = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim()

const conFotos = computed(() => props.opciones.some(o => o.foto))
const conBuscador = computed(() => props.opciones.length > props.buscarDesde)
const filtradas = computed(() => {
  const palabras = normal(texto.value).split(/\s+/).filter(Boolean)
  if (!palabras.length) return props.opciones
  return props.opciones.filter(o => {
    const donde = normal(`${o.nombre} ${o.detalle ?? ''} ${o.buscar ?? ''}`)
    return palabras.every(p => donde.includes(p))
  })
})

const elegida = (o) => String(o.id) === String(props.modelValue)
const escoger = (o) => emit('update:modelValue', o.id)

// Enter en el buscador escoge la primera que quedó; flecha abajo baja a la lista.
function alTeclear(e) {
  if (e.key === 'Enter') {
    e.preventDefault()
    if (filtradas.value.length) escoger(filtradas.value[0])
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    lista.value?.querySelector('button')?.focus()
  }
}
function moverEnLista(e) {
  if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return
  e.preventDefault()
  const botones = [...(lista.value?.querySelectorAll('button') ?? [])]
  const i = botones.indexOf(document.activeElement)
  botones[e.key === 'ArrowDown' ? Math.min(i + 1, botones.length - 1) : Math.max(i - 1, 0)]?.focus()
}
function limpiar(e) {
  texto.value = ''
  nextTick(() => e.target.closest('[data-lista-escoger]')?.querySelector('input')?.focus())
}

const TONOS = {
  azul:  'bg-blue-100 text-blue-700',
  ambar: 'bg-amber-100 text-amber-700',
  verde: 'bg-emerald-100 text-emerald-700',
  gris:  'bg-gray-100 text-gray-600',
}
</script>

<template>
  <!-- min-w-0 + w-full: dentro de un <fieldset> o un flex, un nombre largo no puede
       ensanchar la lista más que la hoja (pasó: la hoja se salía por la derecha en el celular). -->
  <div data-lista-escoger class="w-full min-w-0 rounded-xl border border-gray-200 bg-white overflow-hidden">
    <div v-if="conBuscador" class="relative border-b border-gray-100">
      <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none" />
      <input v-model="texto" type="text" inputmode="search" enterkeyhint="search" autocomplete="off" :placeholder="placeholder" :aria-label="placeholder" @keydown="alTeclear"
        class="w-full bg-transparent pl-9 pr-9 py-2.5 text-sm text-gray-800 placeholder-gray-400 focus:outline-none" />
      <button v-if="texto" type="button" @click="limpiar" aria-label="Borrar la búsqueda"
        class="absolute right-2 top-1/2 -translate-y-1/2 p-1 rounded-full text-gray-400 hover:text-gray-600 hover:bg-gray-100">
        <XMarkIcon class="w-4 h-4" />
      </button>
    </div>

    <div ref="lista" role="listbox" :aria-label="etiqueta || placeholder" @keydown="moverEnLista"
      class="max-h-64 overflow-y-auto divide-y divide-gray-100">
      <button v-for="o in filtradas" :key="o.id" type="button" role="option" :aria-selected="elegida(o)"
        @click="escoger(o)"
        :class="['w-full min-w-0 flex items-center gap-3 px-3 py-2.5 text-left transition-colors focus:outline-none focus-visible:bg-gray-50',
          elegida(o) ? 'bg-blue-50' : 'hover:bg-gray-50']">
        <template v-if="conFotos">
          <img v-if="o.foto" :src="cloudinaryOpt(o.foto, 80)" alt="" data-sin-visor
            class="w-9 h-9 rounded-lg object-cover bg-gray-100 shrink-0" />
          <span v-else class="w-9 h-9 rounded-lg bg-gray-100 shrink-0" aria-hidden="true"></span>
        </template>

        <span class="min-w-0 flex-1">
          <span :class="['block text-sm break-words line-clamp-2', elegida(o) ? 'font-semibold text-blue-700' : 'font-medium text-gray-800']">{{ o.nombre }}</span>
          <span v-if="o.detalle" class="block text-xs text-gray-500 break-words line-clamp-2">{{ o.detalle }}</span>
        </span>

        <span v-if="o.chip" :class="['text-xs font-semibold rounded-full px-2 py-0.5 shrink-0 whitespace-nowrap', TONOS[o.chipTono] ?? TONOS.gris]">{{ o.chip }}</span>
        <CheckCircleIcon v-if="elegida(o)" class="w-5 h-5 text-blue-600 shrink-0" />
        <span v-else class="w-5 h-5 rounded-full border-2 border-gray-300 shrink-0" aria-hidden="true"></span>
      </button>

      <p v-if="!filtradas.length" class="px-3 py-6 text-center text-sm text-gray-400">
        Nada coincide con "{{ texto }}".
      </p>
      <QuisisteDecir v-if="!filtradas.length" class="px-3 pb-3" :texto="texto" :nombres="opciones" @usar="texto = $event" />
    </div>
  </div>
</template>
