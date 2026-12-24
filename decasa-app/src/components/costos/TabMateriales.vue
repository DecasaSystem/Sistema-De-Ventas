<script setup>
/** Catálogo de materiales: lo que se compra para fabricar, a qué precio y en cuántas fichas se usa. */
import Buscador from '@/components/common/Buscador.vue'
import { ref, computed, onMounted } from 'vue'
import { descargarLibro } from '@/utils/exportarExcel'
import { PlusIcon, ArrowDownTrayIcon, TrashIcon, ChevronRightIcon, ArrowsRightLeftIcon } from '@heroicons/vue/24/outline'
import { getMateriales } from '@/api/materiales'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import AppSpinner from '@/components/common/AppSpinner.vue'
import MaterialForm from './MaterialForm.vue'
import MaterialEliminar from './MaterialEliminar.vue'
import MaterialReemplazar from './MaterialReemplazar.vue'
import MaterialColores from './MaterialColores.vue'
import ExistenciasMateriales from './ExistenciasMateriales.vue'
import { useColoresMaterial } from './coloresMaterial'
import { useCostos } from './useCostos'

// Cuando cambian precios, cambian los costos de las fichas
// `abrir`: abrir una ficha desde "Dónde se usa" del material
const emit = defineEmits(['fichas-cambiaron', 'abrir', 'archivados'])

const auth  = useAuthStore()
const toast = useToast()
const { formatPeso } = useCostos()

const materiales = ref([])
const cargando   = ref(false)
const busqueda   = ref('')
const filtro     = ref('todos')   // 'todos' | 'sin_uso'
// Catálogo (precios para las recetas) o Existencias (cuánto hay en bodega; auditoría ERP, Fase 2)
const vista      = ref('catalogo')
// Todo el catálogo (la lista sin buscar): es lo que sugiere el buscador.
const nombres    = ref([])
let pedido = 0   // al escribir rápido, la respuesta vieja se bota

async function cargar() {
  const mio = ++pedido
  cargando.value = true
  try {
    const { data } = await getMateriales(busqueda.value)
    if (mio !== pedido) return
    materiales.value = data
    if (!busqueda.value) nombres.value = data.map(m => m.nombre)
  } catch {
    toast.error('No se pudieron cargar los materiales.')
  } finally {
    if (mio === pedido) cargando.value = false
  }
}

const sinUso = computed(() => materiales.value.filter(m => !Number(m.usos)).length)

// Marcas de color ("falta actualizar el precio"…): filtrar por una y editar qué significa cada una
const { COLORES, color, significado, cargarLeyenda } = useColoresMaterial()
const filtroColor   = ref(null)
const editandoColores = ref(false)
const colorUsados = computed(() => COLORES
  .map(c => ({ ...c, n: materiales.value.filter(m => m.color === c.id).length }))
  // El del filtro activo sale aunque ya no lo tenga nadie, para poder quitarlo
  .filter(c => c.n || c.id === filtroColor.value))

const lista  = computed(() => {
  let l = filtro.value === 'sin_uso' ? materiales.value.filter(m => !Number(m.usos)) : materiales.value
  if (filtroColor.value) l = l.filter(m => m.color === filtroColor.value)
  return l
})

// ── Formularios ──────────────────────────────────────────────────────────────
const editando   = ref(undefined)   // undefined = cerrado, null = nuevo, objeto = editar
const eliminando = ref(null)

function onGuardado({ afectados }) {
  editando.value = undefined
  cargar()
  if (afectados) emit('fichas-cambiaron')
}

// Pasar el material a otro solo en algunas fichas (el material se queda)
const reemplazando = ref(null)

function onReemplazado({ afectados }) {
  reemplazando.value = null
  cargar()
  if (afectados) emit('fichas-cambiaron')
}

function onEliminado({ afectados }) {
  eliminando.value = null
  cargar()
  if (afectados) emit('fichas-cambiaron')
}

function exportarExcel() {
  const filas = lista.value.map(m => ({
    'Material':        m.nombre,
    'Se compra por':   m.unidad ?? '',
    'Precio unitario': Math.round(Number(m.precio_unitario) || 0),
    'Fichas que lo usan': Number(m.usos) || 0,
    'Color':           m.color ? significado(m.color) : '',
    'Descripción':     m.descripcion ?? '',
  }))
  return descargarLibro([{
    nombre: 'Materiales',
    filas,
    anchos: [{ wch: 40 }, { wch: 14 }, { wch: 16 }, { wch: 18 }, { wch: 28 }, { wch: 40 }],
  }], 'materiales_decasa.xlsx')
}

onMounted(() => { cargar(); cargarLeyenda() })
</script>

