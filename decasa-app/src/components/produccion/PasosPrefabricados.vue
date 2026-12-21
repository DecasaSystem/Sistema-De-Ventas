<script setup>
/**
 * Qué pasos se pueden escoger en Prefabricados ("hasta qué paso llega").
 *
 * Usuario, 2026-12-21: "prefabricados no es otra categoría: se selecciona
 * alguna categoría o los pasos uno por uno". Una categoría completa trae
 * todos sus pasos y la sigue (un paso que se le agregue después también
 * sale). Nada escogido = todos los pasos, como antes. Lo cambia el super admin.
 */
import { ref, computed, watch } from 'vue'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import { useTiposProceso } from '@/composables/useTiposProceso'
import IconoS from '@/components/common/IconoS.vue'

const emit = defineEmits(['cambiado'])
const toast = useToast()
const { tipos, grupos, prefabricados, cargar, clasesDeColor } = useTiposProceso()

const selGrupos = ref([])
const selPasos  = ref([])
const guardando = ref(false)
const cambiado  = ref(false)

function copiar() {
  selGrupos.value = [...(prefabricados.value?.grupos ?? [])]
  selPasos.value  = [...(prefabricados.value?.pasos ?? [])]
  cambiado.value = false
}
watch(prefabricados, copiar, { immediate: true })

const pasos = computed(() =>
  [...tipos.value].filter(t => t.activo && t.clave !== 'despacho')
    .sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0) || a.nombre.localeCompare(b.nombre, 'es'))
)
// Los pasos que ya vienen con alguna categoría escogida.
const deCategorias = computed(() => new Set(
  grupos.value.filter(g => selGrupos.value.includes(g.id)).flatMap(g => g.pasos ?? [])
))
// Lo que va a salir en Prefabricados, en el orden del taller.
const resultado = computed(() => {
  if (!selGrupos.value.length && !selPasos.value.length) return null
  return pasos.value.filter(t => deCategorias.value.has(t.clave) || selPasos.value.includes(t.clave))
})

function alternar(arr, v) {
  const i = arr.indexOf(v)
  i >= 0 ? arr.splice(i, 1) : arr.push(v)
  cambiado.value = true
}

async function guardar() {
  if (resultado.value && !resultado.value.length) {
    toast.error('Con eso no queda ningún paso para escoger en Prefabricados.')
    return
  }
  guardando.value = true
  try {
    const { data } = await api.patch('/tipos-proceso/prefabricados', { grupos: selGrupos.value, pasos: selPasos.value })
    await cargar(true, true)
    toast.success(data.message ?? 'Guardado.')
    emit('cambiado')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally { guardando.value = false }
}
</script>

<template>
  <div class="space-y-3">
    <p class="text-xs text-gray-500 leading-snug">
      Los pasos que se pueden escoger en Prefabricados ("hasta qué paso llega"). Escoge categorías completas,
      pasos sueltos o las dos cosas. Si no escoges nada, salen todos los pasos.
    </p>

    <div class="rounded-xl border border-gray-200 p-3 space-y-2">
      <p class="text-sm font-semibold text-gray-800">Categorías completas</p>
      <p v-if="!grupos.length" class="text-xs text-gray-400">Todavía no hay categorías. Créalas en la pestaña Categorías.</p>
      <div v-else class="flex flex-wrap gap-1.5">
        <button v-for="g in grupos" :key="g.id" type="button" @click="alternar(selGrupos, g.id)"
          :class="['px-3 py-1 rounded-full text-xs font-semibold border',
            selGrupos.includes(g.id) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300']">
          {{ selGrupos.includes(g.id) ? '✓ ' : '' }}{{ g.nombre }} <span class="opacity-70">· {{ (g.pasos ?? []).length }}</span>
        </button>
      </div>
    </div>

    <div class="rounded-xl border border-gray-200 p-3 space-y-2">
      <p class="text-sm font-semibold text-gray-800">Pasos sueltos</p>
      <div class="flex flex-wrap gap-1.5">
        <button v-for="t in pasos" :key="t.clave" type="button"
          @click="!deCategorias.has(t.clave) && alternar(selPasos, t.clave)"
          :disabled="deCategorias.has(t.clave)"
          :title="deCategorias.has(t.clave) ? 'Ya viene con una categoría escogida' : ''"
          :class="['px-2.5 py-1 rounded-full text-xs font-semibold border-2', clasesDeColor(t.color),
            deCategorias.has(t.clave) || selPasos.includes(t.clave) ? 'border-gray-700' : 'border-transparent opacity-45',
            deCategorias.has(t.clave) ? 'cursor-default' : '']">
          {{ deCategorias.has(t.clave) || selPasos.includes(t.clave) ? '✓ ' : '' }}{{ t.nombre }}
        </button>
      </div>
      <p class="text-[11px] text-gray-400">Los que vienen con una categoría escogida ya están marcados.</p>
    </div>

    <p class="text-xs rounded-lg px-3 py-2 bg-gray-50 text-gray-600">
      En Prefabricados saldrán:
      <b v-if="!resultado">todos los pasos</b>
      <b v-else-if="!resultado.length" class="text-red-600">ningún paso</b>
      <b v-else>{{ resultado.map(t => t.nombre).join(', ') }}</b>
    </p>

    <div class="flex gap-2">
      <button v-if="cambiado" type="button" @click="copiar" :disabled="guardando"
        class="flex-1 py-2 rounded-lg bg-gray-100 text-gray-700 text-xs font-semibold">Deshacer</button>
      <button type="button" @click="guardar" :disabled="guardando || !cambiado"
        class="flex-1 py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
        <IconoS v-if="guardando" class="w-4 h-4" />
        {{ guardando ? 'Guardando…' : 'Guardar' }}
      </button>
    </div>
  </div>
</template>
