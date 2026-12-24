<script setup>
/**
 * Costos de producción: cuánto cuesta fabricar cada mueble (fichas técnicas),
 * a qué precio están los materiales, cuánto vale cada hora de cada oficio,
 * qué margen deja cada producto y qué tan bien estima el cotizador con IA.
 *
 * Esta vista solo arma las pestañas y abre los paneles; cada pestaña vive en
 * components/costos/. Lo compartido (tarifas, factor, formatos) está en
 * components/costos/useCostos.js.
 */
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PlusIcon } from '@heroicons/vue/24/outline'
import TabProductos from '@/components/costos/TabProductos.vue'
import TabMateriales from '@/components/costos/TabMateriales.vue'
import TabTarifas from '@/components/costos/TabTarifas.vue'
import TabMargenes from '@/components/costos/TabMargenes.vue'
import TabPrecision from '@/components/costos/TabPrecision.vue'
import TabSimulador from '@/components/costos/TabSimulador.vue'
import TabCostoReal from '@/components/costos/TabCostoReal.vue'
import ArchivadosCostos from '@/components/costos/ArchivadosCostos.vue'
import FichaDetalle from '@/components/costos/FichaDetalle.vue'
import FichaNueva from '@/components/costos/FichaNueva.vue'
import RecetaProducto from '@/components/costos/RecetaProducto.vue'
import { confirmar } from '@/composables/useConfirmar'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const route  = useRoute()
const router = useRouter()

const PESTANAS = [
  { id: 'productos',  label: 'Productos' },
  { id: 'materiales', label: 'Materiales' },
  { id: 'tarifas',    label: 'Tarifas' },
  { id: 'margenes',   label: 'Márgenes' },
  { id: 'real',       label: 'Costo real' },
  { id: 'simulador',  label: 'Simulador' },
  { id: 'precision',  label: 'Precisión IA' },
]

// La pestaña va en la URL (?tab=…) para que recargar o volver atrás no la pierda
const pestana = computed(() => PESTANAS.some(p => p.id === route.query.tab) ? route.query.tab : 'productos')

const refProductos = ref(null)
const refMargenes  = ref(null)
const refTarifas   = ref(null)

async function irA(id) {
  if (id === pestana.value) return
  if (refTarifas.value?.hayCambios && !await confirmar('Hay cambios de tarifas sin guardar. ¿Salir sin guardarlos?', { titulo: '¿Salir sin guardar las tarifas?', boton: 'Salir sin guardar', tono: 'peligro' })) return
  router.replace({ query: { ...route.query, tab: id } })
}

// ── Paneles ──────────────────────────────────────────────────────────────────
const fichaAbierta = ref(null)
const creando      = ref(false)
// Lo archivado: 'fichas' | 'materiales' | null
const archivados   = ref(null)
// Receta de un producto de Inventario: { producto, version, categoria_ficha } o null (ficha suelta)
const destinoNueva = ref(null)

// Lo que trajo la pestaña Productos: productos con su receta y fichas sueltas
const recetas         = ref({ productos: [], sueltas: [] })
const productoAbierto = ref(null)   // id
const producto        = computed(() => recetas.value.productos.find(p => p.id === productoAbierto.value) ?? null)

// Las categorías de las fichas (las del cotizador) para escoger al crear o editar una
const categorias = computed(() => {
  const todas = [
    ...recetas.value.productos.flatMap(p => [...p.fichas, ...p.versiones.flatMap(v => v.fichas)].map(f => f.categoria)),
    ...recetas.value.sueltas.map(f => f.categoria),
  ]
  return [...new Set(todas.filter(Boolean))].sort()
})

function nuevaSuelta() {
  destinoNueva.value = null
  creando.value      = true
}

function crearReceta(destino) {
  destinoNueva.value = destino
  creando.value      = true
}