<template>
  <div class="flex gap-1 bg-gray-100 rounded-xl p-1 mb-3" role="tablist">
    <button role="tab" :aria-selected="vista === 'catalogo'" @click="vista = 'catalogo'"
      :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', vista === 'catalogo' ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">Catálogo y precios</button>
    <button role="tab" :aria-selected="vista === 'existencias'" @click="vista = 'existencias'"
      :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', vista === 'existencias' ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">Existencias</button>
  </div>

  <ExistenciasMateriales v-if="vista === 'existencias'" />

  <div v-else class="space-y-3">
    <div class="flex gap-2">
      <Buscador
        v-model="busqueda" class="flex-1 min-w-0"
        placeholder="Buscar material…"
        :nombres="nombres" :sin-resultados="!cargando && !materiales.length" @buscar="cargar"
      />
      <button @click="exportarExcel" :disabled="!lista.length" title="Descargar Excel" aria-label="Descargar Excel"
        class="flex items-center gap-1 px-3 rounded-xl bg-green-600 text-white text-xs font-semibold hover:bg-green-700 disabled:opacity-40">
        <ArrowDownTrayIcon class="w-4 h-4" /><span class="hidden sm:inline">Excel</span>
      </button>
      <button @click="editando = null"
        class="flex items-center gap-1 px-3 rounded-xl bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700">
        <PlusIcon class="w-4 h-4" />Material
      </button>
    </div>

    <div class="flex items-center justify-between gap-2">
      <p class="text-xs text-gray-400">{{ lista.length }} materiales. Toca uno para cambiar su precio.
        <button @click="emit('archivados')" class="ml-1 font-semibold text-blue-600 hover:text-blue-800">Archivados</button>
      </p>
      <div v-if="sinUso" class="flex gap-1 bg-gray-100 rounded-lg p-0.5 flex-shrink-0">
        <button @click="filtro = 'todos'"
          :class="['px-2 py-1 rounded-md text-xs font-semibold', filtro === 'todos' ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">Todos</button>
        <button @click="filtro = 'sin_uso'"
          :class="['px-2 py-1 rounded-md text-xs font-semibold', filtro === 'sin_uso' ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">Sin uso · {{ sinUso }}</button>
      </div>
    </div>

    <!-- Colores: tocar uno muestra solo los de ese color -->
    <div class="flex flex-wrap items-center gap-1.5">
      <button v-for="c in colorUsados" :key="c.id" @click="filtroColor = filtroColor === c.id ? null : c.id"
        :aria-pressed="filtroColor === c.id"
        :class="['flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold border max-w-full',
          filtroColor === c.id ? 'border-gray-800 text-gray-800 bg-white' : 'border-gray-200 text-gray-600 bg-white']">
        <span :class="['w-2.5 h-2.5 rounded-full flex-shrink-0', c.punto]" aria-hidden="true" />
        <span class="truncate">{{ significado(c.id) }}</span>
        <span class="text-gray-400 tabular-nums">{{ c.n }}</span>
      </button>
      <button @click="editandoColores = true" class="px-2 py-1 text-xs font-semibold text-blue-600 hover:text-blue-700">
        {{ colorUsados.length ? 'Editar colores' : 'Colores para marcar materiales' }}
      </button>
    </div>

    <AppSpinner v-if="cargando && !materiales.length" />

    <p v-else-if="!lista.length" class="text-center py-12 text-sm text-gray-400">
      {{ busqueda || filtroColor ? 'Ningún material coincide.' : 'El catálogo está vacío. Crea el primer material.' }}
    </p>

    <div v-else class="bg-white rounded-xl shadow-sm divide-y divide-gray-100 overflow-hidden">
      <div v-for="m in lista" :key="m.id" class="flex items-center">
        <button @click="editando = m" class="flex-1 min-w-0 flex items-center gap-3 px-3 py-3 hover:bg-gray-50 text-left">
          <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-gray-800 truncate flex items-center gap-1.5">
              <span v-if="color(m.color)" :class="['w-2.5 h-2.5 rounded-full flex-shrink-0', color(m.color).punto]"
                :title="significado(m.color)" role="img" :aria-label="significado(m.color)" />
              <span class="truncate">{{ m.nombre }}</span>
            </p>
            <p class="text-xs text-gray-400 truncate">
              <span :class="Number(m.usos) ? '' : 'text-amber-700'">{{ Number(m.usos) ? `En ${m.usos} ${Number(m.usos) === 1 ? 'ficha' : 'fichas'}` : 'Sin uso' }}</span>
              <template v-if="m.descripcion"> · {{ m.descripcion }}</template>
            </p>
          </div>
          <div class="text-right flex-shrink-0">
            <p class="text-sm font-semibold text-gray-900 tabular-nums">{{ formatPeso(m.precio_unitario) }}</p>
            <p class="text-xs text-gray-400 lowercase">por {{ m.unidad || 'unidad' }}</p>
          </div>
          <ChevronRightIcon class="w-4 h-4 text-gray-300 flex-shrink-0" />
        </button>
        <button v-if="Number(m.usos)" @click="reemplazando = m" title="Reemplazar en fichas" :aria-label="`Reemplazar ${m.nombre} en fichas`"
          class="self-stretch px-3 text-gray-300 hover:text-blue-600 hover:bg-gray-50">
          <ArrowsRightLeftIcon class="w-4 h-4" />
        </button>
        <button v-if="auth.isSupervisor" @click="eliminando = m" title="Archivar material" :aria-label="`Archivar ${m.nombre}`"
          class="self-stretch px-3 text-gray-300 hover:text-red-600 hover:bg-gray-50">
          <TrashIcon class="w-4 h-4" />
        </button>
      </div>
    </div>
  </div>

  <MaterialForm v-if="editando !== undefined" :material="editando" @cerrar="editando = undefined" @guardado="onGuardado"
    @reemplazar="m => { editando = undefined; reemplazando = m }"
    @abrir="id => { editando = undefined; emit('abrir', id) }" />
  <MaterialColores v-if="editandoColores" @cerrar="editandoColores = false" />
  <MaterialReemplazar v-if="reemplazando" :material="reemplazando" @cerrar="reemplazando = null" @reemplazado="onReemplazado" />
  <MaterialEliminar v-if="eliminando" :material="eliminando" @cerrar="eliminando = null" @eliminado="onEliminado" />
</template>
