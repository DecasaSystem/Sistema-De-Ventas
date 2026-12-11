<script setup>
/**
 * Prefabricados: el inventario interno de la fábrica (usuario, 2026-12-11).
 *
 * "Los esqueletos de las sillas pero sin tapizar, asientos despegados… no se
 * vería para vender, solo para que se vea cuántos y cuáles hay para mandarlos
 * a producción." Solo unidades, nunca plata. Una pieza puede servir para
 * varios productos; la medida es opcional.
 *
 * Las unidades entran a mano (lo hecho por fuera del sistema, el conteo) o
 * solas, al cerrar el último paso de una fabricación interna con
 * "A Prefabricados" (Mis pasos). Todo cambio queda en el historial.
 */
import { ref, computed, onMounted, watch } from 'vue'
import { MagnifyingGlassIcon, PlusIcon, MinusIcon, XMarkIcon, PhotoIcon, PencilSquareIcon, ClockIcon, CubeTransparentIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import api from '@/api'
import {
  getPrefabricados, crearPrefabricado, editarPrefabricado, activarPrefabricado,
  moverPrefabricado, getMovimientosPrefabricado,
} from '@/api/prefabricados'
import { buscarProductos } from '@/api/fichas'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { comprimirAlTomar } from '@/utils/comprimirImagen'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { useAuthStore } from '@/stores/auth'
import ProducirModal from '@/components/produccion/ProducirModal.vue'

const toast = useToast()

// ── Lista ───────────────────────────────────────────────────────────────
const lista      = ref([])
const resumen    = ref({ piezas: 0, unidades: 0, bajo_minimo: 0 })
const etapas     = ref([])
const cargando   = ref(true)
const busqueda   = ref('')
const etapa      = ref('')
const existencia = ref('')
const archivados = ref(false)

const EXISTENCIAS = [
  { valor: '',            label: 'Todas' },
  { valor: 'con',         label: 'Con unidades' },
  { valor: 'sin',         label: 'En 0' },
  { valor: 'bajo_minimo', label: 'Pocas' },
]

let pedido = 0
async function cargar() {
  const mio = ++pedido
  cargando.value = true
  try {
    const { data } = await getPrefabricados({
      search: busqueda.value.trim(), etapa: etapa.value, existencia: existencia.value, archivados: archivados.value,
    })
    if (mio !== pedido) return // llegó una respuesta vieja: se bota
    lista.value   = data.data
    resumen.value = data.resumen
    etapas.value  = data.etapas
  } catch (e) {
    if (mio === pedido) toast.error(e.response?.data?.message || 'No se pudieron cargar los prefabricados.')
  } finally {
    if (mio === pedido) cargando.value = false
  }
}

let espera = null
watch(busqueda, () => { clearTimeout(espera); espera = setTimeout(cargar, 350) })
watch([etapa, existencia, archivados], cargar)
onMounted(cargar)

const nombreEtapa = (clave) => etapas.value.find(e => e.clave === clave)?.nombre || clave
const fotoDe = (p) => p.foto_url || p.productos?.find(x => x.foto_url)?.foto_url || null

// ── Agregar stock escogiendo del inventario ─────────────────────────────
// Usuario, 2026-12-11: "son productos que ya están en el inventario… es mejor
// escoger y recargar stock como en Reserva que crearlos todos de nuevo". Se
// escoge el producto y se le suman unidades al prefabricado que ya tiene (o se
// crea uno con ese producto, su nombre y su foto). Lo que no está en el
// inventario se crea a mano con el formulario de siempre.
const agAbierto   = ref(false)
const agBusca     = ref('')
const agResult    = ref([])
const agBuscando  = ref(false)
const agProducto  = ref(null)     // { id, nombre, foto_url, categoria }
const agExistentes = ref([])      // prefabricados activos de ese producto
const agCargando  = ref(false)
const agDestino   = ref(null)     // id del prefabricado al que se suma, o 'nuevo'
const agEtapa     = ref('')
const agMedida    = ref('')
const agMedidas   = ref([])       // medidas del producto (sugerencias)
const agCant      = ref(1)
const agGuardando = ref(false)
const agError     = ref('')

function abrirAgregar() {
  agBusca.value = ''
  agResult.value = []
  agProducto.value = null
  agExistentes.value = []
  agDestino.value = null
  agError.value = ''
  agAbierto.value = true
}

let agEspera = null
watch(agBusca, (t) => {
  clearTimeout(agEspera)
  if (t.trim().length < 2) { agResult.value = []; return }
  agEspera = setTimeout(async () => {
    agBuscando.value = true
    try {
      const { data } = await buscarProductos(t.trim())
      agResult.value = (Array.isArray(data) ? data : data.data || []).slice(0, 12)
    } catch { agResult.value = [] } finally { agBuscando.value = false }
  }, 300)
})

async function agEscoger(p) {
  agProducto.value = { id: p.id, nombre: p.nombre, foto_url: p.foto_url, categoria: p.categoria }
  agEtapa.value = ''
  agMedida.value = ''
  agCant.value = 1
  agError.value = ''
  agCargando.value = true
  agMedidas.value = []
  try {
    const [{ data }, medidas] = await Promise.all([
      getPrefabricados({ producto_id: p.id }),
      api.get(`/productos/${p.id}/variante-configs`, { silencioso: true }).then(r => r.data).catch(() => []),
    ])
    agExistentes.value = data.data ?? []
    if (!etapas.value.length) etapas.value = data.etapas ?? []
    agMedidas.value = [...new Set((medidas ?? []).flatMap(g => (g.items ?? []).map(i => i.opcion_nombre)).filter(Boolean))]
    // Si ya tiene uno solo, se le suma a ese; con varios, la persona escoge.
    agDestino.value = agExistentes.value.length === 1 ? agExistentes.value[0].id : (agExistentes.value.length ? null : 'nuevo')
  } catch (e) {
    agError.value = primerError(e) || 'No se pudo cargar.'
  } finally {
    agCargando.value = false
  }
}

const normalizarMedida = (m) => String(m ?? '').trim().toLowerCase().replace(',', '.').replace(/\s+|m(ts?)?\.?$/g, '')

async function guardarAgregar() {
  const c = Number(agCant.value)
  if (!Number.isInteger(c) || c < 1) { agError.value = 'Escribe cuántas llegaron.'; return }
  if (!agDestino.value) { agError.value = 'Escoge a cuál se le suman.'; return }
  agGuardando.value = true
  agError.value = ''
  try {
    let destino = agDestino.value
    // "Otro" con la misma etapa y medida que uno que ya existe: se suma a ese,
    // no se crea un repetido.
    if (destino === 'nuevo') {
      const igual = agExistentes.value.find(x => (x.etapa || '') === agEtapa.value && normalizarMedida(x.medida) === normalizarMedida(agMedida.value))
      if (igual) destino = igual.id
    }
    if (destino === 'nuevo') {
      await crearPrefabricado({
        nombre: agProducto.value.nombre,
        etapa: agEtapa.value || null,
        medida: agMedida.value.trim() || null,
        producto_ids: [agProducto.value.id],
        cantidad_inicial: c,
      })
    } else {
      await moverPrefabricado(destino, { tipo: 'entrada', cantidad: c, motivo: null })
    }
    toast.success(`Se agregaron ${c} a Prefabricados.`)
    agAbierto.value = false
    cargar()
  } catch (e) {
    agError.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    agGuardando.value = false
  }
}

function crearAMano() {
  agAbierto.value = false
  abrirNuevo()
}

// ── Mandar a producción ─────────────────────────────────────────────────
// Abre "Producir" con el producto y este prefabricado ya escogidos.
const auth = useAuthStore()
const puedeMandar = computed(() => auth.isSupervisor || auth.gestionaProduccion)
const producirAbierto = ref(false)
const producirInicial = ref(null)
function mandarAProduccion(p) {
  producirInicial.value = { productos: p.productos, prefabricadoId: p.id, cantidad: 1 }
  producirAbierto.value = true
}

// ── Crear / editar ──────────────────────────────────────────────────────
const formAbierto = ref(false)
const editando    = ref(null)   // el prefabricado que se edita, o null = nuevo
const form        = ref({})
const fotoArchivo = ref(null)
const fotoVista   = ref(null)
const guardando   = ref(false)
const errorForm   = ref('')

function abrirNuevo() {
  editando.value = null
  form.value = { nombre: '', etapa: '', medida: '', notas: '', stock_minimo: '', cantidad_inicial: '', productos: [], foto_url: null }
  prepararForm()
}
function abrirEditar(p) {
  editando.value = p
  form.value = {
    nombre: p.nombre, etapa: p.etapa || '', medida: p.medida || '', notas: p.notas || '',
    stock_minimo: p.stock_minimo || '', productos: [...p.productos], foto_url: p.foto_url,
  }
  prepararForm()
}
function prepararForm() {
  fotoArchivo.value = null
  fotoVista.value   = form.value.foto_url ? cloudinaryOpt(form.value.foto_url, 320) : null
  errorForm.value   = ''
  buscaProd.value   = ''
  resultadosProd.value = []
  formAbierto.value = true
}

async function tomarFoto(ev) {
  const archivo = ev.target.files?.[0]
  ev.target.value = ''
  if (!archivo) return
  fotoArchivo.value = await comprimirAlTomar(archivo)
  fotoVista.value   = URL.createObjectURL(fotoArchivo.value)
}
function quitarFoto() {
  fotoArchivo.value = null
  fotoVista.value   = null
  form.value.foto_url = null
}

// Productos para los que sirve (varios, o ninguno)
const buscaProd      = ref('')
const resultadosProd = ref([])
const buscandoProd   = ref(false)
let esperaProd = null
watch(buscaProd, (t) => {
  clearTimeout(esperaProd)
  if (!t.trim()) { resultadosProd.value = []; return }
  esperaProd = setTimeout(async () => {
    buscandoProd.value = true
    try {
      const { data } = await buscarProductos(t.trim())
      const ya = new Set(form.value.productos.map(x => x.id))
      resultadosProd.value = (Array.isArray(data) ? data : data.data || []).filter(x => !ya.has(x.id)).slice(0, 8)
    } catch { resultadosProd.value = [] } finally { buscandoProd.value = false }
  }, 300)
})
function agregarProducto(p) {
  form.value.productos.push({ id: p.id, nombre: p.nombre, foto_url: p.foto_url })
  buscaProd.value = ''
  resultadosProd.value = []
}
function quitarProducto(id) {
  form.value.productos = form.value.productos.filter(x => x.id !== id)
}

async function guardarForm() {
  const f = form.value
  if (!f.nombre.trim()) { errorForm.value = 'Ponle un nombre.'; return }
  guardando.value = true
  errorForm.value = ''
  try {
    let fotoUrl = f.foto_url
    if (fotoArchivo.value) {
      const fd = new FormData()
      fd.append('foto', fotoArchivo.value, 'foto.jpg')
      fd.append('folder', 'produccion')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      fotoUrl = up.url
    }
    const datos = {
      nombre: f.nombre.trim(),
      etapa: f.etapa || null,
      medida: f.medida.trim() || null,
      notas: f.notas.trim() || null,
      stock_minimo: Number(f.stock_minimo) || 0,
      producto_ids: f.productos.map(x => x.id),
      foto_url: fotoUrl || null,
    }
    if (editando.value) {
      await editarPrefabricado(editando.value.id, datos)
      toast.success('Prefabricado actualizado.')
    } else {
      await crearPrefabricado({ ...datos, cantidad_inicial: Number(f.cantidad_inicial) || 0 })
      toast.success('Prefabricado creado.')
    }
    formAbierto.value = false
    cargar()
  } catch (e) {
    errorForm.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    guardando.value = false
  }
}

async function cambiarArchivo(p) {
  if (p.activo) {
    const ok = await confirmar(`¿Archivar "${p.nombre}"? Deja de salir en la lista; el historial se guarda y se puede volver a activar.`, { boton: 'Archivar', tono: 'normal' })
    if (!ok) return
  }
  try {
    await activarPrefabricado(p.id, !p.activo)
    toast.success(p.activo ? 'Archivado.' : 'Activo otra vez.')
    formAbierto.value = false
    cargar()
  } catch (e) {
    toast.error(primerError(e) || 'No se pudo cambiar.')
  }
}

// ── Entrada / salida / conteo ──────────────────────────────────────────
const movAbierto = ref(false)
const movItem    = ref(null)
const movTipo    = ref('entrada')
const movCant    = ref(1)
const movMotivo  = ref('')
const movGuardando = ref(false)
const movError   = ref('')

const TIPOS_MOV = [
  { valor: 'entrada', label: 'Entrada', ayuda: 'Llegaron piezas (hechas por fuera del sistema).' },
  { valor: 'salida',  label: 'Salida',  ayuda: 'Se usaron, se dañaron o salieron por otra razón.' },
  { valor: 'ajuste',  label: 'Contar',  ayuda: 'Escribe cuántas hay de verdad; el sistema anota la diferencia.' },
]

function abrirMov(p, tipo) {
  movItem.value = p
  movTipo.value = tipo
  movCant.value = tipo === 'ajuste' ? p.cantidad : 1
  movMotivo.value = ''
  movError.value = ''
  movAbierto.value = true
}

const movResultado = computed(() => {
  const c = Number(movCant.value) || 0
  const hay = movItem.value?.cantidad ?? 0
  return movTipo.value === 'entrada' ? hay + c : movTipo.value === 'salida' ? hay - c : c
})

async function guardarMov() {
  const c = Number(movCant.value)
  if (!Number.isInteger(c) || c < 0 || (movTipo.value !== 'ajuste' && c === 0)) { movError.value = 'Escribe una cantidad válida.'; return }
  if (movTipo.value !== 'entrada' && !movMotivo.value.trim()) { movError.value = 'Escribe el motivo.'; return }
  if (movResultado.value < 0) { movError.value = `Solo hay ${movItem.value.cantidad}.`; return }
  movGuardando.value = true
  movError.value = ''
  try {
    await moverPrefabricado(movItem.value.id, { tipo: movTipo.value, cantidad: c, motivo: movMotivo.value.trim() || null })
    toast.success('Listo.')
    movAbierto.value = false
    cargar()
  } catch (e) {
    movError.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    movGuardando.value = false
  }
}

// ── Historial ──────────────────────────────────────────────────────────
const histAbierto = ref(false)
const histItem    = ref(null)
const histMovs    = ref([])
const histCargando = ref(false)

async function abrirHistorial(p) {
  histItem.value = p
  histMovs.value = []
  histAbierto.value = true
  histCargando.value = true
  try {
    const { data } = await getMovimientosPrefabricado(p.id)
    histMovs.value = data
  } catch (e) {
    toast.error(primerError(e) || 'No se pudo cargar el historial.')
  } finally {
    histCargando.value = false
  }
}

const ETIQUETA_MOV = {
  entrada: { label: 'Entrada', cls: 'bg-green-100 text-green-700' },
  taller:  { label: 'Del taller', cls: 'bg-blue-100 text-blue-700' },
  salida:  { label: 'Salida', cls: 'bg-red-100 text-red-700' },
  ajuste:  { label: 'Conteo', cls: 'bg-amber-100 text-amber-700' },
  produccion: { label: 'A producción', cls: 'bg-purple-100 text-purple-700' },
  devuelto:   { label: 'Volvió', cls: 'bg-blue-100 text-blue-700' },
}
const fechaCorta = (iso) => iso
  ? new Date(iso).toLocaleString('es-CO', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'America/Bogota' })
  : ''

