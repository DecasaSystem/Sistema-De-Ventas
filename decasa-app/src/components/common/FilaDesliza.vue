<script setup>
/**
 * Una fila que se pasa de lado, con flechas (usuario, 2026-12-24: "cuando estoy
 * en un computador, literalmente no puedo pasar porque con el clic no puedo
 * pasar, necesito flechitas"). En el celular se desliza con el dedo y las
 * flechas no salen; en el computador salen solo si hay algo escondido.
 *
 * Toda fila o tabla con `overflow-x-auto` va con esto, no con un div suelto.
 * Las clases y atributos van a la fila; `caja` va al contenedor (ej. "flex-1").
 * Con `tabla`, las flechas van encima para no tapar cifras.
 */
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

defineOptions({ inheritAttrs: false })
defineProps({
  etiqueta: { type: String, default: 'div' },
  caja:     { type: String, default: '' },
  tabla:    { type: Boolean, default: false },
})

const fila   = ref(null)
const hayIzq = ref(false)
const hayDer = ref(false)

function medir() {
  const el = fila.value
  if (!el) return
  hayIzq.value = el.scrollLeft > 1
  hayDer.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 1
}

// Casi una pantalla de la fila: lo que quedó cortado se vuelve a ver entero.
function pasar(lado) {
  const el = fila.value
  el?.scrollBy({ left: lado * Math.max(120, el.clientWidth * 0.7), behavior: 'smooth' })
}

// El ancho cambia solo (pantalla, pestaña que aparece) y el contenido llega
// después (categorías, tiendas): se vuelve a medir en ambos casos.
let tam = null
let contenido = null
onMounted(() => {
  tam = new ResizeObserver(medir)
  tam.observe(fila.value)
  contenido = new MutationObserver(medir)
  contenido.observe(fila.value, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['style', 'class'] })
  medir()
})
onBeforeUnmount(() => { tam?.disconnect(); contenido?.disconnect() })

defineExpose({ el: fila })
</script>

<template>
  <div class="relative isolate min-w-0" :class="caja">
    <div v-if="tabla && (hayIzq || hayDer)" class="flechas-encima justify-end gap-1.5 mb-1">
      <button type="button" tabindex="-1" :disabled="!hayIzq" @click.stop="pasar(-1)" aria-label="Ver lo de la izquierda"
        class="w-8 h-8 flex items-center justify-center rounded-full bg-white border border-gray-300 text-gray-700 disabled:opacity-30">
        <ChevronLeftIcon class="w-4 h-4" />
      </button>
      <button type="button" tabindex="-1" :disabled="!hayDer" @click.stop="pasar(1)" aria-label="Ver lo de la derecha"
        class="w-8 h-8 flex items-center justify-center rounded-full bg-white border border-gray-300 text-gray-700 disabled:opacity-30">
        <ChevronRightIcon class="w-4 h-4" />
      </button>
    </div>

    <!-- `load`: las miniaturas cambian el ancho cuando terminan de llegar. -->
    <component :is="etiqueta" ref="fila" v-bind="$attrs" :class="{ 'sin-barra': !tabla }"
      @scroll.passive="medir" @load.capture="medir">
      <slot />
    </component>

    <template v-if="!tabla">
      <button v-if="hayIzq" type="button" tabindex="-1" @click.stop="pasar(-1)" aria-label="Ver lo de la izquierda"
        class="flecha left-0 bg-white border border-gray-300 text-gray-700 shadow-md">
        <ChevronLeftIcon class="w-4 h-4" />
      </button>
      <button v-if="hayDer" type="button" tabindex="-1" @click.stop="pasar(1)" aria-label="Ver lo de la derecha"
        class="flecha right-0 bg-white border border-gray-300 text-gray-700 shadow-md">
        <ChevronRightIcon class="w-4 h-4" />
      </button>
    </template>
  </div>
</template>

<style scoped>
/* En las filas de pastillas la barra gris sobra: para eso están las flechas.
   Las tablas la conservan. */
.sin-barra { scrollbar-width: none; }
.sin-barra::-webkit-scrollbar { display: none; }

/* Solo con ratón: con el dedo se desliza y la flecha taparía una pastilla. */
.flecha, .flechas-encima { display: none; }
@media (any-hover: hover) and (any-pointer: fine) {
  .flechas-encima { display: flex; }
  .flecha {
    display: flex;
    position: absolute;
    top: 50%;
    z-index: 10;
    width: 2rem;
    height: 2rem;
    transform: translateY(-50%);
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
  }
}
</style>
