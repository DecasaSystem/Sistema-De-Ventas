<script setup>
/**
 * Una lista del embudo comercial en Gestión → Ajustes (usuario, 2026-12-23):
 * "Cómo nos conoció" (origenes_cliente) o "Por qué se pierde una cotización"
 * (motivos_perdida). Se guarda la lista entera de una vez; deja al menos una.
 * Cambiarla no toca lo ya guardado en clientes y cotizaciones.
 */
import { ref } from 'vue'
import { guardarAjustesSistema } from '@/api/ajustes'
import { useToast } from '@/composables/useToast'
import { olvidarListasEmbudo } from '@/utils/listasEmbudo'

const props = defineProps({
  clave:       { type: String, required: true },   // origenes_cliente | motivos_perdida
  titulo:      { type: String, required: true },
  explicacion: { type: String, default: '' },
  ejemplo:     { type: String, default: '' },
  lista:       { type: Array, default: () => [] },
})
const emit = defineEmits(['guardado'])
const toast = useToast()

const nuevo = ref('')
const guardando = ref(false)

async function guardar(lista, aviso) {
  if (guardando.value) return false
  guardando.value = true
  try {
    const { data } = await guardarAjustesSistema({ [props.clave]: lista })
    olvidarListasEmbudo()
    emit('guardado', data)
    toast.success(aviso)
    return true
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
    return false
  } finally {
    guardando.value = false
  }
}

async function agregar() {
  const t = nuevo.value.trim()
  if (!t) return
  if (props.lista.some(x => x.toLowerCase() === t.toLowerCase())) {
    toast.error('Ya está en la lista.')
    return
  }
  if (await guardar([...props.lista, t], 'Agregado.')) nuevo.value = ''
}

function quitar(i) {
  if (props.lista.length <= 1) {
    toast.error('Deja al menos una opción.')
    return
  }
  const l = [...props.lista]
  l.splice(i, 1)
  guardar(l, 'Quitado.')
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h3 class="text-sm font-bold text-gray-800">{{ titulo }}</h3>
      <p v-if="explicacion" class="text-xs text-gray-500 mt-0.5">{{ explicacion }}</p>
    </div>
    <div class="flex flex-wrap gap-1.5">
      <span
        v-for="(t, i) in lista" :key="t"
        class="inline-flex items-center gap-1 pl-2.5 pr-1 py-1 rounded-full bg-gray-100 text-xs font-semibold text-gray-700"
      >
        {{ t }}
        <button
          type="button" :disabled="guardando"
          class="w-5 h-5 rounded-full text-gray-500 hover:text-red-600 disabled:opacity-50"
          :aria-label="`Quitar ${t}`"
          @click="quitar(i)"
        >×</button>
      </span>
    </div>
    <form class="flex gap-2" @submit.prevent="agregar">
      <input
        v-model="nuevo" maxlength="60" :placeholder="ejemplo"
        class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
      />
      <button
        type="submit" :disabled="!nuevo.trim() || guardando"
        class="px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50"
      >Agregar</button>
    </form>
  </div>
</template>
