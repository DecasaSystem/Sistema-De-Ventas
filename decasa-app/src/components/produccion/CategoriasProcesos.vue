<script setup>
/**
 * Categorías de pasos del taller (usuario, 2026-12-21: "algunos pasos son
 * para restaurar muebles y otros para hacerlos… crear tipo categorías y
 * seleccionar los pasos para meterlos en esas categorías").
 *
 * Cada categoría: nombre, sus pasos (un paso puede estar en varias) y si es
 * de muebles nuevos, de restauraciones o solo para ordenar. Prefabricados no
 * es una categoría: tiene su propia pestaña (PasosPrefabricados). Se guarda
 * la lista entera de una vez.
 */
import { ref, computed, watch } from 'vue'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { confirmar } from '@/composables/useConfirmar'
import IconoS from '@/components/common/IconoS.vue'
import { PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'

const emit = defineEmits(['cambiado'])
const toast = useToast()
const { tipos, grupos, cargar, clasesDeColor } = useTiposProceso()

const USOS = [
  { clave: 'nuevo',        nombre: 'Muebles nuevos' },
  { clave: 'restauracion', nombre: 'Restauraciones' },
]

const lista = ref([])
const guardando = ref(false)
const cambiado = ref(false)

function copiar() {
  lista.value = (grupos.value ?? []).map(g => ({ id: g.id, nombre: g.nombre, pasos: [...(g.pasos ?? [])], usos: [...(g.usos ?? [])] }))
  cambiado.value = false
}
watch(grupos, copiar, { immediate: true })

const pasosActivos = computed(() =>
  [...tipos.value].filter(t => t.activo).sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0) || a.nombre.localeCompare(b.nombre, 'es'))
)

function alternar(arr, v) {
  const i = arr.indexOf(v)
  i >= 0 ? arr.splice(i, 1) : arr.push(v)
  cambiado.value = true
}

function agregar() {
  lista.value.push({ id: null, nombre: '', pasos: [], usos: [] })
  cambiado.value = true
}

async function quitar(i) {
  const g = lista.value[i]
  if (g.nombre && !await confirmar(`¿Quitar la categoría "${g.nombre}"?\n\nLos pasos no se borran: solo dejan de estar agrupados ahí.`, { boton: 'Quitar', tono: 'peligro' })) return
  lista.value.splice(i, 1)
  cambiado.value = true
}

// Lo que va a salir en cada sitio con lo que está en pantalla (sin guardar).
function resumenDe(uso) {
  const con = lista.value.filter(g => g.usos.includes(uso))
  if (!con.length) return 'todos los pasos'
  const claves = new Set(con.flatMap(g => g.pasos))
  const n = pasosActivos.value.filter(t => claves.has(t.clave)).length
  return n ? `${n} paso${n === 1 ? '' : 's'}` : 'ningún paso'
}

async function guardar() {
  if (lista.value.some(g => !g.nombre.trim())) { toast.error('Ponle un nombre a cada categoría.'); return }
  const vacio = USOS.find(u => resumenDe(u.clave) === 'ningún paso')
  if (vacio) { toast.error(`En ${vacio.nombre} no quedaría ningún paso para escoger. Marca pasos en su categoría.`); return }
  guardando.value = true
  try {
    const { data } = await api.patch('/tipos-proceso/grupos', {
      grupos: lista.value.map(g => ({ id: g.id, nombre: g.nombre.trim(), pasos: g.pasos, usos: g.usos })),
    })
    await cargar(true, true)
    toast.success(data.message ?? 'Guardado.')
    emit('cambiado')
  } catch (e) {
    const errores = e.response?.data?.errors
    toast.error((errores && Object.values(errores)[0]?.[0]) || e.response?.data?.message || 'No se pudo guardar.')
  } finally { guardando.value = false }
}
</script>

<template>
  <div class="space-y-3">
    <p class="text-xs text-gray-500 leading-snug">
      Crea las categorías que quieras (ej. "Producción", "Restauración") y mete en cada una sus pasos. Un paso puede estar en varias.
      Al arrancar una pieza nueva salen los pasos de las categorías de muebles nuevos, y en una restauración los de restauraciones. Si ninguna es de ese tipo, salen todos.
    </p>

    <!-- Qué va a salir en cada sitio -->
    <div class="grid grid-cols-2 gap-2">
      <div v-for="u in USOS" :key="u.clave" class="rounded-lg bg-gray-50 border border-gray-100 px-2 py-1.5 min-w-0">
        <p class="text-[11px] text-gray-500 truncate">{{ u.nombre }}</p>
        <p class="text-xs font-semibold text-gray-800 truncate">{{ resumenDe(u.clave) }}</p>
      </div>
    </div>

    <div v-for="(g, i) in lista" :key="g.id ?? 'n' + i" class="rounded-xl border border-gray-200 p-3 space-y-2.5">
      <div class="flex items-center gap-2">
        <input v-model="g.nombre" @input="cambiado = true" type="text" maxlength="60" placeholder="Nombre (ej: Restaurar)"
          class="flex-1 min-w-0 rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <button type="button" @click="quitar(i)" class="p-1 rounded text-red-500 hover:bg-red-50" title="Quitar categoría" aria-label="Quitar categoría">
          <TrashIcon class="w-4 h-4" />
        </button>
      </div>

      <div>
        <p class="text-[11px] text-gray-500 mb-1">Se usa al arrancar <span class="text-gray-400">(ninguno = solo para ordenar)</span></p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="u in USOS" :key="u.clave" type="button" @click="alternar(g.usos, u.clave)"
            :class="['px-3 py-1 rounded-full text-xs font-semibold border',
              g.usos.includes(u.clave) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300']">
            {{ u.nombre }}
          </button>
        </div>
      </div>

      <div>
        <p class="text-[11px] text-gray-500 mb-1">Pasos <span class="text-gray-400">({{ g.pasos.length }})</span></p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="t in pasosActivos" :key="t.clave" type="button" @click="alternar(g.pasos, t.clave)"
            :class="['px-2.5 py-1 rounded-full text-xs font-semibold border-2 transition-opacity',
              clasesDeColor(t.color),
              g.pasos.includes(t.clave) ? 'border-gray-700' : 'border-transparent opacity-45']">
            {{ g.pasos.includes(t.clave) ? '✓ ' : '' }}{{ t.nombre }}
          </button>
        </div>
      </div>
    </div>

    <button type="button" @click="agregar"
      class="w-full py-2.5 rounded-xl border-2 border-dashed border-gray-300 text-sm font-medium text-gray-500 hover:border-blue-400 hover:text-blue-600 flex items-center justify-center gap-1.5">
      <PlusIcon class="w-4 h-4" /> Agregar categoría
    </button>

    <div class="flex gap-2 pt-1">
      <button v-if="cambiado" type="button" @click="copiar" :disabled="guardando"
        class="flex-1 py-2 rounded-lg bg-gray-100 text-gray-700 text-xs font-semibold">Deshacer</button>
      <button type="button" @click="guardar" :disabled="guardando || !cambiado"
        class="flex-1 py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
        <IconoS v-if="guardando" class="w-4 h-4" />
        {{ guardando ? 'Guardando…' : 'Guardar categorías' }}
      </button>
    </div>
  </div>
</template>
