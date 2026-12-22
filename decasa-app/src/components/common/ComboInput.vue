<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'

const props = defineProps({
  modelValue:  { type: String,  default: '' },
  options:     { type: Array,   default: () => [] },
  placeholder: { type: String,  default: '' },
  disabled:    { type: Boolean, default: false },
  // Mapa opcional { opcion: url_foto } para mostrar un thumbnail junto a cada opción.
  images:      { type: Object,  default: () => ({}) },
})

const imagenActual = computed(() => props.images?.[props.modelValue] || '')

const emit = defineEmits(['update:modelValue'])

const inputRef = ref(null)
const abierto  = ref(false)
const local    = ref(props.modelValue ?? '')
const pos      = ref({ left: '0px', width: '0px' })

const filtradas = computed(() => {
  const term = local.value.trim().toLowerCase()
  if (!term) return props.options.slice(0, 30)
  return props.options.filter(o => o.toLowerCase().includes(term)).slice(0, 30)
})

// La lista va pegada al campo en la pantalla (fixed), hacia abajo si cabe y
// hacia arriba si no. Antes siempre colgaba hacia abajo: dentro de una hoja
// inferior, en el celular, quedaba por debajo de la pantalla o detrás del
// teclado y no se veía nada (usuario, 2026-12-22). Con el teclado abierto lo
// visible es `visualViewport`, no `innerHeight`.
const ALTO_MAX = 208
function actualizarPos() {
  if (!inputRef.value) return
  const r  = inputRef.value.getBoundingClientRect()
  const vv = window.visualViewport
  const altoVisible = vv ? vv.height + vv.offsetTop : window.innerHeight
  const abajo  = altoVisible - r.bottom - 8
  const arriba = r.top - 8
  const haciaArriba = abajo < Math.min(ALTO_MAX, 160) && arriba > abajo
  const alto = Math.max(96, Math.min(ALTO_MAX, haciaArriba ? arriba : abajo))
  pos.value = {
    left:  `${r.left}px`,
    width: `${r.width}px`,
    maxHeight: `${alto}px`,
    ...(haciaArriba
      ? { bottom: `${window.innerHeight - r.top + 2}px` }
      : { top: `${r.bottom + 2}px` }),
  }
}

function onInput(e) {
  local.value = e.target.value
  emit('update:modelValue', e.target.value)
  actualizarPos()
  abierto.value = true
}

function seleccionar(opt) {
  local.value = opt
  emit('update:modelValue', opt)
  abierto.value = false
}

function onFocus() {
  local.value = props.modelValue ?? ''
  actualizarPos()
  abierto.value = true
}

function onBlur() {
  setTimeout(() => { abierto.value = false }, 150)
}

watch(() => props.modelValue, v => {
  if (!abierto.value) local.value = v ?? ''
})

// Recalcula posición si la página hace scroll mientras el dropdown está abierto
function onScroll() { if (abierto.value) actualizarPos() }
window.addEventListener('scroll', onScroll, { passive: true, capture: true })
window.addEventListener('resize', onScroll, { passive: true })
// El teclado del celular cambia lo visible sin mover la página.
window.visualViewport?.addEventListener('resize', onScroll, { passive: true })
onBeforeUnmount(() => {
  window.removeEventListener('scroll', onScroll, { capture: true })
  window.removeEventListener('resize', onScroll)
  window.visualViewport?.removeEventListener('resize', onScroll)
})
</script>

<template>
  <div class="relative">
    <img
      v-if="imagenActual"
      :src="imagenActual"
      class="absolute left-1.5 top-1/2 -translate-y-1/2 w-7 h-7 rounded-md object-cover border border-gray-200 pointer-events-none"
    />
    <input
      ref="inputRef"
      :value="local"
      @input="onInput"
      @focus="onFocus"
      @blur="onBlur"
      :placeholder="placeholder"
      :disabled="disabled"
      autocomplete="off"
      :class="['w-full rounded-lg border border-gray-300 bg-white py-2 text-sm text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:bg-gray-100 disabled:text-gray-400', imagenActual ? 'pl-10 pr-3' : 'px-3']"
    />

    <Teleport to="body">
      <div
        v-if="abierto && filtradas.length > 0"
        :style="{ position: 'fixed', ...pos, zIndex: 9999 }"
        class="bg-white rounded-xl shadow-xl border border-gray-200 overflow-y-auto overscroll-contain divide-y divide-gray-100"
      >
        <button
          v-for="opt in filtradas"
          :key="opt"
          type="button"
          @mousedown.prevent="seleccionar(opt)"
          class="w-full text-left px-3 py-2.5 text-sm text-gray-800 hover:bg-blue-50 transition-colors flex items-center gap-2.5"
        >
          <img v-if="images?.[opt]" :src="images[opt]" class="w-8 h-8 rounded-md object-cover border border-gray-200 flex-shrink-0" />
          <span>{{ opt }}</span>
        </button>
      </div>
    </Teleport>
  </div>
</template>
