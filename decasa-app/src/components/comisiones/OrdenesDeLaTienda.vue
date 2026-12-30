<script setup>
/**
 * Las órdenes de toda la tienda que arman lo de una persona, una por una.
 *
 * Listas mostraba a cada quien solo sus ventas, con su parte de la tienda
 * entera repartida entre ellas: el que vendió menos veía pocas órdenes con
 * montos enormes y al sumarlas no daba nada (usuario, 2026-12-30: "tiene que
 * mostrar las de la tienda en cada una de las personas… y que diga suya o el
 * nombre del compañero"). Aquí salen todas y suman exactamente su parte.
 *
 * No calcula plata: `cuenta` viene del servidor (conLasOrdenesDeLaTienda).
 */
import { computed } from 'vue'
import { useRouter } from 'vue-router'

const props = defineProps({
  cuenta: { type: Object, required: true },
  // Solo si es de un mes que ya se pagó: lo que falta va en este pago.
  vieneDe: { type: String, default: '' },
  // Hay más de un mes en el bloque: se dice de cuál es cada lista.
  mesTexto: { type: String, default: '' },
})

const router = useRouter()

const pesos = v => new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(Number(v) || 0)
const nombres = l => new Intl.ListFormat('es').format((l ?? []).filter(Boolean))

function deQuien(o) {
  if (o.con_la_tienda) return `${nombres(o.de)} la compartió con la tienda`
  if (!o.es_suya) return `De ${nombres(o.de)}`
  return o.de?.length ? `Suya y de ${nombres(o.de)}` : 'Suya'
}

const trimestral = computed(() => props.cuenta.periodicidad === 'trimestral')
const suyas = computed(() => props.cuenta.ordenes.filter(o => o.es_suya).length)
</script>

<template>
  <div class="space-y-1.5">
    <div class="pt-1">
      <p class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide">
        Órdenes de la tienda{{ mesTexto ? ` · ${mesTexto}` : '' }}
      </p>
      <p class="text-[11px] text-gray-500 leading-snug">
        {{ cuenta.ordenes.length }} en total, {{ suyas }} {{ suyas === 1 ? 'suya' : 'suyas' }}.
        Lo de la derecha es lo que cada orden le da a esta persona.
      </p>
    </div>

    <div
      v-for="o in cuenta.ordenes"
      :key="o.orden_id"
      :class="['flex items-start justify-between gap-2 text-xs rounded-lg px-3 py-2', o.es_suya ? 'bg-gray-50' : 'border border-gray-200']"
    >
      <div class="min-w-0 flex-1">
        <div class="flex items-baseline gap-1.5 min-w-0">
          <button
            type="button"
            class="font-semibold text-blue-600 hover:text-blue-800 shrink-0"
            @click="router.push({ name: 'orden-detalle', params: { id: o.orden_id } })"
          >{{ o.referencia ?? 'Orden' }}</button>
          <span v-if="o.cliente" class="text-gray-600 min-w-0 break-words">{{ o.cliente }}</span>
        </div>
        <div class="flex flex-wrap gap-1 mt-1">
          <span :class="['text-[11px] font-semibold px-1.5 py-0.5 rounded', o.es_suya ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-600']">{{ deQuien(o) }}</span>
          <span v-if="o.entro_despues" class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-red-100 text-red-700">Entró después de pagarle</span>
          <span
            v-if="Number(o.costo_datafono) > 0"
            class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-600"
            :title="`Pagó ${pesos(o.pagado_tarjeta)} con tarjeta o Addi: la franquicia se lleva ${pesos(o.costo_datafono)} y sobre eso no se bonifica`"
          >Tarjeta −{{ pesos(o.costo_datafono) }}</span>
        </div>
      </div>
      <div class="text-right shrink-0">
        <p class="font-semibold text-green-700">{{ pesos(o.aporte) }}</p>
        <p class="text-[11px] text-gray-400">de {{ pesos(o.valor) }}</p>
      </div>
    </div>

    <p v-if="!cuenta.ordenes.length" class="text-[11px] text-gray-500 leading-snug">
      En este mes la tienda no tiene ventas que ya cuenten: lo suyo sale de los otros meses del trimestre.
    </p>

    <!-- La suma hecha a mano: las dos columnas de arriba y a qué llegan. -->
    <div class="rounded-lg bg-gray-50 px-3 py-2 text-xs space-y-0.5">
      <template v-if="cuenta.ordenes.length">
        <div class="flex justify-between gap-2 text-gray-600">
          <span>Esas órdenes valen</span><span class="shrink-0">{{ pesos(cuenta.ventas) }}</span>
        </div>
        <p class="text-[11px] text-gray-500 leading-snug">
          {{ trimestral
            ? 'La bonificación se saca de los tres meses juntos.'
            : `Solo bonifica lo que pasa de la meta (${pesos(cuenta.meta)}), por eso cada orden da menos del porcentaje.` }}
        </p>
      </template>
      <div class="flex justify-between gap-2 font-semibold text-gray-800">
        <span>{{ cuenta.ordenes.length ? 'Sumadas le dan' : 'Le toca' }}</span>
        <span class="shrink-0">{{ pesos(cuenta.parte) }}</span>
      </div>
      <div v-if="cuenta.ya_pagado > 0" class="flex justify-between gap-2 text-gray-600">
        <span>Menos lo que ya se le pagó</span><span class="shrink-0">−{{ pesos(cuenta.ya_pagado) }}</span>
      </div>
      <div v-if="cuenta.espera >= 1" class="flex justify-between gap-2 text-gray-600">
        <span>Menos lo que espera al próximo pago</span><span class="shrink-0">−{{ pesos(cuenta.espera) }}</span>
      </div>
      <div v-if="cuenta.por_pagar !== cuenta.parte" class="flex justify-between gap-2 font-semibold text-gray-800">
        <span>{{ vieneDe ? `Falta de ${vieneDe}` : 'Queda por pagar' }}</span><span class="shrink-0">{{ pesos(cuenta.por_pagar) }}</span>
      </div>
    </div>
  </div>
</template>
