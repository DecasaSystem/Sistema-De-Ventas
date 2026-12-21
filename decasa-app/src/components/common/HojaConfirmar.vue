<script setup>
/**
 * La hoja de confirmar de toda la app (ver composables/useConfirmar.js).
 * Montada una sola vez en App.vue, encima de cualquier otra hoja.
 */
import { computed, nextTick, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { ExclamationTriangleIcon, TrashIcon, QuestionMarkCircleIcon } from '@heroicons/vue/24/outline'
import { useConfirmar } from '@/composables/useConfirmar'

const { pedido, responder } = useConfirmar()
const botonSi = ref(null)

const parrafos = computed(() => String(pedido.value?.texto ?? '')
  .split('\n').map(l => l.trim()).filter(Boolean))

const estilo = computed(() => ({
  peligro: { icono: TrashIcon, circulo: 'bg-red-100 text-red-600', boton: 'bg-red-600 hover:bg-red-700' },
  aviso:   { icono: ExclamationTriangleIcon, circulo: 'bg-amber-100 text-amber-600', boton: 'bg-amber-600 hover:bg-amber-700' },
  normal:  { icono: QuestionMarkCircleIcon, circulo: 'bg-blue-100 text-blue-600', boton: 'bg-blue-600 hover:bg-blue-700' },
}[pedido.value?.tono] ?? { icono: QuestionMarkCircleIcon, circulo: 'bg-blue-100 text-blue-600', boton: 'bg-blue-600 hover:bg-blue-700' }))

// Al abrir, el foco va al botón: Enter confirma y Escape cancela, como la de antes.
watch(pedido, async (p) => { if (p) { await nextTick(); botonSi.value?.focus() } })

function alTeclear(e) {
  if (!pedido.value) return
  if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); responder(false) }
}
onMounted(() => window.addEventListener('keydown', alTeclear, true))
onBeforeUnmount(() => window.removeEventListener('keydown', alTeclear, true))
</script>

<template>
  <!-- La pregunta va siempre encima de lo que la pidió: panel de avisos (110), personalizar
       barra y recortar video (120), visor de fotos (150). Solo los toasts y la carga (200)
       van más arriba. Con z-[90] "Borrar todas" de la campana salía detrás del panel. -->
  <Teleport to="body">
    <Transition enter-active-class="transition-opacity duration-150" enter-from-class="opacity-0"
                leave-active-class="transition-opacity duration-100" leave-to-class="opacity-0">
      <div v-if="pedido" class="fixed inset-0 z-[180] flex items-end sm:items-center justify-center bg-black/40"
           @click.self="responder(false)">
        <div role="alertdialog" aria-modal="true" aria-labelledby="hoja-confirmar-titulo"
             class="bg-white w-full sm:max-w-sm rounded-t-2xl sm:rounded-2xl shadow-xl">
          <div class="px-5 pt-5 pb-4 flex gap-3">
            <div :class="['w-10 h-10 rounded-full flex items-center justify-center shrink-0', estilo.circulo]">
              <component :is="estilo.icono" class="w-5 h-5" />
            </div>
            <div class="min-w-0 flex-1 pt-0.5">
              <h3 id="hoja-confirmar-titulo" class="text-base font-bold text-gray-800">{{ pedido.titulo }}</h3>
              <p v-for="(p, i) in parrafos" :key="i" class="mt-1.5 text-sm text-gray-600 break-words">{{ p }}</p>
            </div>
          </div>
          <div class="flex gap-2 px-5 pb-5 pt-1">
            <button type="button" @click="responder(false)"
              class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm text-gray-600 hover:bg-gray-50">{{ pedido.cancelar }}</button>
            <button ref="botonSi" type="button" @click="responder(true)"
              :class="['flex-1 py-2.5 rounded-xl text-white text-sm font-semibold', estilo.boton]">{{ pedido.boton }}</button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