function primerError(e) {
  const d = e?.response?.data
  if (d?.errors) return Object.values(d.errors).flat()[0]
  return d?.message
}
</script>

<template>
  <div class="space-y-3">
    <div class="flex items-center gap-2 bg-purple-50 rounded-lg px-3 py-2">
      <CubeTransparentIcon class="w-4 h-4 text-purple-500 flex-shrink-0" />
      <p class="text-xs text-purple-700 font-medium">Piezas a medio hacer de la fábrica (esqueletos, asientos sin tapizar…). No se venden: solo se cuentan.</p>
    </div>

    <!-- Resumen -->
    <div class="bg-white rounded-xl shadow-sm px-4 py-3 flex items-center gap-4">
      <div class="flex-1">
        <p class="text-2xl font-bold text-gray-800 leading-none">{{ resumen.unidades }}</p>
        <p class="text-xs text-gray-500 mt-1">unidades en {{ resumen.piezas }} {{ resumen.piezas === 1 ? 'pieza' : 'piezas' }}</p>
      </div>
      <button v-if="resumen.bajo_minimo" type="button" @click="existencia = 'bajo_minimo'"
        class="rounded-full bg-amber-100 text-amber-700 text-xs font-semibold px-3 py-1">
        {{ resumen.bajo_minimo }} con pocas
      </button>
      <button type="button" @click="abrirAgregar"
        class="flex items-center gap-1 bg-blue-600 text-white rounded-lg px-3 py-2 text-xs font-semibold hover:bg-blue-700">
        <PlusIcon class="w-4 h-4" /> Agregar stock
      </button>
    </div>

    <!-- Buscador -->
    <div class="relative">
      <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400" />
      <input v-model="busqueda" placeholder="Buscar por nombre, medida o producto..."
        class="w-full rounded-lg border border-gray-300 pl-10 pr-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
    </div>

    <!-- Hasta qué paso llega -->
    <div v-if="etapas.length" class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide">
      <button type="button" @click="etapa = ''"
        :class="['shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          etapa === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400']">
        Todas las etapas
      </button>
      <button v-for="e in etapas" :key="e.clave" type="button" @click="etapa = e.clave"
        :class="['shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          etapa === e.clave ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400']">
        {{ e.nombre }}
      </button>
    </div>

    <div class="flex items-center gap-2 bg-gray-100 rounded-xl p-1">
      <button v-for="x in EXISTENCIAS" :key="x.valor" type="button" @click="existencia = x.valor"
        :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold transition-colors',
          existencia === x.valor ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
        {{ x.label }}
      </button>
    </div>

    <!-- Lista -->
    <div v-if="cargando && !lista.length" class="flex justify-center py-12"><IconoS class="w-8 h-8 text-purple-500" /></div>
    <EmptyState v-else-if="!lista.length"
      :message="archivados ? 'No hay prefabricados archivados.'
        : (busqueda || etapa || existencia) ? 'Ningún prefabricado coincide con el filtro.'
        : 'Todavía no hay prefabricados. Usa “Agregar stock”, escoge el producto del inventario y cuántos hay.'" />
    <ul v-else class="space-y-2" :class="{ 'opacity-60': cargando }">
      <li v-for="p in lista" :key="p.id" class="bg-white rounded-xl shadow-sm p-3">
        <div class="flex gap-3">
          <div class="w-16 h-16 rounded-lg bg-gray-100 overflow-hidden flex-shrink-0 flex items-center justify-center">
            <img v-if="fotoDe(p)" :src="cloudinaryOpt(fotoDe(p), 160)" :alt="p.nombre" class="w-full h-full object-cover" />
            <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
          </div>
          <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ p.nombre }}</p>
            <div class="flex flex-wrap gap-1 mt-1">
              <span v-if="p.etapa" class="rounded-full bg-purple-100 text-purple-700 text-xs font-semibold px-2 py-0.5">Hasta {{ nombreEtapa(p.etapa) }}</span>
              <span v-if="p.medida" class="rounded-full bg-gray-100 text-gray-600 text-xs font-semibold px-2 py-0.5">{{ p.medida }}</span>
              <span v-if="p.bajo_minimo" class="rounded-full bg-amber-100 text-amber-700 text-xs font-semibold px-2 py-0.5">Pocas (mín. {{ p.stock_minimo }})</span>
            </div>
            <p v-if="p.productos.length" class="text-xs text-gray-500 mt-1 line-clamp-2">
              Sirve para: {{ p.productos.map(x => x.nombre).join(', ') }}
            </p>
          </div>
          <div class="text-right flex-shrink-0">
            <p :class="['text-2xl font-bold leading-none', p.cantidad > 0 ? 'text-gray-800' : 'text-gray-300']">{{ p.cantidad }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ p.cantidad === 1 ? 'unidad' : 'unidades' }}</p>
          </div>
        </div>

        <div v-if="p.activo" class="flex gap-1.5 mt-3 flex-wrap">
          <button type="button" @click="abrirMov(p, 'entrada')"
            class="flex items-center gap-1 rounded-lg bg-green-50 text-green-700 px-2.5 py-1.5 text-xs font-semibold">
            <PlusIcon class="w-3.5 h-3.5" /> Entrada
          </button>
          <button type="button" @click="abrirMov(p, 'salida')" :disabled="p.cantidad === 0"
            class="flex items-center gap-1 rounded-lg bg-red-50 text-red-700 px-2.5 py-1.5 text-xs font-semibold disabled:opacity-40">
            <MinusIcon class="w-3.5 h-3.5" /> Salida
          </button>
          <button type="button" @click="abrirMov(p, 'ajuste')"
            class="rounded-lg bg-gray-100 text-gray-700 px-2.5 py-1.5 text-xs font-semibold">
            Contar
          </button>
          <button v-if="puedeMandar && p.productos.length" type="button" @click="mandarAProduccion(p)" :disabled="p.cantidad === 0"
            class="rounded-lg bg-purple-600 text-white px-2.5 py-1.5 text-xs font-semibold disabled:opacity-40">
            A producción
          </button>
          <div class="flex-1" />
          <button type="button" @click="abrirHistorial(p)" class="rounded-lg text-gray-500 px-2 py-1.5" aria-label="Historial">
            <ClockIcon class="w-4 h-4" />
          </button>
          <button type="button" @click="abrirEditar(p)" class="rounded-lg text-gray-500 px-2 py-1.5" aria-label="Editar">
            <PencilSquareIcon class="w-4 h-4" />
          </button>
        </div>
        <div v-else class="flex gap-2 mt-3">
          <button type="button" @click="abrirHistorial(p)" class="rounded-lg bg-gray-100 text-gray-700 px-2.5 py-1.5 text-xs font-semibold">Historial</button>
          <button type="button" @click="cambiarArchivo(p)" class="rounded-lg bg-blue-600 text-white px-2.5 py-1.5 text-xs font-semibold">Volver a activar</button>
        </div>
      </li>
    </ul>

    <div class="text-center pt-1">
      <button type="button" @click="archivados = !archivados" class="text-xs text-gray-500 underline">
        {{ archivados ? 'Volver a los activos' : 'Ver archivados' }}
      </button>
    </div>

    <!-- Hoja: agregar stock (del inventario) -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="agAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="agAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="agAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[90vh] flex flex-col">
            <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100">
              <h3 class="text-base font-bold text-gray-800">Agregar stock</h3>
              <button type="button" @click="agAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="flex-1 overflow-y-auto px-5 py-4 space-y-4">
              <!-- 1. Escoger el producto -->
              <template v-if="!agProducto">
                <div class="relative">
                  <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400" />
                  <input v-model="agBusca" placeholder="Buscar producto del inventario..." autofocus
                    class="w-full rounded-lg border border-gray-300 pl-10 pr-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                </div>
                <div v-if="agBuscando" class="flex justify-center py-2"><IconoS class="w-5 h-5 text-gray-400" /></div>
                <p v-else-if="agBusca.trim().length < 2" class="text-xs text-gray-500">
                  Escribe el nombre del producto (Silla Bali, Cama Milán…). Lo que tienes se guarda como prefabricado de ese producto.
                </p>
                <p v-else-if="!agResult.length" class="text-xs text-gray-500">No aparece en el inventario.</p>
                <ul v-if="agResult.length" class="divide-y divide-gray-100 rounded-xl border border-gray-200">
                  <li v-for="r in agResult" :key="r.id">
                    <button type="button" @click="agEscoger(r)" class="w-full min-w-0 flex items-center gap-3 px-3 py-2 text-left hover:bg-gray-50">
                      <img v-if="r.foto_url" :src="cloudinaryOpt(r.foto_url, 96)" data-sin-visor alt="" class="w-10 h-10 rounded-lg object-cover flex-shrink-0" />
                      <span v-else class="w-10 h-10 rounded-lg bg-gray-100 flex items-center justify-center flex-shrink-0"><PhotoIcon class="w-5 h-5 text-gray-300" /></span>
                      <span class="min-w-0">
                        <span class="block text-sm font-semibold text-gray-800 line-clamp-2">{{ r.nombre }}</span>
                        <span v-if="r.categoria" class="block text-xs text-gray-500">{{ r.categoria }}</span>
                      </span>
                    </button>
                  </li>
                </ul>
                <button type="button" @click="crearAMano" class="text-xs font-semibold text-purple-700 underline">
                  No está en el inventario: crearlo a mano
                </button>
              </template>

              <!-- 2. A cuál se le suma y cuántas -->
              <template v-else>
                <div class="flex items-center gap-3 rounded-xl bg-gray-50 px-3 py-2">
                  <img v-if="agProducto.foto_url" :src="cloudinaryOpt(agProducto.foto_url, 96)" data-sin-visor alt="" class="w-10 h-10 rounded-lg object-cover flex-shrink-0" />
                  <span v-else class="w-10 h-10 rounded-lg bg-gray-100 flex items-center justify-center flex-shrink-0"><PhotoIcon class="w-5 h-5 text-gray-300" /></span>
                  <p class="flex-1 min-w-0 text-sm font-semibold text-gray-800 line-clamp-2">{{ agProducto.nombre }}</p>
                  <button type="button" @click="agProducto = null" class="text-xs text-purple-700 underline">Cambiar</button>
                </div>

                <div v-if="agCargando" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-purple-500" /></div>
                <template v-else>
                  <fieldset v-if="agExistentes.length" class="min-w-0 space-y-2">
                    <legend class="text-sm font-medium text-gray-700 mb-1">¿A cuál se le suman?</legend>
                    <button v-for="x in agExistentes" :key="x.id" type="button" @click="agDestino = x.id"
                      :class="['w-full min-w-0 flex items-center gap-3 rounded-xl border-2 px-3 py-2 text-left',
                        agDestino === x.id ? 'border-purple-500 bg-purple-50' : 'border-gray-200 bg-white']">
                      <span class="flex-1 min-w-0">
                        <span class="block text-sm font-semibold text-gray-800 line-clamp-2">{{ x.nombre }}</span>
                        <span class="mt-0.5 flex flex-wrap gap-1">
                          <span v-if="x.etapa" class="rounded-full bg-purple-100 text-purple-700 text-xs font-semibold px-2 py-0.5">Hasta {{ nombreEtapa(x.etapa) }}</span>
                          <span v-if="x.medida" class="rounded-full bg-gray-100 text-gray-600 text-xs font-semibold px-2 py-0.5">{{ x.medida }}</span>
                        </span>
                      </span>
                      <span class="text-sm font-bold text-gray-800 flex-shrink-0">{{ x.cantidad }}</span>
                    </button>
                    <button type="button" @click="agDestino = 'nuevo'"
                      :class="['w-full rounded-xl border-2 border-dashed px-3 py-2 text-left text-sm font-semibold',
                        agDestino === 'nuevo' ? 'border-purple-500 bg-purple-50 text-purple-700' : 'border-gray-300 text-gray-600']">
                      Otro (de otra etapa o medida)
                    </button>
                  </fieldset>

                  <template v-if="agDestino === 'nuevo'">
                    <div>
                      <p class="text-sm font-medium text-gray-700 mb-1">Hasta qué paso del taller llega</p>
                      <div class="flex flex-wrap gap-1.5">
                        <button type="button" @click="agEtapa = ''"
                          :class="['px-3 py-1 rounded-full text-xs font-semibold border', agEtapa === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                          Sin decir
                        </button>
                        <button v-for="e in etapas" :key="e.clave" type="button" @click="agEtapa = e.clave"
                          :class="['px-3 py-1 rounded-full text-xs font-semibold border', agEtapa === e.clave ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                          {{ e.nombre }}
                        </button>
                      </div>
                    </div>
                    <div>
                      <p class="text-sm font-medium text-gray-700 mb-1">Medida (opcional)</p>
                      <div v-if="agMedidas.length" class="flex flex-wrap gap-1.5 mb-2">
                        <button v-for="m in agMedidas" :key="m" type="button" @click="agMedida = agMedida === m ? '' : m"
                          :class="['px-3 py-1 rounded-full text-xs font-semibold border', agMedida === m ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                          {{ m }}
                        </button>
                      </div>
                      <input v-model="agMedida" type="text" maxlength="50" placeholder="Ej: 1.40"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                    </div>
                  </template>

                  <div v-if="agDestino">
                    <label class="block text-sm font-medium text-gray-700 mb-1" for="ag-cant">Cuántas llegaron</label>
                    <input id="ag-cant" v-model.number="agCant" type="number" min="1" inputmode="numeric"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                  </div>
                </template>
              </template>
              <p v-if="agError" class="text-xs text-red-600">{{ agError }}</p>
            </div>

            <div v-if="agProducto" class="flex gap-3 px-5 py-4 border-t border-gray-100">
              <button type="button" @click="agAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarAgregar" :disabled="agGuardando || agCargando || !agDestino"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="agGuardando" class="w-4 h-4" />
                {{ agGuardando ? 'Guardando…' : 'Agregar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Mandar a producción: "Producir" con el producto y el prefabricado ya puestos -->
    <ProducirModal
      :show="producirAbierto"
      :inicial="producirInicial"
      @close="producirAbierto = false"
      @creada="cargar"
    />

    <!-- Hoja: crear / editar -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="formAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="formAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="formAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[90vh] flex flex-col">
            <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100">
              <h3 class="text-base font-bold text-gray-800">{{ editando ? 'Editar prefabricado' : 'Nuevo prefabricado' }}</h3>
              <button type="button" @click="formAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Nombre <span class="text-red-500">*</span></label>
                <input v-model="form.nombre" type="text" maxlength="150" placeholder="Ej: Esqueleto silla Bali"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>

              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Foto</label>
                <div class="flex items-center gap-3">
                  <div class="w-20 h-20 rounded-lg bg-gray-100 overflow-hidden flex items-center justify-center flex-shrink-0">
                    <img v-if="fotoVista" :src="fotoVista" alt="" class="w-full h-full object-cover" />
                    <PhotoIcon v-else class="w-7 h-7 text-gray-300" />
                  </div>
                  <div class="flex flex-col gap-1.5">
                    <label class="rounded-lg bg-gray-100 text-gray-700 px-3 py-1.5 text-xs font-semibold text-center">
                      {{ fotoVista ? 'Cambiar' : 'Tomar o subir' }}
                      <input type="file" accept="image/*" class="hidden" @change="tomarFoto" />
                    </label>
                    <button v-if="fotoVista" type="button" @click="quitarFoto" class="text-xs text-red-600">Quitar foto</button>
                  </div>
                </div>
                <p class="text-xs text-gray-400 mt-1">Sin foto, se ve la del primer producto para el que sirve.</p>
              </div>

              <div>
                <p class="block text-sm font-medium text-gray-700 mb-1">Hasta qué paso del taller llega</p>
                <div class="flex flex-wrap gap-1.5">
                  <button type="button" @click="form.etapa = ''"
                    :class="['rounded-full px-3 py-1 text-xs font-semibold border', form.etapa === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                    Sin decir
                  </button>
                  <button v-for="e in etapas" :key="e.clave" type="button" @click="form.etapa = e.clave"
                    :class="['rounded-full px-3 py-1 text-xs font-semibold border', form.etapa === e.clave ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                    {{ e.nombre }}
                  </button>
                </div>
                <p class="text-xs text-gray-400 mt-1">Ayuda a saber qué pasos le faltan al mandarlo a producción.</p>
              </div>

              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Medida (opcional)</label>
                <input v-model="form.medida" type="text" maxlength="50" placeholder="Ej: 1.40, 3 puestos"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>

              <fieldset class="min-w-0">
                <legend class="block text-sm font-medium text-gray-700 mb-1">Sirve para (opcional, uno o varios)</legend>
                <div v-if="form.productos.length" class="flex flex-wrap gap-1.5 mb-2">
                  <span v-for="x in form.productos" :key="x.id" class="flex items-center gap-1 rounded-full bg-blue-100 text-blue-700 text-xs font-semibold pl-2.5 pr-1 py-0.5 max-w-full">
                    <span class="truncate">{{ x.nombre }}</span>
                    <button type="button" @click="quitarProducto(x.id)" :aria-label="`Quitar ${x.nombre}`"><XMarkIcon class="w-3.5 h-3.5" /></button>
                  </span>
                </div>
                <div class="relative">
                  <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
                  <input v-model="buscaProd" type="text" placeholder="Buscar producto del inventario..."
                    class="w-full rounded-lg border border-gray-300 pl-9 pr-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                </div>
                <div v-if="buscandoProd" class="flex justify-center py-2"><IconoS class="w-4 h-4 text-gray-400" /></div>
                <ul v-else-if="resultadosProd.length" class="mt-1 border border-gray-200 rounded-lg divide-y divide-gray-100">
                  <li v-for="r in resultadosProd" :key="r.id">
                    <button type="button" @click="agregarProducto(r)" class="w-full text-left px-3 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2">
                      <PlusIcon class="w-4 h-4 text-blue-600 flex-shrink-0" />
                      <span class="truncate">{{ r.nombre }}</span>
                      <span v-if="r.categoria" class="text-xs text-gray-400 flex-shrink-0">{{ r.categoria }}</span>
                    </button>
                  </li>
                </ul>
              </fieldset>

              <div class="grid grid-cols-2 gap-3">
                <div v-if="!editando">
                  <label class="block text-sm font-medium text-gray-700 mb-1">Cuántas hay hoy</label>
                  <input v-model="form.cantidad_inicial" type="number" min="0" inputmode="numeric" placeholder="0"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                </div>
                <div>
                  <label class="block text-sm font-medium text-gray-700 mb-1">Avisar si hay menos de</label>
                  <input v-model="form.stock_minimo" type="number" min="0" inputmode="numeric" placeholder="Sin mínimo"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                </div>
              </div>

              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Notas (opcional)</label>
                <textarea v-model="form.notas" rows="2" maxlength="1000"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>

              <p v-if="errorForm" class="text-xs text-red-600">{{ errorForm }}</p>
              <button v-if="editando" type="button" @click="cambiarArchivo(editando)" class="text-xs text-gray-500 underline">
                Archivar este prefabricado
              </button>
            </div>

            <div class="px-5 py-4 border-t border-gray-100 flex gap-3">
              <button type="button" @click="formAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarForm" :disabled="guardando"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="guardando" class="w-4 h-4" />
                {{ guardando ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: entrada / salida / contar -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="movAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="movAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="movAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Mover unidades</h3>
                <p class="text-xs text-gray-500 mt-0.5 truncate">{{ movItem?.nombre }} · hay {{ movItem?.cantidad }}</p>
              </div>
              <button type="button" @click="movAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="flex bg-gray-100 rounded-xl p-1">
              <button v-for="t in TIPOS_MOV" :key="t.valor" type="button"
                @click="movTipo = t.valor; movCant = t.valor === 'ajuste' ? movItem.cantidad : 1"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold', movTipo === t.valor ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                {{ t.label }}
              </button>
            </div>
            <p class="text-xs text-gray-500">{{ TIPOS_MOV.find(t => t.valor === movTipo)?.ayuda }}</p>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">{{ movTipo === 'ajuste' ? 'Cuántas hay' : 'Cantidad' }}</label>
              <input v-model.number="movCant" type="number" min="0" inputmode="numeric"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              <p class="text-xs mt-1" :class="movResultado < 0 ? 'text-red-600' : 'text-gray-500'">Quedan {{ movResultado }}</p>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Motivo{{ movTipo === 'entrada' ? ' (opcional)' : '' }}</label>
              <input v-model="movMotivo" type="text" maxlength="200"
                :placeholder="movTipo === 'salida' ? 'Ej: Se mandó a tapizar, se dañó' : movTipo === 'ajuste' ? 'Ej: Conteo del sábado' : 'Ej: Las hizo Jorge por fuera'"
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

    <!-- Hoja: historial -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="histAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="histAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="histAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[80vh] flex flex-col">
            <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-3 border-b border-gray-100">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Historial</h3>
                <p class="text-xs text-gray-500 mt-0.5 truncate">{{ histItem?.nombre }}</p>
              </div>
              <button type="button" @click="histAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <div class="overflow-y-auto flex-1 px-5 py-3">
              <div v-if="histCargando" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-purple-500" /></div>
              <p v-else-if="!histMovs.length" class="text-sm text-gray-400 text-center py-8">Sin movimientos</p>
              <ul v-else class="divide-y divide-gray-100">
                <li v-for="m in histMovs" :key="m.id" class="flex items-start gap-3 py-2.5">
                  <span :class="['mt-0.5 text-xs font-semibold px-2 py-0.5 rounded-full shrink-0', (ETIQUETA_MOV[m.tipo] || ETIQUETA_MOV.ajuste).cls]">
                    {{ (ETIQUETA_MOV[m.tipo] || { label: m.tipo }).label }}
                  </span>
                  <div class="flex-1 min-w-0">
                    <p class="text-sm font-medium text-gray-800">
                      {{ m.cantidad > 0 ? '+' : '' }}{{ m.cantidad }} · quedaron {{ m.saldo }}
                    </p>
                    <p v-if="m.motivo" class="text-xs text-gray-500">{{ m.motivo }}</p>
                    <p class="text-xs text-gray-400">{{ fechaCorta(m.fecha) }}<span v-if="m.usuario"> · {{ m.usuario }}</span></p>
                  </div>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
