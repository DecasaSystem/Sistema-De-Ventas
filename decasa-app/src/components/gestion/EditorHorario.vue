<script setup>
/**
 * Edita un horario de atención con la forma que guarda el servidor
 * (App\Support\SedesYHorario) y que leen los agentes de chat:
 *
 *   { lunes_a_viernes: { abre, cierra, ultima_cita } | null,
 *     sabado: …, domingo: …, cerrado_en_festivos: bool }
 *
 * Lo usan el horario general (Gestión → Ajustes) y el horario propio de una
 * sede (Gestión → Tiendas). Las horas van "HH:MM" en hora de Colombia; el
 * servidor vuelve a revisar que el cierre sea después de abrir y que la
 * última cita quede adentro.
 */
import { problemaDia } from '@/utils/horario'

const modelo = defineModel({ type: Object, required: true })

const GRUPOS = [
  { clave: 'lunes_a_viernes', nombre: 'Lunes a viernes' },
  { clave: 'sabado',          nombre: 'Sábados' },
  { clave: 'domingo',         nombre: 'Domingos' },
]

const DE_ENTRADA = { abre: '08:00', cierra: '12:00', ultima_cita: '' }

function abre(clave) {
  return !!modelo.value[clave]
}

function alternar(clave) {
  modelo.value = { ...modelo.value, [clave]: abre(clave) ? null : { ...DE_ENTRADA } }
}

function cambiar(clave, campo, valor) {
  modelo.value = { ...modelo.value, [clave]: { ...modelo.value[clave], [campo]: valor } }
}

const problema = problemaDia

const campoHora = 'w-full rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <div class="space-y-3">
    <div v-for="g in GRUPOS" :key="g.clave" class="space-y-2">
      <label class="flex items-center gap-2.5 cursor-pointer select-none">
        <button
          type="button" role="switch" :aria-checked="abre(g.clave)" @click="alternar(g.clave)"
          :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0',
            abre(g.clave) ? 'bg-blue-600' : 'bg-gray-300']"
        >
          <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
            abre(g.clave) ? 'translate-x-5' : 'translate-x-0.5']" />
        </button>
        <span class="text-sm font-semibold text-gray-700 flex-1">{{ g.nombre }}</span>
        <span v-if="!abre(g.clave)" class="text-xs text-gray-400">Cerrado</span>
      </label>

      <div v-if="abre(g.clave)" class="pl-12 space-y-1">
        <div class="grid grid-cols-3 gap-2">
          <label class="text-xs text-gray-500">
            Abre
            <input type="time" :value="modelo[g.clave].abre" @input="cambiar(g.clave, 'abre', $event.target.value)" :class="campoHora" />
          </label>
          <label class="text-xs text-gray-500">
            Cierra
            <input type="time" :value="modelo[g.clave].cierra" @input="cambiar(g.clave, 'cierra', $event.target.value)" :class="campoHora" />
          </label>
          <label class="text-xs text-gray-500">
            Última cita
            <input type="time" :value="modelo[g.clave].ultima_cita ?? ''" @input="cambiar(g.clave, 'ultima_cita', $event.target.value)" :class="campoHora" />
          </label>
        </div>
        <p v-if="problema(modelo[g.clave])" class="text-xs text-red-600">{{ problema(modelo[g.clave]) }}</p>
      </div>
    </div>

    <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer select-none">
      <input
        type="checkbox" :checked="modelo.cerrado_en_festivos !== false"
        @change="modelo = { ...modelo, cerrado_en_festivos: $event.target.checked }"
        class="rounded border-gray-300 text-blue-600"
      />
      Cerrado en festivos de Colombia
    </label>
  </div>
</template>
