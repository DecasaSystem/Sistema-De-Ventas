<script setup>
/**
 * Quién recibe el resumen del negocio por correo (Fase 4, usuario 2026-12-23):
 * el lunes a las 7:00 el de la semana y el día 1 el del mes. Se escoge entre
 * las personas que ven Reportes y tienen correo; lo cambia un supervisor.
 */
import { ref } from 'vue'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import IconoS from '@/components/common/IconoS.vue'

const toast = useToast()
const abierta = ref(false)
const cargando = ref(false)
const guardando = ref(false)
const personas = ref([])
const puedeCambiar = ref(false)

async function abrir() {
  abierta.value = true
  cargando.value = true
  try {
    const { data } = await api.get('/reportes/tablero/correo')
    personas.value = data.personas ?? []
    puedeCambiar.value = !!data.puede_cambiar
  } catch {
    toast.error('No se pudo cargar quién lo recibe.')
    abierta.value = false
  } finally {
    cargando.value = false
  }
}

async function guardar() {
  guardando.value = true
  try {
    const { data } = await api.put('/reportes/tablero/correo', { usuarios: personas.value.filter(p => p.recibe).map(p => p.id) })
    personas.value = data.personas ?? []
    toast.success('Guardado.')
    abierta.value = false
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <button type="button" class="text-xs font-semibold text-blue-600 px-1 whitespace-nowrap shrink-0" @click="abrir">Resumen por correo</button>

  <Teleport to="body">
    <div v-if="abierta" class="fixed inset-0 z-50 bg-black/40 flex items-end sm:items-center justify-center" @click.self="abierta = false">
      <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[85vh] flex flex-col">
        <div class="p-4 border-b border-gray-100">
          <h3 class="text-base font-bold text-gray-800">Resumen por correo</h3>
          <p class="text-xs text-gray-500 mt-0.5">
            El lunes a las 7:00, cómo fue la semana; el día 1, cómo cerró el mes. Lleva lo vendido y cobrado
            contra el periodo anterior y el Tablero de ese día.
          </p>
        </div>
        <div class="p-4 overflow-y-auto space-y-2">
          <div v-if="cargando" class="flex justify-center py-6"><IconoS class="w-8 h-8" /></div>
          <template v-else>
            <p v-if="!personas.length" class="text-sm text-gray-500">Nadie con Reportes tiene correo registrado.</p>
            <label
              v-for="p in personas" :key="p.id"
              class="flex items-center gap-3 rounded-xl border border-gray-200 px-3 py-2.5"
              :class="puedeCambiar ? 'cursor-pointer' : 'opacity-80'"
            >
              <input v-model="p.recibe" type="checkbox" :disabled="!puedeCambiar" class="w-4 h-4" />
              <span class="min-w-0">
                <span class="block text-sm font-semibold text-gray-800 truncate">{{ p.nombre }}</span>
                <span class="block text-xs text-gray-500 truncate">{{ p.email }}</span>
              </span>
            </label>
            <p v-if="!puedeCambiar" class="text-xs text-gray-500">Quién lo recibe lo escoge un supervisor.</p>
          </template>
        </div>
        <div class="p-4 border-t border-gray-100 flex gap-2">
          <button type="button" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5" @click="abierta = false">Cerrar</button>
          <button
            v-if="puedeCambiar" type="button" :disabled="guardando || cargando"
            class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50"
            @click="guardar"
          >{{ guardando ? 'Guardando…' : 'Guardar' }}</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
