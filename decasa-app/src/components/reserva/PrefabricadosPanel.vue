<script setup>
/**
 * Prefabricados (pestaña de Reserva): el inventario interno de piezas a medio
 * hacer. Usuario, 2026-12-11: "usa los mismos productos de inventario y de
 * reserva, solo es agregarle el stock y la función de poder pasarlo a
 * producción… el stock se agrega desde cada card de cada producto, como en
 * reserva aparecen todos".
 *
 * Salen todos los productos activos; cada tarjeta tiene su stock prefabricado
 * (por medida, opcional), Agregar / Quitar / Contar, Historial y "A
 * producción". Desde Producción también se sacan al arrancar una pieza
 * (UsarPrefabricado). No se venden ni se ven como plata.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { MagnifyingGlassIcon, PlusIcon, XMarkIcon, PhotoIcon, ArchiveBoxIcon, CubeTransparentIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import ProducirModal from '@/components/produccion/ProducirModal.vue'
import api from '@/api'
import { getPrefabricadosPorProducto, moverStockPrefabricado, getMovimientosPrefabricadoProducto, pasarATerminados } from '@/api/prefabricados'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

const toast = useToast()
const auth  = useAuthStore()
const primerError = (e) => e.response?.data?.message || Object.values(e.response?.data?.errors || {})[0]?.[0]

// ── Lista ───────────────────────────────────────────────────────────────
const lista      = ref([])
const resumen    = ref({ productos: 0, unidades: 0 })
const etapas     = ref([])
const categorias = ref([])
const pagina     = ref(1)
const hayMas     = ref(false)
const cargando   = ref(true)
const cargandoMas = ref(false)
const busqueda   = ref('')
const categoria  = ref('')
const existencia = ref('')

const EXISTENCIAS = [
  { valor: '',    texto: 'Todos' },
  { valor: 'con', texto: 'Con prefabricados' },
  { valor: 'sin', texto: 'Sin prefabricados' },
]

let pedido = 0
async function cargar(mas = false) {
  const mio = ++pedido
  if (mas) cargandoMas.value = true
  else { cargando.value = true; pagina.value = 1 }
  try {
    const { data } = await getPrefabricadosPorProducto({
      search: busqueda.value.trim(), categoria: categoria.value, existencia: existencia.value, page: pagina.value,
    })
    if (mio !== pedido) return // respuesta vieja: se bota
    lista.value   = mas ? [...lista.value, ...data.lista.data] : data.lista.data
    hayMas.value  = data.lista.current_page < data.lista.last_page
    resumen.value = data.resumen
    etapas.value  = data.etapas
  } catch (e) {
    if (mio === pedido) toast.error(primerError(e) || 'No se pudieron cargar los prefabricados.')
  } finally {
    if (mio === pedido) { cargando.value = false; cargandoMas.value = false }
  }
}
function verMas() { pagina.value++; cargar(true) }

let espera = null
watch(busqueda, () => { clearTimeout(espera); espera = setTimeout(() => cargar(), 350) })
watch([categoria, existencia], () => cargar())
onMounted(() => {
  cargar()
  api.get('/productos/categorias', { silencioso: true }).then(({ data }) => { categorias.value = data.filter(Boolean) }).catch(() => {})
})

const nombreEtapa = (clave) => etapas.value.find(e => e.clave === clave)?.nombre || clave
const filasConStock = (p) => p.filas.filter(f => f.cantidad > 0)

// ── Agregar / quitar / contar ───────────────────────────────────────────
const movAbierto   = ref(false)
const movProd      = ref(null)
const movTipo      = ref('entrada')
const movMedida    = ref('')        // '' = sin medida
const movEtapa     = ref('')
const movCant      = ref(1)
const movMotivo    = ref('')
const movMedidas   = ref([])        // las del producto en el inventario + las que ya tiene
const movGuardando = ref(false)
const movError     = ref('')

const TIPOS_MOV = [
  { valor: 'entrada', label: 'Agregar', ayuda: 'Llegaron o se hicieron piezas.' },
  { valor: 'salida',  label: 'Quitar',  ayuda: 'Se dañaron o salieron por otra razón (lo que va al taller sale solo con "A producción").' },
  { valor: 'ajuste',  label: 'Contar',  ayuda: 'Escribe cuántas hay de verdad; el sistema anota la diferencia.' },
]

const normal = (m) => String(m ?? '').trim().toLowerCase().replace(',', '.').replace(/\s+|m(ts?)?\.?$/g, '')
const filaActual = computed(() => movProd.value?.filas.find(f => normal(f.medida) === normal(movMedida.value)) ?? null)
const hayAhora   = computed(() => filaActual.value?.cantidad ?? 0)
const quedan     = computed(() => {
  const c = Number(movCant.value) || 0
  return movTipo.value === 'entrada' ? hayAhora.value + c : movTipo.value === 'salida' ? hayAhora.value - c : c
})

async function abrirMov(p, tipo) {
  movProd.value  = p
  movTipo.value  = tipo
  // Con una sola medida con stock (o ninguna), esa queda escogida.
  const conStock = filasConStock(p)
  movMedida.value = (conStock.length === 1 ? conStock[0].medida : (p.filas[0]?.medida)) ?? ''
  movEtapa.value  = filaActual.value?.etapa ?? ''
  movCant.value   = tipo === 'ajuste' ? hayAhora.value : 1
  movMotivo.value = ''
  movError.value  = ''
  movMedidas.value = [...new Set(p.filas.map(f => f.medida).filter(Boolean))]
  movAbierto.value = true
  try {
    const { data } = await api.get(`/productos/${p.id}/variante-configs`, { silencioso: true })
    const delInventario = (data ?? []).flatMap(g => (g.items ?? []).map(i => i.opcion_nombre)).filter(Boolean)
    const todas = [...movMedidas.value]
    for (const m of delInventario) if (!todas.some(x => normal(x) === normal(m))) todas.push(m)
    movMedidas.value = todas
  } catch {}
}
function escogerMedida(m) {
  movMedida.value = m
  movEtapa.value  = filaActual.value?.etapa ?? movEtapa.value
  if (movTipo.value === 'ajuste') movCant.value = hayAhora.value
}
function cambiarTipo(t) {
  movTipo.value = t
  movCant.value = t === 'ajuste' ? hayAhora.value : 1
}

async function guardarMov() {
  const c = Number(movCant.value)
  if (!Number.isInteger(c) || c < 0 || (movTipo.value !== 'ajuste' && c === 0)) { movError.value = 'Escribe una cantidad válida.'; return }
  if (movTipo.value !== 'entrada' && !movMotivo.value.trim()) { movError.value = 'Escribe el motivo.'; return }
  if (quedan.value < 0) { movError.value = `Solo hay ${hayAhora.value}.`; return }
  movGuardando.value = true
  movError.value = ''
  try {
    await moverStockPrefabricado(movProd.value.id, {
      tipo: movTipo.value, cantidad: c, medida: movMedida.value || null,
      etapa: movEtapa.value || null, motivo: movMotivo.value.trim() || null,
    })
    toast.success('Listo.')
    movAbierto.value = false
    cargar()
  } catch (e) {
    movError.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    movGuardando.value = false
  }
}

// ── Historial ───────────────────────────────────────────────────────────
const histAbierto  = ref(false)
const histProd     = ref(null)
const histMovs     = ref([])
const histCargando = ref(false)
const ETIQUETA_MOV = {
  entrada:    { label: 'Agregado',     cls: 'bg-green-100 text-green-700' },
  taller:     { label: 'Del taller',   cls: 'bg-blue-100 text-blue-700' },
  salida:     { label: 'Quitado',      cls: 'bg-red-100 text-red-700' },
  ajuste:     { label: 'Conteo',       cls: 'bg-amber-100 text-amber-700' },
  produccion: { label: 'A producción', cls: 'bg-purple-100 text-purple-700' },
  devuelto:   { label: 'Volvió',       cls: 'bg-blue-100 text-blue-700' },
  terminado:  { label: 'A Terminados', cls: 'bg-green-100 text-green-700' },
}
const fechaCorta = (iso) => iso
  ? new Date(iso).toLocaleString('es-CO', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'America/Bogota' })
  : ''

async function abrirHistorial(p) {
  histProd.value = p
  histMovs.value = []
  histAbierto.value = true
  histCargando.value = true
  try {
    const { data } = await getMovimientosPrefabricadoProducto(p.id)
    histMovs.value = data
  } catch (e) {
    toast.error(primerError(e) || 'No se pudo cargar el historial.')
  } finally {
    histCargando.value = false
  }
}

// ── Pasar directo a Terminados ──────────────────────────────────────────
// Atajo (usuario, 2026-12-12): si se les pasó mandarlo a producción y ya está
// terminado, sale de aquí y entra al stock de Terminados de la Reserva. Mueve
// inventario vendible: supervisor o quien maneja la Reserva.
const puedeTerminar = computed(() => auth.isSupervisor || auth.puedeReserva)
const termAbierto   = ref(false)
const termProd      = ref(null)
const termFilaId    = ref(null)
const termCant      = ref(1)
const termNota      = ref('')
const termGuardando = ref(false)
const termError     = ref('')
const termFila = computed(() => termProd.value?.filas.find(f => f.id === termFilaId.value) ?? null)

function abrirTerminar(p) {
  termProd.value   = p
  termFilaId.value = filasConStock(p)[0]?.id ?? null
  termCant.value   = 1
  termNota.value   = ''
  termError.value  = ''
  termAbierto.value = true
}

async function guardarTerminar() {
  const c = Number(termCant.value)
  if (!termFila.value) { termError.value = 'Escoge la medida.'; return }
  if (!Number.isInteger(c) || c < 1) { termError.value = 'Escribe una cantidad válida.'; return }
  if (c > termFila.value.cantidad) { termError.value = `Solo hay ${termFila.value.cantidad}.`; return }
  termGuardando.value = true
  termError.value = ''
  try {
    await pasarATerminados(termProd.value.id, { cantidad: c, medida: termFila.value.medida || null, motivo: termNota.value.trim() || null })
    toast.success(`${c} pasaron a Terminados de la Reserva.`)
    termAbierto.value = false
    cargar()
  } catch (e) {
    termError.value = primerError(e) || 'No se pudo pasar.'
  } finally {
    termGuardando.value = false
  }
}

// ── A producción ────────────────────────────────────────────────────────
// Abre "Producir" con el producto escogido y, si tiene una sola medida con
// stock, ese prefabricado ya marcado (con varias, la persona escoge).
const puedeMandar     = computed(() => auth.isSupervisor || auth.gestionaProduccion)
const producirAbierto = ref(false)
const producirInicial = ref(null)
function mandarAProduccion(p) {
  const conStock = filasConStock(p)
  producirInicial.value = {
    productos: [{ id: p.id, nombre: p.nombre, categoria: p.categoria }],
    prefabricadoId: conStock.length === 1 ? conStock[0].id : null,
    cantidad: 1,
  }
  producirAbierto.value = true
}
</script>

<template>
  <div class="space-y-3">
    <div class="flex items-start gap-2 rounded-xl bg-purple-50 px-3 py-2 text-xs text-purple-700">
      <CubeTransparentIcon class="w-4 h-4 flex-shrink-0 mt-0.5" />
      <p>Piezas a medio hacer de los productos del inventario (esqueletos, asientos sin tapizar…). No se venden: se cuentan y se mandan a producción.</p>
    </div>

    <!-- Resumen -->
    <div class="bg-white rounded-xl shadow-sm p-3 flex items-center gap-3">
      <div class="flex-1 min-w-0">
        <p class="text-2xl font-bold text-gray-800 leading-none">{{ resumen.unidades }}</p>
        <p class="text-xs text-gray-500 mt-1">prefabricados en {{ resumen.productos }} producto{{ resumen.productos === 1 ? '' : 's' }}</p>
      </div>
    </div>

    <!-- Buscador -->
    <div class="relative">
      <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400" />
      <input v-model="busqueda" placeholder="Buscar por nombre o categoría..."
        class="w-full rounded-lg border border-gray-300 pl-10 pr-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
    </div>

    <!-- Categorías -->
    <div v-if="categorias.length" class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide">
      <button type="button" @click="categoria = ''"
        :class="['shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoria === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400']">
        Todas
      </button>
      <button v-for="c in categorias" :key="c" type="button" @click="categoria = c"
        :class="['shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoria === c ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400']">
        {{ c }}
      </button>
    </div>

    <!-- Con / sin -->
    <div class="flex gap-1.5 overflow-x-auto scrollbar-hide">
      <button v-for="e in EXISTENCIAS" :key="e.valor" type="button" @click="existencia = e.valor"
        :class="['shrink-0 rounded-full border px-2.5 py-1.5 text-xs font-semibold transition-colors',
          existencia === e.valor ? 'border-purple-500 text-purple-600 bg-white' : 'border-gray-200 text-gray-500 bg-white hover:border-gray-300']">
        {{ e.texto }}
      </button>
    </div>

    <!-- Lista -->
    <div v-if="cargando && !lista.length" class="flex justify-center py-12"><IconoS class="w-8 h-8 text-purple-500" /></div>
    <EmptyState v-else-if="!lista.length"
      :message="(busqueda || categoria || existencia) ? 'Ningún producto coincide con el filtro.' : 'No hay productos en el inventario.'" />
    <ul v-else class="space-y-2" :class="{ 'opacity-60': cargando }">
      <li v-for="p in lista" :key="p.id" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-start gap-3">
          <div class="flex-shrink-0 w-12 h-12 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center">
            <img v-if="p.foto_url" :src="cloudinaryOpt(p.foto_url, 160)" :alt="p.nombre" class="w-full h-full object-cover" />
            <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
          </div>
          <div class="flex-1 min-w-0">
            <p class="font-medium text-sm text-gray-800 truncate">{{ p.nombre }}</p>
            <p class="text-xs text-gray-400">{{ p.categoria }}</p>
          </div>
          <button type="button" @click="abrirHistorial(p)" class="text-gray-500 text-xs font-medium flex items-center gap-1 flex-shrink-0">
            <ArchiveBoxIcon class="w-4 h-4" /> Historial
          </button>
        </div>

        <!-- Stock prefabricado -->
        <div class="flex items-center gap-3 rounded-lg bg-gray-50 px-3 py-2">
          <div class="text-center flex-shrink-0">
            <p :class="['text-lg font-bold leading-none', p.prefabricados > 0 ? 'text-purple-700' : 'text-gray-300']">{{ p.prefabricados }}</p>
            <p class="text-xs text-gray-400 mt-0.5">Prefabricados</p>
          </div>
          <div v-if="filasConStock(p).length" class="flex flex-wrap gap-1 min-w-0">
            <span v-for="f in filasConStock(p)" :key="f.id" class="rounded-full bg-white border border-gray-200 text-xs font-semibold text-gray-600 px-2 py-0.5">
              {{ f.medida || 'Sin medida' }} · {{ f.cantidad }}<template v-if="f.etapa"> · hasta {{ nombreEtapa(f.etapa) }}</template>
            </span>
          </div>
        </div>

        <div class="flex gap-2">
          <button type="button" @click="abrirMov(p, 'entrada')"
            class="flex-1 flex items-center justify-center gap-1.5 bg-green-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-green-700">
            <PlusIcon class="w-4 h-4" /> Agregar
          </button>
          <button type="button" @click="abrirMov(p, 'salida')" :disabled="!p.prefabricados"
            class="flex-1 flex items-center justify-center gap-1.5 bg-red-50 text-red-600 rounded-lg py-2 text-sm font-semibold hover:bg-red-100 disabled:opacity-40">
            <XMarkIcon class="w-4 h-4" /> Quitar
          </button>
          <button type="button" @click="abrirMov(p, 'ajuste')"
            class="flex-shrink-0 bg-gray-100 text-gray-700 rounded-lg px-3 py-2 text-sm font-semibold">
            Contar
          </button>
        </div>
        <div v-if="p.prefabricados > 0 && (puedeMandar || puedeTerminar)" class="flex gap-2">
          <button v-if="puedeMandar" type="button" @click="mandarAProduccion(p)"
            class="flex-1 bg-purple-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-purple-700">
            Mandar a producción
          </button>
          <button v-if="puedeTerminar" type="button" @click="abrirTerminar(p)"
            class="flex-1 bg-white border border-green-600 text-green-700 rounded-lg py-2 text-sm font-semibold hover:bg-green-50">
            Pasar a terminados
          </button>
        </div>
      </li>
    </ul>

    <div v-if="hayMas" class="text-center">
      <button type="button" @click="verMas" :disabled="cargandoMas"
        class="inline-flex items-center gap-2 text-sm font-semibold text-purple-600 disabled:opacity-50">
        <IconoS v-if="cargandoMas" class="w-4 h-4" /> Ver más
      </button>
    </div>

    <!-- Hoja: agregar / quitar / contar -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="movAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="movAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="movAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm max-h-[90vh] overflow-y-auto p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Prefabricados</h3>
                <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ movProd?.nombre }}</p>
              </div>
              <button type="button" @click="movAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="flex bg-gray-100 rounded-xl p-1">
              <button v-for="t in TIPOS_MOV" :key="t.valor" type="button" @click="cambiarTipo(t.valor)"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold', movTipo === t.valor ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                {{ t.label }}
              </button>
            </div>
            <p class="text-xs text-gray-500">{{ TIPOS_MOV.find(t => t.valor === movTipo)?.ayuda }}</p>

            <!-- Medida (opcional) -->
            <div>
              <p class="text-sm font-medium text-gray-700 mb-1">Medida <span class="font-normal text-gray-400">(opcional)</span></p>
              <div class="flex flex-wrap gap-1.5">
                <button type="button" @click="escogerMedida('')"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', movMedida === '' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                  Sin medida
                </button>
                <button v-for="m in movMedidas" :key="m" type="button" @click="escogerMedida(m)"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', normal(movMedida) === normal(m) ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                  {{ m }}
                </button>
              </div>
            </div>

            <!-- Hasta qué paso llega (al agregar o contar) -->
            <div v-if="movTipo !== 'salida' && etapas.length">
              <p class="text-sm font-medium text-gray-700 mb-1">Hasta qué paso del taller llega <span class="font-normal text-gray-400">(opcional)</span></p>
              <div class="flex flex-wrap gap-1.5">
                <button type="button" @click="movEtapa = ''"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', movEtapa === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                  Sin decir
                </button>
                <button v-for="e in etapas" :key="e.clave" type="button" @click="movEtapa = e.clave"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', movEtapa === e.clave ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                  {{ e.nombre }}
                </button>
              </div>
              <p class="text-xs text-gray-400 mt-1">Al mandarlo a producción, esos pasos se saltan.</p>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="pref-cant">{{ movTipo === 'ajuste' ? 'Cuántas hay' : 'Cantidad' }}</label>
              <input id="pref-cant" v-model.number="movCant" type="number" min="0" inputmode="numeric"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              <p class="text-xs mt-1" :class="quedan < 0 ? 'text-red-600' : 'text-gray-500'">Hay {{ hayAhora }} · quedan {{ quedan }}</p>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="pref-motivo">Motivo{{ movTipo === 'entrada' ? ' (opcional)' : '' }}</label>
              <input id="pref-motivo" v-model="movMotivo" type="text" maxlength="200"
                :placeholder="movTipo === 'salida' ? 'Ej: Se dañó' : movTipo === 'ajuste' ? 'Ej: Conteo del sábado' : 'Ej: Las hizo Jorge'"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>

            <p v-if="movError" class="text-xs text-red-600">{{ movError }}</p>
            <div class="flex gap-3">
              <button type="button" @click="movAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarMov" :disabled="movGuardando"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="movGuardando" class="w-4 h-4" />
                {{ movGuardando ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: pasar a terminados -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="termAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="termAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="termAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm max-h-[90vh] overflow-y-auto p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Pasar a terminados</h3>
                <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ termProd?.nombre }}</p>
              </div>
              <button type="button" @click="termAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <p class="text-xs text-gray-500">
              Para cuando ya está terminado y no se mandó a producción: sale de Prefabricados y entra al stock de
              Terminados de la Reserva, listo para vender. La tela o medida se reparte allá, como cualquier entrada.
            </p>

            <fieldset v-if="filasConStock(termProd).length > 1" class="min-w-0">
              <legend class="text-sm font-medium text-gray-700 mb-1">Medida</legend>
              <div class="flex flex-wrap gap-1.5">
                <button v-for="f in filasConStock(termProd)" :key="f.id" type="button" @click="termFilaId = f.id"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', termFilaId === f.id ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                  {{ f.medida || 'Sin medida' }} · {{ f.cantidad }}
                </button>
              </div>
            </fieldset>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="term-cant">Cuántas</label>
              <input id="term-cant" v-model.number="termCant" type="number" min="1" :max="termFila?.cantidad" inputmode="numeric"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500" />
              <p class="text-xs mt-1 text-gray-500">Hay {{ termFila?.cantidad ?? 0 }}{{ termFila?.medida ? ' de ' + termFila.medida : '' }} en Prefabricados</p>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="term-nota">Nota (opcional)</label>
              <input id="term-nota" v-model="termNota" type="text" maxlength="200" placeholder="Ej: Se tapizaron sin pasar por producción"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500" />
            </div>

            <p v-if="termError" class="text-xs text-red-600">{{ termError }}</p>
            <div class="flex gap-3">
              <button type="button" @click="termAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarTerminar" :disabled="termGuardando"
                class="flex-1 bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="termGuardando" class="w-4 h-4" />
                {{ termGuardando ? 'Pasando…' : 'Pasar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: historial -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="histAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="histAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="histAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[85vh] flex flex-col">
            <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-3 border-b border-gray-100">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Historial de prefabricados</h3>
                <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ histProd?.nombre }}</p>
              </div>
              <button type="button" @click="histAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <div class="flex-1 overflow-y-auto px-5 py-3">
              <div v-if="histCargando" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-purple-500" /></div>
              <p v-else-if="!histMovs.length" class="text-sm text-gray-500 text-center py-8">Todavía no hay movimientos.</p>
              <ul v-else class="divide-y divide-gray-100">
                <li v-for="m in histMovs" :key="m.id" class="py-2.5 flex items-start gap-3">
                  <span :class="['mt-0.5 text-xs font-semibold px-2 py-0.5 rounded-full shrink-0', (ETIQUETA_MOV[m.tipo] || ETIQUETA_MOV.ajuste).cls]">
                    {{ (ETIQUETA_MOV[m.tipo] || { label: m.tipo }).label }}
                  </span>
                  <div class="flex-1 min-w-0">
                    <p class="text-sm text-gray-800">
                      <span class="font-semibold">{{ m.cantidad > 0 ? '+' : '' }}{{ m.cantidad }}</span>
                      <span class="text-gray-500"> · quedan {{ m.saldo }}</span>
                      <span v-if="m.medida" class="text-gray-500"> · {{ m.medida }}</span>
                    </p>
                    <p v-if="m.motivo" class="text-xs text-gray-500 break-words">{{ m.motivo }}</p>
                    <p class="text-xs text-gray-400">{{ m.usuario || 'Sistema' }} · {{ fechaCorta(m.fecha) }}</p>
                  </div>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Mandar a producción: "Producir" con el producto y el prefabricado ya puestos -->
    <ProducirModal :show="producirAbierto" :inicial="producirInicial" @close="producirAbierto = false" @creada="cargar()" />
  </div>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
