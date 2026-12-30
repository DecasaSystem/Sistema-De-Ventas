<script setup>
import Buscador from '@/components/common/Buscador.vue'
import AvisoFiltrosBusqueda from '@/components/common/AvisoFiltrosBusqueda.vue'
import { useBusquedaAmpliada } from '@/composables/useBusquedaAmpliada'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useRouter } from 'vue-router'
import {
  PlusIcon,
  ChevronRightIcon,
  MapPinIcon,
} from '@heroicons/vue/24/outline'
import { StarIcon as StarSolid } from '@heroicons/vue/24/solid'
import { getUsuarios } from '@/api/usuarios'
import { getTiendas } from '@/api/ordenes'
import { getRoles } from '@/api/roles'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import EmptyState from '@/components/common/EmptyState.vue'

const router = useRouter()

const usuarios = ref([])
const tiendas = ref([])
// Los roles salen del catálogo: cada empresa crea los suyos, así que una
// lista escrita aquí siempre quedaría corta.
const roles = ref([])
const loading = ref(true)
const showFilters = ref(false)
const cargandoMas = ref(false)
const tieneMas = ref(false)
const sentinel = ref(null)
let observer = null

const paginaActual = ref(1)
const busqueda = ref('')
const filtros = ref({
  rol: '',
  tienda_id: '',
  estado: '',
})
useFiltrosRecordados('usuarios', { busqueda, filtros })

async function cargarTiendas() {
  await Promise.all([
    getTiendas().then(({ data }) => { tiendas.value = data }).catch(() => {}),
    getRoles().then(({ data }) => { roles.value = data }).catch(() => {}),
  ])
}

/** Los filtros puestos, en palabras: "Vendedor", "El Edén"… */
const filtrosPuestos = computed(() => {
  const f = filtros.value
  return [
    f.rol && (roles.value.find(r => r.clave === f.rol)?.nombre ?? f.rol),
    f.tienda_id && (tiendas.value.find(t => t.id === f.tienda_id)?.nombre ?? 'Una tienda'),
    f.estado && (f.estado === '1' ? 'Activos' : 'Inactivos'),
  ].filter(Boolean)
})
const { ampliada, pedir } = useBusquedaAmpliada(busqueda, filtrosPuestos)

let pedidoLista = 0   // al escribir rápido, la respuesta vieja se bota
async function cargarUsuarios(reset = true) {
  const mio = reset ? ++pedidoLista : pedidoLista
  if (reset) {
    // Con lista a la vista se recarga por debajo: escribiendo parpadearía.
    loading.value = !usuarios.value.length
    paginaActual.value = 1
  }
  try {
    const params = { page: paginaActual.value }
    if (!reset) params.page = paginaActual.value + 1
    if (busqueda.value.trim()) params.search = busqueda.value.trim()
    const puestos = {}
    if (filtros.value.rol) puestos.rol = filtros.value.rol
    if (filtros.value.tienda_id) puestos.tienda_id = filtros.value.tienda_id
    if (filtros.value.estado) puestos.estado = filtros.value.estado

    const { data } = await pedir(
      (sinFiltros) => getUsuarios(sinFiltros ? params : { ...params, ...puestos }),
      { sigue: !reset, vigente: () => mio === pedidoLista },
    )
    if (mio !== pedidoLista) return
    if (reset) {
      usuarios.value = data.data
    } else {
      usuarios.value.push(...data.data)
    }
    paginaActual.value = data.current_page
    tieneMas.value = data.current_page < data.last_page
  } catch {
    if (reset && mio === pedidoLista) usuarios.value = []
  } finally {
    if (mio === pedidoLista) {
      loading.value = false
      cargandoMas.value = false
    }
    if (tieneMas.value) nextTick(setupObserver)
  }
}

function loadMore() {
  if (cargandoMas.value || !tieneMas.value) return
  cargandoMas.value = true
  cargarUsuarios(false)
}

function setupObserver() {
  if (observer) observer.disconnect()
  observer = new IntersectionObserver((entries) => {
    if (entries[0].isIntersecting && tieneMas.value && !cargandoMas.value) {
      loadMore()
    }
  }, { rootMargin: '200px' })
  nextTick(() => {
    if (sentinel.value) observer.observe(sentinel.value)
  })
}

function applyFilters() {
  showFilters.value = false
  cargarUsuarios()
}

function clearFilters() {
  filtros.value = { rol: '', tienda_id: '', estado: '' }
  showFilters.value = false
  cargarUsuarios()
}

function goToUsuario(id) {
  router.push({ name: 'usuario-detalle', params: { id } })
}

function goToCrear() {
  router.push({ name: 'usuario-crear' })
}

// El color va por arquetipo, no por nombre: un rol nuevo ("Metalero") tiene
// que verse bien sin que nadie toque el código.
const rolBadgeCls = (u) => {
  const m = {
    supervisor: 'bg-blue-100 text-blue-700',
    conductor:  'bg-amber-100 text-amber-700',
    taller:     'bg-orange-100 text-orange-700',
    vendedor:   'bg-emerald-100 text-emerald-700',
  }
  return m[u.arquetipo] ?? 'bg-gray-100 text-gray-600'
}

// El nombre del rol sale del catalogo, no de una lista escrita en el codigo:
// los roles se crean desde el programa y esta lista quedaba siempre corta.
const rolLabel = (u) => u.rol_nombre ?? u.rol

const estadoBadgeCls = (activo) =>
  activo
    ? 'bg-green-100 text-green-700'
    : 'bg-red-100 text-red-700'

const estadoLabel = (activo) => activo ? 'Activo' : 'Inactivo'

onMounted(() => {
  cargarTiendas()
  cargarUsuarios()
})

