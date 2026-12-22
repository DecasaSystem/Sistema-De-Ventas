<script setup>
/**
 * Quién tiene apartado un producto: las órdenes y, en la fábrica, los surtidos
 * que esperan respuesta (también retienen stock hasta que la tienda acepte).
 *
 * La misma lista en Inventario y en la Reserva (usuario, 2026-12-22: "que
 * saliera como en inventario"). Cada orden abre su detalle.
 */
import { ChevronRightIcon, TruckIcon } from '@heroicons/vue/24/outline'
import BadgeEstado from '@/components/common/BadgeEstado.vue'

defineProps({
  ordenes:       { type: Array, default: () => [] },
  surtidos:      { type: Array, default: () => [] },
  // Con una tienda puntual no se repite su nombre en cada fila.
  mostrarTienda: { type: Boolean, default: true },
})
const emit = defineEmits(['ir-orden'])

function unidades(n) {
  return `${n} unidad${n === 1 ? '' : 'es'}`
}
function fecha(iso) {
  return iso ? new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short' }) : ''
}
</script>

<template>
  <button
    v-for="r in ordenes"
    :key="'o' + r.orden_id"
    type="button"
    @click="emit('ir-orden', r)"
    class="w-full text-left flex items-start gap-3 py-2.5 border-b border-gray-50 last:border-0 hover:bg-gray-50 rounded-lg px-1 -mx-1 transition-colors"
  >
    <div class="flex-1 min-w-0">
      <div class="flex items-center gap-2 flex-wrap">
        <span class="text-sm font-semibold text-gray-800">{{ r.orden_referencia }}</span>
        <BadgeEstado :estado="r.estado" />
        <span class="text-xs text-gray-400">{{ unidades(r.cantidad) }}</span>
      </div>
      <p class="text-xs text-gray-600 truncate mt-0.5">{{ r.cliente_nombre ?? 'Sin cliente' }}</p>
      <p class="text-xs text-gray-400 truncate">
        {{ r.vendedor_nombre ?? 'Sin vendedor' }}<span v-if="r.covendedor_nombre"> + {{ r.covendedor_nombre }}</span>
        <span v-if="mostrarTienda && r.tienda_nombre"> · {{ r.tienda_nombre }}</span>
      </p>
    </div>
    <ChevronRightIcon class="w-4 h-4 text-gray-300 flex-shrink-0 mt-1" />
  </button>

  <!-- Surtidos: no se abren (no tienen detalle propio); se ven en Surtir. -->
  <div
    v-for="s in surtidos"
    :key="'s' + s.surtido_tienda_id"
    class="flex items-start gap-3 py-2.5 border-b border-gray-50 last:border-0 px-1 -mx-1"
  >
    <div class="flex-1 min-w-0">
      <div class="flex items-center gap-2 flex-wrap">
        <span class="text-sm font-semibold text-gray-800">Surtido #{{ s.surtido_id }}</span>
        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-purple-100 text-purple-700">
          <TruckIcon class="w-3.5 h-3.5" />
          {{ s.programado_para ? `Programado ${fecha(s.programado_para)}` : 'Esperando que lo reciban' }}
        </span>
        <span class="text-xs text-gray-400">{{ unidades(s.cantidad) }}</span>
      </div>
      <p class="text-xs text-gray-600 truncate mt-0.5">Para {{ s.destino_nombre ?? '—' }}</p>
      <p class="text-xs text-gray-400 truncate">
        Lo recibe {{ s.recibe_nombre ?? 'sin escoger' }}<span v-if="s.enviado_en"> · enviado {{ fecha(s.enviado_en) }}</span>
      </p>
    </div>
  </div>
</template>
