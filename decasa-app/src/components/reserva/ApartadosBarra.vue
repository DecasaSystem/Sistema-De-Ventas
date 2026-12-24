<script setup>
/**
 * Arriba de la Reserva: ver todo o solo un apartado, y crear o cambiar los
 * apartados (usuario, 2026-12-24: "para saber qué hay en cada apartado y luego
 * poder ver qué tenemos en general en todos").
 */
import { ref } from 'vue'
import { MapPinIcon, PlusIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import ApartadosHoja from './ApartadosHoja.vue'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const props = defineProps({
  tipo: { type: String, required: true },   // 'terminados' | 'prefabricados'
})

const { secciones, sin, filtro } = useSeccionesReserva()
const editando = ref(false)

const chip = (activo) => ['shrink-0 rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors',
  activo ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300 hover:border-gray-400']
</script>

<template>
  <div>
    <button v-if="!secciones.length" type="button" @click="editando = true"
      class="w-full flex items-center gap-2 rounded-xl border border-dashed border-gray-300 bg-white px-3 py-2.5 text-left hover:border-blue-400">
      <MapPinIcon class="w-5 h-5 text-blue-600 flex-shrink-0" />
      <span class="flex-1 min-w-0">
        <span class="block text-sm font-semibold text-gray-800">Crear apartados</span>
        <span class="block text-xs text-gray-500">Salas o bodegas con su nombre, para saber dónde está cada cosa.</span>
      </span>
      <PlusIcon class="w-4 h-4 text-gray-400 flex-shrink-0" />
    </button>

    <div v-else class="flex items-center gap-2">
      <MapPinIcon class="w-4 h-4 text-gray-400 flex-shrink-0" aria-label="Apartados" />
      <FilaDesliza caja="flex-1" class="flex gap-1.5 overflow-x-auto scrollbar-hide">
        <button type="button" :class="chip(filtro === '')" @click="filtro = ''">Todos los apartados</button>
        <button v-for="s in secciones" :key="s.id" type="button" :class="chip(filtro === s.id)" @click="filtro = s.id">
          {{ s.nombre }} <span class="opacity-60">· {{ s[props.tipo] }}</span>
        </button>
        <button type="button" :class="chip(filtro === 'sin')" @click="filtro = 'sin'">
          Sin apartado <span class="opacity-60">· {{ sin[props.tipo] }}</span>
        </button>
      </FilaDesliza>
      <button type="button" @click="editando = true" class="flex-shrink-0 text-blue-600 p-1" title="Crear o cambiar apartados" aria-label="Crear o cambiar apartados">
        <PencilSquareIcon class="w-5 h-5" />
      </button>
    </div>

    <ApartadosHoja :show="editando" @close="editando = false" />
  </div>
</template>
