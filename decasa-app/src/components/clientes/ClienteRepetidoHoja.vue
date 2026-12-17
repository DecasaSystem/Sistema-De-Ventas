<script setup>
/**
 * "Parece que este cliente ya existe": sale al tocar Guardar en el cliente
 * nuevo de Nueva orden (usuario, 2026-12-15). Se escoge el que ya está o se
 * confirma que es otra persona. Con la misma cédula no hay "es otra persona":
 * no se puede repetir, así que se usa el que existe o se corrige el número.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import ClientesRepetidosLista from './ClientesRepetidosLista.vue'

const props = defineProps({
  clientes: { type: Array, required: true },
})
const emit = defineEmits(['usar', 'crear', 'cerrar'])

const mismaCedula = computed(() => props.clientes.some(c => c.misma_cedula))

function alTeclear(e) { if (e.key === 'Escape') emit('cerrar') }
onMounted(() => window.addEventListener('keydown', alTeclear))
onBeforeUnmount(() => window.removeEventListener('keydown', alTeclear))
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-[80] flex items-end sm:items-center justify-center bg-black/40" @click.self="emit('cerrar')">
      <div role="alertdialog" aria-modal="true" aria-labelledby="cliente-repetido-titulo"
        class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[85vh] flex flex-col">
        <div class="px-5 pt-5 pb-3 flex gap-3">
          <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 bg-amber-100 text-amber-600">
            <ExclamationTriangleIcon class="w-5 h-5" />
          </div>
          <div class="min-w-0 flex-1 pt-0.5">
            <h3 id="cliente-repetido-titulo" class="text-base font-bold text-gray-800">
              {{ mismaCedula ? 'Este cliente ya existe' : 'Parece que este cliente ya existe' }}
            </h3>
            <p class="mt-1 text-sm text-gray-600 break-words">
              <template v-if="mismaCedula">Esa cédula o NIT ya está registrada. Usa el cliente que ya está, o corrige el número si quedó mal escrito.</template>
              <template v-else>Si es la misma persona, usa el que ya está para que no quede dos veces.</template>
            </p>
          </div>
        </div>
        <div class="px-5 pb-3 overflow-y-auto">
          <ClientesRepetidosLista :clientes="clientes" @usar="emit('usar', $event)" />
        </div>
        <div class="flex gap-2 px-5 pb-5 pt-1">
          <button type="button" @click="emit('cerrar')"
            class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm text-gray-600 hover:bg-gray-50">
            {{ mismaCedula ? 'Corregir los datos' : 'Volver' }}
          </button>
          <button v-if="!mismaCedula" type="button" @click="emit('crear')"
            class="flex-1 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-sm font-semibold">
            Es otra persona, crear
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
