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
      <button type="button" @click="abrirNuevo"
        class="flex items-center gap-1 bg-blue-600 text-white rounded-lg px-3 py-2 text-xs font-semibold hover:bg-blue-700">
        <PlusIcon class="w-4 h-4" /> Nuevo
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
        : 'Todavía no hay prefabricados. Crea el primero con “Nuevo”: por ejemplo, Esqueleto silla Bali.'" />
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
