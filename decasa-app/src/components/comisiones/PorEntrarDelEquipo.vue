<script setup>
/**
 * Lo del equipo que todavía no cuenta y cuánto le va a subir a esta persona.
 *
 * Cada tarjeta mostraba solo sus ventas, así que la de un compañero sin la
 * mitad pagada no salía para los demás aunque les suba la bonificación a todos
 * (usuario, 2026-12-26: "¿cómo voy a sumar a mano si no me aparece lo que en
 * un futuro va a contar?"). Se usa en Listas y en Resumen. No calcula plata:
 * las cifras vienen del servidor (conLoQueFaltaPorEntrar).
 */
import FilaOrden from '@/components/comisiones/FilaOrden.vue'
import { laParte } from '@/utils/reglasComision'

const props = defineProps({
  ordenes: { type: Array, default: () => [] },
  // { le_suma, falta_meta }: todas juntas, con las propias que esperan la mitad.
  falta: { type: Object, default: null },
  // Fracción que tiene que pagar el cliente para que la venta cuente.
  reqPct: { type: [Number, String], default: 0.5 },
  // Lo que ya dice la tarjeta como total del mes; null si no lo muestra.
  total: { type: [Number, String], default: null },
})

const pesos = v => new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(v || 0)

function leFalta(o) {
  const falta = Math.max(0, Math.ceil((Number(o.valor_total) || 0) * (Number(props.reqPct) || 0) - (Number(o.pagado) || 0)))
  return falta > 0 ? `Le faltan ${pesos(falta)} para ${laParte(props.reqPct)}` : 'Todavía no cuenta'
}
</script>

<template>
  <div v-if="ordenes.length || falta" class="space-y-1.5">
    <template v-if="ordenes.length">
      <p class="text-[11px] font-semibold text-amber-700 uppercase tracking-wide pt-1">Del equipo · todavía no cuentan</p>
      <FilaOrden
        v-for="o in ordenes"
        :key="'equipo' + o.orden_id + (o.vendedor_nombre ?? '')"
        :orden-id="o.orden_id"
        :referencia="o.referencia ?? 'Orden'"
        :cliente="o.cliente"
        :valor="o.valor_total"
        :monto="Number(o.le_suma) > 0 ? o.le_suma : null"
        signo="+"
        monto-clase="text-gray-500"
        class="border border-amber-200"
      >
        <template #marcas>
          <span class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-600">
            {{ o.compartida ? `${o.vendedor_nombre} la compartió con la tienda` : `Venta de ${o.vendedor_nombre}` }}
          </span>
          <span class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-800">{{ leFalta(o) }}</span>
        </template>
      </FilaOrden>
    </template>

    <!-- La suma que se hacía a mano, con las propias y las del equipo juntas. -->
    <div v-if="falta" class="rounded-lg bg-amber-50 px-3 py-2 text-xs space-y-0.5">
      <template v-if="falta.le_suma === null">
        <p class="text-gray-600">Entran a la cuenta del trimestre cuando el cliente pague {{ laParte(reqPct) }}.</p>
      </template>
      <template v-else>
        <div class="flex justify-between gap-2">
          <span class="text-gray-600">Cuando cuenten las que faltan, le sube</span>
          <span class="font-bold text-gray-800 shrink-0">+{{ pesos(falta.le_suma) }}</span>
        </div>
        <div v-if="total !== null && falta.le_suma > 0" class="flex justify-between gap-2">
          <span class="text-gray-600">El total del mes quedaría en</span>
          <span class="font-bold text-gray-800 shrink-0">{{ pesos(Number(total) + falta.le_suma) }}</span>
        </div>
        <p v-if="falta.falta_meta > 0" class="text-gray-600">
          Aun con todas, faltarían {{ pesos(falta.falta_meta) }} para la meta.
        </p>
      </template>
    </div>
  </div>
</template>
