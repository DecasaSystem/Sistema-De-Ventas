<script setup>
/**
 * Dónde se está buscando cuando hay filtros puestos. Va encima de la lista, con
 * `useBusquedaAmpliada`. Si no se encontró nada en ningún lado no sale: el
 * mensaje de la lista vacía ya lo dice.
 */
defineProps({
  busqueda: { type: String, default: '' },
  puestos:  { type: Array, default: () => [] },
  ampliada: { type: Boolean, default: false },
  hay:      { type: Boolean, default: false },   // la lista tiene algo que mostrar
  donde:    { type: String, required: true },    // "todo Producción", "todas las órdenes"…
})
defineEmits(['quitar'])
</script>

<template>
  <div
    v-if="busqueda.trim() && puestos.length && hay"
    class="flex items-center gap-3 bg-white rounded-xl shadow-sm px-3 py-2.5"
  >
    <p class="flex-1 min-w-0 text-xs text-gray-600">
      <template v-if="ampliada">
        No está en <b class="text-gray-800">{{ puestos.join(' · ') }}</b>. Esto es lo que hay en {{ donde }}.
      </template>
      <template v-else>
        Buscando solo en <b class="text-gray-800">{{ puestos.join(' · ') }}</b>.
      </template>
    </p>
    <button
      type="button" @click="$emit('quitar')"
      class="shrink-0 bg-blue-600 text-white rounded-lg px-3 py-1.5 text-xs font-semibold hover:bg-blue-700"
    >{{ ampliada ? 'Quitar filtros' : 'Buscar en todo' }}</button>
  </div>
</template>
