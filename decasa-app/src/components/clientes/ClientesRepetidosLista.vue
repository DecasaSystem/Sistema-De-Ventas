<script setup>
/**
 * Los clientes que ya existen y podrían ser el que se está creando, con
 * "Usar este". La usan el aviso del formulario y la hoja de Guardar de Nueva
 * orden. Qué cuenta como repetido lo dice el servidor (ClientesRepetidos).
 */
defineProps({ clientes: { type: Array, required: true } })
defineEmits(['usar'])
</script>

<template>
  <ul class="space-y-2">
    <li v-for="c in clientes" :key="c.id"
      class="bg-white border border-amber-200 rounded-xl px-3 py-2.5 flex items-center justify-between gap-3">
      <div class="min-w-0 flex-1">
        <p class="text-sm font-semibold text-gray-800 break-words">
          {{ c.nombre }}
          <span v-if="c.tipo === 'interesado'"
            class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-700">Interesado</span>
        </p>
        <p class="text-xs text-gray-500 break-words">
          {{ [c.cedula && `CC/NIT ${c.cedula}`, c.telefono, c.email].filter(Boolean).join(' · ') || 'Sin datos de contacto' }}
        </p>
        <p v-if="c.direccion" class="text-xs text-gray-500 line-clamp-1">{{ c.direccion }}</p>
        <p class="text-xs text-amber-700 mt-0.5">
          Tiene {{ c.motivo }}<template v-if="c.ordenes_count"> · {{ c.ordenes_count }} {{ c.ordenes_count === 1 ? 'orden' : 'órdenes' }}</template>
        </p>
      </div>
      <button type="button" @click="$emit('usar', c)"
        class="text-xs font-semibold px-3 py-2 rounded-lg bg-blue-600 text-white hover:bg-blue-700 shrink-0">Usar este</button>
    </li>
  </ul>
</template>