// Las fichas cambiaron (se guardó una, cambió un precio o una tarifa): lo que
// está a la vista se recarga; lo que no, se recarga solo al volver a abrirlo.
function fichasCambiaron() {
  refProductos.value?.cargar()
  refMargenes.value?.cargar()
}

function onCreada(id) {
  creando.value      = false
  fichaAbierta.value = id
  fichasCambiaron()
}

function onEliminada() {
  fichaAbierta.value = null
  fichasCambiaron()
}

function onDuplicada(id) {
  fichaAbierta.value = id
  fichasCambiaron()
}

// Al cambiar de pestaña no se queda un panel abierto encima
watch(pestana, () => { fichaAbierta.value = null; productoAbierto.value = null })
</script>

<template>
  <div class="p-4 pantalla space-y-4 pb-8">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="flex items-center gap-2">
        <BotonAtras />
        <h2 class="text-lg font-bold text-gray-800">Costos de producción</h2>
      </div>
      <!-- Los productos se crean en Inventario; esto es para una ficha que no es de ningún
           producto (un mueble de referencia para el cotizador) -->
      <button v-if="pestana === 'productos'" @click="nuevaSuelta" title="Ficha que no es de un producto de Inventario"
        class="flex items-center gap-1 px-3 py-1.5 rounded-lg bg-gray-100 text-gray-700 text-xs font-semibold hover:bg-gray-200 transition-colors">
        <PlusIcon class="w-3.5 h-3.5" />Ficha suelta
      </button>
    </div>

    <FilaDesliza etiqueta="nav" class="flex gap-1 bg-gray-100 rounded-xl p-1 overflow-x-auto [scrollbar-width:none]" aria-label="Secciones de costos">
      <button v-for="p in PESTANAS" :key="p.id" @click="irA(p.id)"
        :aria-current="pestana === p.id ? 'page' : undefined"
        :class="['flex-1 min-w-max px-2.5 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap transition-colors',
          pestana === p.id ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500 hover:text-gray-700']">
        {{ p.label }}
      </button>
    </FilaDesliza>

    <KeepAlive :include="['TabProductos']">
      <TabProductos v-if="pestana === 'productos'" ref="refProductos"
        @abrir="id => fichaAbierta = id" @producto="id => productoAbierto = id" @cargado="d => recetas = d" @archivadas="archivados = 'fichas'" />
    </KeepAlive>
    <TabMateriales v-if="pestana === 'materiales'" @fichas-cambiaron="fichasCambiaron" @abrir="id => fichaAbierta = id" @archivados="archivados = 'materiales'" />
    <TabTarifas    v-if="pestana === 'tarifas'" ref="refTarifas" @fichas-cambiaron="fichasCambiaron" />
    <TabMargenes   v-if="pestana === 'margenes'" ref="refMargenes" @abrir="id => fichaAbierta = id" />
    <TabSimulador  v-if="pestana === 'simulador'" @abrir="id => fichaAbierta = id" />
    <TabCostoReal  v-if="pestana === 'real'" />
    <TabPrecision  v-if="pestana === 'precision'" />

    <ArchivadosCostos v-if="archivados" :key="archivados" :tipo="archivados" @cerrar="archivados = null" @devuelto="fichasCambiaron" />

    <RecetaProducto v-if="producto" :key="`p${producto.id}`" :producto="producto" :sueltas="recetas.sueltas"
      @cerrar="productoAbierto = null" @abrir="id => fichaAbierta = id" @crear="crearReceta" @cambio="fichasCambiaron" />

    <FichaDetalle v-if="fichaAbierta" :key="fichaAbierta" :ficha-id="fichaAbierta" :categorias="categorias"
      @cerrar="fichaAbierta = null" @actualizada="fichasCambiaron" @eliminada="onEliminada" @abrir="onDuplicada" />

    <FichaNueva v-if="creando" :categorias="categorias" :destino="destinoNueva" @cerrar="creando = false" @creada="onCreada" />
  </div>
</template>
