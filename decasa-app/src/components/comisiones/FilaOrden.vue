<script setup>
/**
 * Una orden en cualquier lista de Bonificaciones (Listas, Resumen, lo del
 * equipo, el bolsón). Había ocho copias de esta fila y cada una se desbordaba
 * por su lado (usuario, 2027-01-02: "muchas listas se hacen más largas por los
 * nombres largos de los clientes… con esto ya he tenido bastantes fallos").
 *
 * El cliente va en su propio renglón, a todo el ancho y máximo en dos: al lado
 * del número y de las cifras le quedaban 100 px y un nombre largo se volvía una
 * columna de diez renglones. Arriba solo van el número y la plata.
 *
 * Las marcas van en el espacio `marcas` y una explicación, en `nota`. No
 * calcula nada: muestra lo que le pasan.
 */
import { useRouter } from 'vue-router'

defineProps({
  ordenId:    { type: [Number, String], default: null },   // sin id, el número no abre nada
  referencia: { type: String, default: 'Orden' },
  cliente:    { type: String, default: '' },
  // Lo que vale la orden (o la parte que le toca): "#4440 de $ 3.000.000".
  valor:      { type: [Number, String], default: null },
  // Lo que da de bonificación. null = no se muestra.
  monto:      { type: [Number, String], default: null },
  signo:      { type: String, default: '' },
  montoClase: { type: String, default: 'text-green-700' },
})

const router = useRouter()
const pesos = v => new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(Number(v) || 0)
</script>

<template>
  <div class="caja-orden text-xs rounded-lg px-3 py-2 min-w-0 break-words">
    <div class="fila">
      <button
        v-if="ordenId"
        type="button"
        class="numero font-semibold text-blue-600 hover:text-blue-800"
        @click="router.push({ name: 'orden-detalle', params: { id: ordenId } })"
      >{{ referencia }}</button>
      <span v-else class="numero font-semibold text-gray-600">{{ referencia }}</span>
      <span v-if="Number(valor) > 0" class="valor text-[11px] text-gray-400">de {{ pesos(valor) }}</span>
      <span v-if="monto !== null" :class="['monto font-semibold', montoClase]">{{ signo }}{{ pesos(monto) }}</span>
      <p v-if="cliente" class="cliente text-gray-600 leading-snug line-clamp-2" :title="cliente">{{ cliente }}</p>
      <div v-if="$slots.marcas" class="marcas flex flex-wrap gap-1 mt-1"><slot name="marcas" /></div>
      <div v-if="$slots.nota" class="nota"><slot name="nota" /></div>
    </div>
  </div>
</template>

<style scoped>
/* Según el ancho de la tarjeta, no el de la pantalla: en el computador también
   hay tarjetas angostas (dos columnas a 1024 px). */
.caja-orden { container-type: inline-size; }
.fila {
  display: grid;
  grid-template-columns: fit-content(42%) minmax(0, 1fr) auto;
  column-gap: 0.5rem;
  align-items: baseline;
  grid-template-areas:
    "numero  valor   monto"
    "cliente cliente cliente"
    "marcas  marcas  marcas"
    "nota    nota    nota";
}
.numero  { grid-area: numero; text-align: left; }
.valor   { grid-area: valor; }
.monto   { grid-area: monto; white-space: nowrap; text-align: right; }
.cliente { grid-area: cliente; }
.marcas  { grid-area: marcas; }
.nota    { grid-area: nota; }
/* Ninguna marca se aplicaba a esta orden: que no quede el hueco. */
.marcas:not(:has(> *)) { display: none; }

/* Con espacio de sobra el cliente cabe al lado del número. */
@container (min-width: 25rem) {
  .fila {
    grid-template-areas:
      "numero cliente monto"
      "marcas marcas  valor"
      "nota   nota    nota";
  }
  .valor { text-align: right; align-self: start; }
}
</style>
