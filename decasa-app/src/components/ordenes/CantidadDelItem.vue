<script setup>
/**
 * Cuántas unidades lleva un producto que ya está en la orden, en Editar orden
 * (usuario, 2026-12-30: "hicieron la orden con 3 sillas y en realidad eran 4").
 *
 * Un juego completo sube y baja de a juegos: en la base la cantidad va en
 * piezas. No se baja de lo que el cliente ya tiene. Lo que falta por revisar
 * (que haya stock, lo que va en un camión) lo dice el servidor al guardar.
 */
import { computed } from 'vue'
import { MinusIcon, PlusIcon } from '@heroicons/vue/24/outline'
import { cantidadValida, pasoDeCantidad, minimoDeCantidad } from '@/utils/cantidadItem'

const props = defineProps({
  item:   { type: Object, required: true },
  // Lo que se cobra por unidad, ya con el descuento.
  precio: { type: Number, default: 0 },
})

const paso   = computed(() => pasoDeCantidad(props.item))
const minimo = computed(() => minimoDeCantidad(props.item))
const cant   = computed(() => parseInt(props.item.cantidad) || 0)
const antes  = computed(() => Number(props.item._cantidadOriginal) || 1)
const cambio = computed(() => cantidadValida(props.item) && cant.value !== antes.value)
const pesos  = n => '$' + Math.round(n).toLocaleString('es-CO')

function mover(signo) {
  const k = paso.value
  // Desde un número suelto (escrito a mano) cae en el juego completo que sigue.
  const n = signo > 0 ? Math.floor(cant.value / k) * k + k : Math.ceil(cant.value / k) * k - k
  props.item.cantidad = Math.max(minimo.value, n)
}
// Borrado o en cero: vuelve a la que tenía, no se queda vacío.
function alSalir() {
  if (cant.value < 1) props.item.cantidad = antes.value
}

const juegos = computed(() => paso.value > 1 && cant.value % paso.value === 0
  ? `${cant.value / paso.value} ${cant.value / paso.value === 1 ? 'juego' : 'juegos'} de ${paso.value} piezas` : '')

const yaTiene = computed(() => Number(props.item._entregadas) || 0)

// El taller ya tiene las de antes hechas o empezadas: lo que cambia no entra ahí.
const avisoTaller = computed(() => {
  if (!props.item._tallerEmpezado || !cambio.value) return ''
  const dif = Math.abs(cant.value - antes.value)
  return cant.value > antes.value
    ? `El taller ya empezó ${antes.value === 1 ? 'la que había' : `las ${antes.value}`}: ${dif === 1 ? 'la que falta entra' : `las ${dif} que faltan entran`} en otro renglón, al mismo precio, desde el primer paso.`
    : `El taller ya las empezó: ${dif === 1 ? 'sobra 1' : `sobran ${dif}`}. Se les avisa a los supervisores para que decidan qué se hace.`
})
// "Tapizado ×3": las cantidades de cada trabajo van escritas en el texto.
const avisoTrabajos = computed(() => props.item._tipo_item === 'restauracion' && cambio.value
  && JSON.stringify(props.item.specs ?? {}).includes('×'))
</script>

<template>
  <div class="space-y-1.5">
    <div class="flex items-center gap-3">
      <span class="text-xs font-medium text-gray-600 flex-1">Cantidad</span>
      <div class="flex items-center gap-1.5 flex-shrink-0">
        <button type="button" @click="mover(-1)" :disabled="cant <= minimo" aria-label="Quitar una"
          class="w-10 h-10 flex items-center justify-center rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 disabled:opacity-40 transition-colors">
          <MinusIcon class="w-4 h-4" />
        </button>
        <input v-numero="'entero'" v-model="item.cantidad" @blur="alSalir" type="number" :min="minimo" :step="paso" aria-label="Cantidad"
          class="w-16 h-10 text-center rounded-lg border border-gray-300 px-1 text-base font-semibold text-gray-900 focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <button type="button" @click="mover(1)" aria-label="Agregar una"
          class="w-10 h-10 flex items-center justify-center rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition-colors">
          <PlusIcon class="w-4 h-4" />
        </button>
      </div>
    </div>

    <p v-if="cambio || juegos" class="text-xs text-gray-600 text-right">
      <span v-if="cambio" class="font-semibold text-blue-700">De {{ antes }} a {{ cant }}</span>
      <span v-if="cambio && juegos"> · </span>
      <span v-if="juegos">{{ juegos }}</span>
      <span v-if="cambio && precio > 0"> · {{ pesos(precio * cant) }}</span>
    </p>
    <p v-if="cant > 0 && cant < minimo" class="text-xs text-red-600">
      El cliente ya tiene {{ minimo }}: no se puede bajar de ahí.
    </p>
    <p v-else-if="cant > 0 && cant % paso !== 0" class="text-xs text-red-600">
      Se vendió en juego de {{ paso }}: tienen que ser juegos completos.
    </p>
    <p v-else-if="yaTiene > 0" class="text-xs text-gray-500">
      Ya se {{ yaTiene === 1 ? 'entregó 1' : `entregaron ${yaTiene}` }}.
    </p>
    <p v-if="avisoTaller" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-2 leading-snug">{{ avisoTaller }}</p>
    <p v-if="avisoTrabajos" class="text-xs text-amber-800 leading-snug">Revisa abajo cuántas llevan cada trabajo (×): ese texto no cambia solo.</p>
  </div>
</template>
