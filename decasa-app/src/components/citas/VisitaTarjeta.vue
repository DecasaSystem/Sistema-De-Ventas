<script setup>
// Una visita o tarea asignada (Citas → Visitas). Los botones que salen
// dependen de quién mira: la marca quien la tiene que hacer, la cancela quien
// la asignó, y un supervisor puede todo. El servidor vuelve a revisarlo.
import { computed } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { hoyBogota } from '@/utils/fechas'
import {
  MapPinIcon, PhoneIcon, ClockIcon, UserIcon, CheckCircleIcon, XCircleIcon,
  PencilSquareIcon, ClipboardDocumentListIcon, ArrowRightIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  visita:    { type: Object, required: true },
  resaltada: { type: Boolean, default: false },
})
const emit = defineEmits(['realizada', 'no-realizada', 'editar', 'cancelar'])

const auth = useAuthStore()
const v = computed(() => props.visita)
const yo = computed(() => auth.usuario?.id)

const pendiente  = computed(() => v.value.estado === 'pendiente')
const esMia      = computed(() => v.value.asignado_a_id === yo.value)
const laAsigne   = computed(() => v.value.asignado_por_id === yo.value)
const puedeCerrar   = computed(() => pendiente.value && (esMia.value || auth.isSupervisor))
const puedeEditar   = computed(() => pendiente.value && (esMia.value || laAsigne.value || auth.isSupervisor))
const puedeCancelar = computed(() => pendiente.value && (laAsigne.value || auth.isSupervisor))
const atrasada      = computed(() => pendiente.value && v.value.fecha && v.value.fecha < hoyBogota())

const ESTADOS = {
  pendiente:    { label: 'Pendiente',    cls: 'bg-amber-100 text-amber-700' },
  realizada:    { label: 'Realizada',    cls: 'bg-green-100 text-green-700' },
  no_realizada: { label: 'No realizada', cls: 'bg-red-100 text-red-700' },
  cancelada:    { label: 'Cancelada',    cls: 'bg-gray-100 text-gray-600' },
}
const chip = computed(() => ESTADOS[v.value.estado] ?? { label: v.value.estado, cls: 'bg-gray-100 text-gray-600' })

function fechaTexto(f) {
  if (!f) return 'Sin fecha: cuando pueda'
  const d = new Date(f + 'T12:00:00')
  const texto = d.toLocaleDateString('es-CO', { weekday: 'long', day: 'numeric', month: 'short' })
  return texto.charAt(0).toUpperCase() + texto.slice(1)
}
function cuandoCerro(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })
}
const mapa = computed(() => v.value.direccion
  ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(v.value.direccion)}`
  : null)
</script>

<template>
  <div :class="['bg-white rounded-xl shadow-sm border p-4 transition-shadow',
                resaltada ? 'border-amber-400 ring-2 ring-amber-300' : 'border-gray-100']">
    <!-- Encabezado -->
    <div class="flex items-start justify-between gap-2 mb-2">
      <div class="min-w-0">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-amber-600">
          {{ v.tipo === 'tarea' ? '📋 Tarea' : '📍 Visita' }}
        </p>
        <p class="font-semibold text-gray-800 text-sm">{{ v.titulo }}</p>
        <p v-if="v.nombre_cliente" class="text-xs text-gray-600 mt-0.5 flex items-center gap-1">
          <UserIcon class="w-3 h-3 flex-shrink-0" /> {{ v.nombre_cliente }}
        </p>
      </div>
      <div class="flex flex-col items-end gap-1 flex-shrink-0">
        <span :class="['text-[11px] font-semibold px-2 py-0.5 rounded-full', chip.cls]">{{ chip.label }}</span>
        <span v-if="atrasada" class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-red-100 text-red-700">Atrasada</span>
      </div>
    </div>

    <!-- Cuándo, dónde, contacto -->
    <div class="border-l-2 border-amber-400 pl-3 space-y-1 text-xs mb-3">
      <p class="text-gray-700 font-medium flex items-center gap-1">
        <ClockIcon class="w-3.5 h-3.5 flex-shrink-0" />
        {{ fechaTexto(v.fecha) }}<template v-if="v.hora"> · {{ v.hora }}</template>
      </p>
      <a v-if="v.direccion" :href="mapa" target="_blank" rel="noopener" data-sin-visor
         class="text-blue-600 flex items-start gap-1 hover:underline">
        <MapPinIcon class="w-3.5 h-3.5 flex-shrink-0 mt-px" /> <span>{{ v.direccion }}</span>
      </a>
      <a v-if="v.telefono" :href="`tel:${v.telefono}`" class="text-blue-600 flex items-center gap-1 hover:underline">
        <PhoneIcon class="w-3.5 h-3.5 flex-shrink-0" /> {{ v.telefono }}
      </a>
      <router-link v-if="v.orden" :to="{ name: 'orden-detalle', params: { id: v.orden.id } }"
                   class="text-blue-600 flex items-center gap-1 hover:underline">
        <ClipboardDocumentListIcon class="w-3.5 h-3.5 flex-shrink-0" /> Orden {{ v.orden.referencia }}
      </router-link>
      <p v-if="v.detalle" class="text-gray-500 whitespace-pre-line">{{ v.detalle }}</p>
    </div>

    <!-- Quién a quién -->
    <p class="text-[11px] text-gray-400 flex items-center gap-1 flex-wrap mb-3">
      <span>{{ v.asignado_por?.nombre ?? '—' }}</span>
      <ArrowRightIcon class="w-3 h-3" />
      <span :class="esMia ? 'font-semibold text-gray-600' : ''">{{ esMia ? 'Tú' : v.asignado_a?.nombre }}</span>
    </p>

    <!-- Cómo terminó -->
    <div v-if="!pendiente" class="text-xs bg-gray-50 rounded-lg p-2 mb-1">
      <p class="text-gray-700 whitespace-pre-line">{{ v.resultado || 'Sin comentarios.' }}</p>
      <p class="text-[11px] text-gray-400 mt-1">{{ v.cerrada_por?.nombre }} · {{ cuandoCerro(v.cerrada_at) }}</p>
    </div>

    <!-- Acciones -->
    <div v-if="pendiente && (puedeCerrar || puedeEditar || puedeCancelar)" class="flex items-center justify-between gap-2 flex-wrap">
      <div class="flex items-center gap-3">
        <button v-if="puedeEditar" @click="emit('editar', v)"
                class="flex items-center gap-1 text-xs text-gray-500 hover:text-gray-700">
          <PencilSquareIcon class="w-3.5 h-3.5" /> Editar
        </button>
        <button v-if="puedeCancelar" @click="emit('cancelar', v)"
                class="text-xs text-gray-400 hover:text-red-600">Cancelar</button>
      </div>
      <div v-if="puedeCerrar" class="flex items-center gap-2">
        <button @click="emit('no-realizada', v)"
                class="flex items-center gap-1 text-xs px-3 py-1.5 bg-red-100 text-red-600 rounded-lg font-semibold hover:bg-red-200">
          <XCircleIcon class="w-3.5 h-3.5" /> No realizada
        </button>
        <button @click="emit('realizada', v)"
                class="flex items-center gap-1 text-xs px-3 py-1.5 bg-green-600 text-white rounded-lg font-semibold hover:bg-green-700">
          <CheckCircleIcon class="w-3.5 h-3.5" /> Realizada
        </button>
      </div>
    </div>
  </div>
</template>