onBeforeUnmount(() => {
  if (observer) observer.disconnect()
})
</script>

<template>
  <div class="p-4 pantalla space-y-3 pb-8">
    <!-- Header -->
    <div class="flex flex-wrap items-center gap-2">
      <div class="flex items-center gap-2 flex-1">
        <BotonAtras />
        <h2 class="text-lg font-bold text-gray-800">Trabajadores</h2>
      </div>
      <button
        @click="showFilters = !showFilters"
        class="relative text-sm text-blue-600 font-medium px-3 py-1.5 rounded-lg border border-blue-200 hover:bg-blue-50 transition-colors"
      >
        {{ showFilters ? 'Cerrar' : 'Filtros' }}
        <span v-if="filtrosPuestos.length" class="absolute -top-1 -right-1 w-2.5 h-2.5 rounded-full bg-blue-600 ring-2 ring-white" title="Hay filtros puestos"></span>
      </button>
      <button
        @click="goToCrear"
        class="bg-blue-600 text-white rounded-lg p-2 hover:bg-blue-700 transition-colors"
      >
        <PlusIcon class="w-5 h-5" />
      </button>
    </div>

    <!-- Buscador -->
    <Buscador
      v-model="busqueda"
      placeholder="Buscar por nombre o email..."
      fuente="usuarios" :sin-resultados="!loading && !usuarios.length" @buscar="cargarUsuarios()"
    />

    <!-- Filtros -->
    <div v-if="showFilters" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Rol</label>
        <select v-model="filtros.rol" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option value="">Todos</option>
          <option v-for="r in roles" :key="r.id" :value="r.clave">{{ r.nombre }}</option>
        </select>
      </div>
      <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Tienda</label>
        <select v-model="filtros.tienda_id" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option value="">Todas</option>
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
        </select>
      </div>
      <div>
        <label class="block text-xs font-medium text-gray-500 mb-1">Estado</label>
        <select v-model="filtros.estado" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option value="">Todos</option>
          <option value="1">Activos</option>
          <option value="0">Inactivos</option>
        </select>
      </div>
      <div class="flex gap-2">
        <button @click="clearFilters" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2 text-sm font-semibold hover:bg-gray-200">Limpiar</button>
        <button @click="applyFilters" class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700">Aplicar</button>
      </div>
    </div>

    <AvisoFiltrosBusqueda
      :busqueda="busqueda" :puestos="filtrosPuestos" :ampliada="ampliada" :hay="!loading && !!usuarios.length"
      donde="todos los trabajadores" @quitar="clearFilters"
    />

    <!-- Loading -->
    <AppSpinner v-if="loading" />

    <!-- Empty -->
    <EmptyState
      v-else-if="usuarios.length === 0"
      :message="busqueda ? 'No se encontraron usuarios.' : 'No hay usuarios registrados.'"
    />

    <!-- Lista -->
    <ul v-else class="rejilla">
      <li
        v-for="u in usuarios"
        :key="u.id"
        @click="goToUsuario(u.id)"
        class="bg-white rounded-xl shadow-sm p-4 flex items-center gap-3 cursor-pointer hover:bg-blue-50 transition-colors active:bg-blue-100"
      >
        <div class="flex-1 min-w-0">
          <div class="flex items-center gap-2 mb-1">
            <p class="font-medium text-gray-800 truncate">{{ u.nombre }}</p>
            <span :class="['inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium', rolBadgeCls(u)]">
              {{ rolLabel(u) }}
            </span>
            <span :class="['inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium', estadoBadgeCls(u.activo)]">
              {{ estadoLabel(u.activo) }}
            </span>
          </div>
          <p class="text-xs text-gray-400 truncate">{{ u.email }}</p>
          <p v-if="u.activo && (u.invitacion || u.correo_confirmado === false)" class="text-xs text-amber-700 truncate">
            {{ u.invitacion ? (u.invitacion.vencida ? 'Se venció la invitación' : 'Invitado, falta que acepte') : 'Correo sin confirmar' }}
          </p>
          <!-- Cómo le va en el taller: aquí es donde se decide a quién darle más trabajo -->
          <p v-if="u.desempeno?.pasos" class="text-xs flex items-center gap-1 mt-0.5">
            <template v-if="u.desempeno.calidad_promedio">
              <StarSolid v-for="n in Math.round(u.desempeno.calidad_promedio)" :key="n" class="w-3.5 h-3.5 text-amber-400" />
              <span class="text-gray-500 font-medium">{{ u.desempeno.calidad_promedio }}</span>
              <span class="text-gray-300">·</span>
            </template>
            <span class="text-gray-400">
              {{ u.desempeno.pasos }} paso{{ u.desempeno.pasos === 1 ? '' : 's' }}
              <span v-if="u.desempeno.horas_totales > 0">· {{ u.desempeno.horas_totales }}h</span>
            </span>
          </p>
          <p v-if="u.tienda_default && !['conductor','ebanista','despachador'].includes(u.rol)" class="text-xs text-gray-400 flex items-center gap-1 mt-0.5">
            <MapPinIcon class="w-3.5 h-3.5" />
            {{ u.tienda_default.nombre }}
          </p>
        </div>
        <ChevronRightIcon class="w-5 h-5 text-gray-300 flex-shrink-0" />
      </li>
    </ul>

    <!-- Sentinel infinite scroll -->
    <div ref="sentinel" class="py-4 text-center">
      <div v-if="cargandoMas" class="flex items-center gap-2 text-sm text-gray-400"><IconoS class="w-4 h-4" />Cargando más...</div>
      <div v-else-if="!tieneMas && usuarios.length > 0" class="text-xs text-gray-300">
        Mostrando {{ usuarios.length }} trabajadores
      </div>
    </div>
  </div>
</template>
