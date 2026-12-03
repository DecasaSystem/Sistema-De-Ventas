<script setup>
/**
 * Lo que cambió desde que se cotizó (POST /cotizaciones/{id}/verificar):
 * vencida, precios de catálogo distintos y productos sin stock. Lo usan el
 * detalle de la cotización (antes de pasarla a orden) y Nueva orden (al
 * cargarla y en el resumen final). Los precios cotizados se respetan: esto
 * solo avisa. Sin `avisos` (todavía cargando o sin conexión) no muestra nada.
 */
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

defineProps({
  avisos:     { type: Object, default: null },
  // En el resumen final se quiere también el "todo sigue igual".
  mostrarOk:  { type: Boolean, default: false },
})

function pesos(v) {
  return '$' + new Intl.NumberFormat('es-CO').format(Math.round(Number(v) || 0))
}
function fecha(f) {
  return f ? new Date(f + 'T12:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'long' }) : ''
}
</script>

<template>
  <div v-if="avisos" class="space-y-2">
    <div v-if="avisos.esta_vencida" class="bg-amber-50 border border-amber-200 rounded-lg p-2.5">
      <p class="text-xs font-semibold text-amber-800 flex items-center gap-1">
        <ExclamationTriangleIcon class="w-4 h-4" />
        Esta cotización venció{{ avisos.valida_hasta ? ` el ${fecha(avisos.valida_hasta)}` : '' }}
      </p>
      <p class="text-xs text-amber-700">Se crea con los precios cotizados. Revísalos si ya no aplican.</p>
    </div>

    <div v-if="avisos.precios_cambiados?.length" class="bg-amber-50 border border-amber-200 rounded-lg p-2.5 space-y-0.5">
      <p class="text-xs font-semibold text-amber-800 flex items-center gap-1">
        <ExclamationTriangleIcon class="w-4 h-4" />
        Precios que cambiaron desde que se cotizó
      </p>
      <p v-for="p in avisos.precios_cambiados" :key="p.item_id" class="text-xs text-amber-700">
        {{ p.nombre }}: cotizado {{ pesos(p.precio_cotizado) }} → hoy {{ pesos(p.precio_actual) }}
      </p>
      <p class="text-xs text-amber-600">Se respeta el precio que se le prometió al cliente.</p>
    </div>

    <div v-if="avisos.faltantes_stock?.length" class="bg-red-50 border border-red-200 rounded-lg p-2.5 space-y-0.5">
      <p class="text-xs font-semibold text-red-800 flex items-center gap-1">
        <ExclamationTriangleIcon class="w-4 h-4" />
        Sin stock suficiente hoy
      </p>
      <p v-for="f in avisos.faltantes_stock" :key="f.item_id" class="text-xs text-red-700">
        {{ f.nombre }}: lleva {{ f.necesario }}, libres {{ f.libre }}
      </p>
      <p class="text-xs text-red-600">Cambia la tienda de donde sale, mándalo a fabricar o quítalo antes de crear la orden.</p>
    </div>

    <p
      v-if="mostrarOk && !avisos.esta_vencida && !avisos.precios_cambiados?.length && !avisos.faltantes_stock?.length"
      class="text-xs text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg p-2.5"
    >
      Precios y stock siguen como se cotizaron.
    </p>
  </div>
</template>
