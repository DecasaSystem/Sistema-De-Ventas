<script setup>
import { coincide } from '@/utils/nombresBuscador'
import Buscador from '@/components/common/Buscador.vue'
import AvisoFiltrosBusqueda from '@/components/common/AvisoFiltrosBusqueda.vue'
import { useListaAmpliada } from '@/composables/useBusquedaAmpliada'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, onMounted, watch } from 'vue'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import InputPesos from '@/components/common/InputPesos.vue'
import PickerMaterial from '@/components/costos/PickerMaterial.vue'
import { comprimirImagen } from '@/utils/comprimirImagen'
import { confirmar } from '@/composables/useConfirmar'
import { getCompras, crearCompra, marcarComprado, eliminarCompra, getOrdenesCompra, getAjustesCompras, guardarAjustesCompras } from '@/api/compras'
import { useRoute } from 'vue-router'
import NuevaOrdenCompra from '@/components/compras/NuevaOrdenCompra.vue'
import SugeridoComprar from '@/components/compras/SugeridoComprar.vue'
import OrdenCompraDetalle from '@/components/compras/OrdenCompraDetalle.vue'
import EvaluacionProveedores from '@/components/compras/EvaluacionProveedores.vue'
import { ESTADOS_OC, fechaCorta } from '@/components/compras/comprasUtil'
import {
  ShoppingCartIcon, PlusIcon, XMarkIcon, TrashIcon, CheckCircleIcon,
  CameraIcon, UserIcon, CalendarIcon, ClipboardDocumentListIcon,
  ChartBarIcon, Cog6ToothIcon, ExclamationTriangleIcon,
} from '@heroicons/vue/24/outline'

const route  = useRoute()
const auth   = useAuthStore()
const toast  = useToast()

const tab = ref('pendientes')

// Una sola caja, compartida entre las dos pestañas: busca por lo que hay que
// comprar (item) y por las notas, que es donde suele quedar el detalle
// ("para la lijadora", "el de la esquina") que no cabe en el nombre corto.
const busqueda = ref('')
function coincideBusqueda(c) {
  return coincide(busqueda.value, c.item, c.notas)
}

function formatoPesos(n) {
  return '$' + Math.round(n ?? 0).toLocaleString('es-CO')
}
function formatoFecha(fecha) {
  if (!fecha) return ''
  return new Date(fecha + 'T00:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })
}
function formatoFechaHora(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString('es-CO', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' })
}
function hoyISO() {
  return fechaISO(new Date())
}
// Fecha local en Y-M-D, sin pasar por toISOString(): eso convierte a UTC y
// en Colombia (UTC-5) puede correr la fecha un día si se usa cerca de la
// medianoche.
function fechaISO(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

// ── Filtro de fechas (solo Historial: es donde vive fecha_compra) ─────────
const PRESETS_FECHA = [
  { label: 'Todo',      value: 'todo' },
  { label: 'Hoy',       value: 'hoy' },
  { label: 'Semana',    value: 'semana' },
  { label: 'Mes',       value: 'mes' },
  { label: 'Mes ant.',  value: 'mes_anterior' },
  { label: 'Año',       value: 'anio' },
]
const filtroFecha  = ref('todo')
const modoCustom   = ref(false)
const desdeCustom  = ref('')
const hastaCustom  = ref('')
useFiltrosRecordados('compras', { tab, busqueda, filtroFecha, modoCustom, desdeCustom, hastaCustom })

function elegirPreset(v) {
  filtroFecha.value = v
  modoCustom.value = false
}

// { desde, hasta } en 'YYYY-MM-DD', o null si no hay que filtrar por fecha.
// Comparar como texto es seguro porque fecha_compra ya viene en ese mismo
// formato: ISO ordena igual como string que como fecha.
const rangoFecha = computed(() => {
  if (modoCustom.value) {
    if (!desdeCustom.value || !hastaCustom.value) return null
    return { desde: desdeCustom.value, hasta: hastaCustom.value }
  }
  if (filtroFecha.value === 'todo') return null

  const hoy = new Date()
  if (filtroFecha.value === 'hoy') {
    const h = hoyISO()
    return { desde: h, hasta: h }
  }
  if (filtroFecha.value === 'semana') {
    // Semana de lunes a hoy. getDay(): 0=domingo, 1=lunes...
    const diasDesdeLunes = (hoy.getDay() + 6) % 7
    const inicio = new Date(hoy)
    inicio.setDate(hoy.getDate() - diasDesdeLunes)
    return { desde: fechaISO(inicio), hasta: hoyISO() }
  }
  if (filtroFecha.value === 'mes') {
    return { desde: fechaISO(new Date(hoy.getFullYear(), hoy.getMonth(), 1)), hasta: hoyISO() }
  }
  if (filtroFecha.value === 'mes_anterior') {
    return {
      desde: fechaISO(new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1)),
      hasta: fechaISO(new Date(hoy.getFullYear(), hoy.getMonth(), 0)), // día 0 = último del mes anterior
    }
  }
  if (filtroFecha.value === 'anio') {
    return { desde: fechaISO(new Date(hoy.getFullYear(), 0, 1)), hasta: hoyISO() }
  }
  return null
})

function coincideFecha(c) {
  if (!rangoFecha.value) return true
  const f = c.fecha_compra
  if (!f) return false
  return f >= rangoFecha.value.desde && f <= rangoFecha.value.hasta
}

// ── Pendientes ────────────────────────────────────────────────────────────
const pendientes       = ref([])
const cargandoPend     = ref(true)

async function cargarPendientes() {
  cargandoPend.value = true
  try {
    const { data } = await getCompras('pendiente')
    pendientes.value = data
  } catch {
    toast.error('No se pudo cargar la lista de pendientes')
  } finally {
    cargandoPend.value = false
  }
}
onMounted(cargarPendientes)

// ── Ciclo de compras: órdenes de compra (2026-12-22) ─────────────────────
// La lista de "Por comprar" es la solicitud: se escogen varias y se pasan a una orden de compra
// al proveedor. Lo pequeño de contado se sigue marcando "Ya lo compré" como siempre.
const ajustes        = ref({ tope_aprobacion: 2000000, puede_aprobar: false, precio_en_recetas: false })
const ordenes        = ref([])
const filtroOrdenes  = ref('abiertas')
const cargandoOrd    = ref(false)
const seleccion      = ref(new Set())
const nuevaOC        = ref(null)      // { solicitudes } cuando la hoja está abierta
const ocAbierta      = ref(null)      // id
const verEvaluacion  = ref(false)
const editarTope     = ref(false)
const topeNuevo      = ref(0)

async function cargarOrdenes() {
  cargandoOrd.value = true
  try {
    ordenes.value = (await getOrdenesCompra(filtroOrdenes.value)).data
  } catch {
    toast.error('No se pudieron cargar las órdenes de compra')
  } finally {
    cargandoOrd.value = false
  }
}
watch([tab, filtroOrdenes], ([t]) => { if (t === 'ordenes') cargarOrdenes() }, { immediate: true })
onMounted(async () => {
  getAjustesCompras().then(({ data }) => { ajustes.value = data }).catch(() => { /* sin ajustes: valores de fábrica */ })
  // Para el número de "por aprobar" en la pestaña aunque se abra en otra.
  if (tab.value !== 'ordenes') cargarOrdenes()
  // Un aviso de "OC-12 espera aprobación" abre la orden.
  if (route.query.oc) { tab.value = 'ordenes'; ocAbierta.value = Number(route.query.oc) }
})

const porAprobar = computed(() => ordenes.value.filter(o => o.estado === 'por_aprobar').length)

function alternar(c) {
  const s = new Set(seleccion.value)
  s.has(c.id) ? s.delete(c.id) : s.add(c.id)
  seleccion.value = s
}
function pasarAOrden() {
  nuevaOC.value = { solicitudes: pendientes.value.filter(c => seleccion.value.has(c.id)) }
}
// Lo sugerido para comprar (Fase 2 paso 4): los materiales marcados arrancan la orden.
const refSugerido = ref(null)
function pasarSugeridos(lista) {
  nuevaOC.value = { solicitudes: [], sugeridos: lista }
}
function ocCreada(oc) {
  nuevaOC.value = null
  seleccion.value = new Set()
  cargarPendientes()
  refSugerido.value?.cargar()
  tab.value = 'ordenes'
  filtroOrdenes.value = 'abiertas'
  cargarOrdenes()
  ocAbierta.value = oc.id
}
function ocCambio() {
  cargarOrdenes()
  cargarPendientes()
  if (historialCargado) cargarHistorial()
}

async function guardarTope() {
  try {
    ajustes.value = (await guardarAjustesCompras({ tope_aprobacion: Number(topeNuevo.value) || 0 })).data
    editarTope.value = false
    toast.success('Tope de aprobación guardado')
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  }
}

// ── Historial ─────────────────────────────────────────────────────────────
const historial         = ref([])
const cargandoHistorial = ref(false)
let historialCargado    = false

async function cargarHistorial() {
  cargandoHistorial.value = true
  try {
    const { data } = await getCompras('comprado')
    historial.value = data
  } catch {
    toast.error('No se pudo cargar el historial')
  } finally {
    cargandoHistorial.value = false
  }
}

// Inmediato: si se vuelve con Historial recordado, hay que cargarlo ya.
watch(tab, (t) => {
  if (t === 'historial' && !historialCargado) {
    historialCargado = true
    cargarHistorial()
  }
}, { immediate: true })

// Cada pestaña recomienda lo suyo: antes salía algo del historial estando en
// "Por comprar" y al escogerlo no aparecía nada (2026-12-30).
const nombres = computed(() => (tab.value === 'historial' ? historial.value : pendientes.value).map(c => c.item))
const pendientesFiltrados = computed(() => pendientes.value.filter(coincideBusqueda))

const filtrosPuestos = computed(() => {
  if (!rangoFecha.value) return []
  if (!modoCustom.value) return [PRESETS_FECHA.find(p => p.value === filtroFecha.value)?.label ?? 'Esas fechas']
  return [`${formatoFecha(rangoFecha.value.desde)} a ${formatoFecha(rangoFecha.value.hasta)}`]
})
const historialBuscado = computed(() => historial.value.filter(coincideBusqueda))
const { ampliada, lista: historialFiltrado } = useListaAmpliada(
  busqueda, filtrosPuestos, computed(() => historialBuscado.value.filter(coincideFecha)), historialBuscado)

// Sobre lo filtrado, no sobre todo el historial: si se busca "taladro" o se
// mira solo el mes pasado, el total que se ve es lo gastado en eso, que es
// justo lo que se quiere saber al filtrar.
const totalGastadoHistorial = computed(() =>
  historialFiltrado.value.reduce((s, c) => s + (Number(c.precio) || 0), 0)
)

// ── Pedir algo nuevo ──────────────────────────────────────────────────────
const mostrarFormPedido = ref(false)
const formPedido = ref({ item: '', cantidad: '', notas: '' })
const guardandoPedido = ref(false)

function abrirNuevoPedido() {
  formPedido.value = { item: '', cantidad: '', notas: '' }
  mostrarFormPedido.value = true
}

async function guardarPedido() {
  if (!formPedido.value.item.trim()) {
    toast.error('Escribe qué hace falta comprar')
    return
  }
  guardandoPedido.value = true
  try {
    await crearCompra({
      item: formPedido.value.item.trim(),
      cantidad: formPedido.value.cantidad.trim() || null,
      notas: formPedido.value.notas.trim() || null,
    })
    toast.success('Pedido agregado a la lista')
    mostrarFormPedido.value = false
    await cargarPendientes()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo agregar')
  } finally {
    guardandoPedido.value = false
  }
}

async function borrarPendiente(c) {
  if (!await confirmar(`¿Quitar "${c.item}" de la lista? Ya no se va a comprar.`, { boton: 'Quitar', tono: 'peligro' })) return
  try {
    await eliminarCompra(c.id)
    toast.success('Quitado de la lista')
    await cargarPendientes()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo quitar')
  }
}

// ── Marcar como comprado ─────────────────────────────────────────────────
const mostrarFormComprado = ref(false)
const compraActual        = ref(null)
const formComprado = ref({ comprador_nombre: '', precio: 0, fecha_compra: '', factura_foto_url: '' })
// Si lo comprado es un material de Costos, la factura le pone el precio (mejora 5). Solo quien
// maneja Costos: cambiar un precio mueve todas las recetas que lo usan.
const puedeEnlazarMaterial = computed(() => auth.puedeCostos || auth.usuario?.rol === 'ebanista')
const material       = ref(null)   // { id, nombre, unidad, precio_unitario }
const cantidadMat    = ref('')
const actualizarPrec = ref(true)
const pickerMat      = ref(false)
const precioPorUnidad = computed(() => {
  const c = parseFloat(String(cantidadMat.value).replace(',', '.'))
  return material.value && c > 0 ? Math.round((Number(formComprado.value.precio) || 0) / c) : null
})
const guardandoComprado = ref(false)
const subiendoFactura    = ref(false)

function abrirMarcarComprado(c) {
  compraActual.value = c
  formComprado.value = {
    comprador_nombre: auth.usuario?.nombre ?? '',
    precio: 0,
    fecha_compra: hoyISO(),
    factura_foto_url: '',
  }
  material.value = null
  cantidadMat.value = ''
  actualizarPrec.value = true
  mostrarFormComprado.value = true
}

async function onFotoFactura(e) {
  const file = (e.target.files || [])[0]
  if (!file) return
  subiendoFactura.value = true
  try {
    const token = localStorage.getItem('token')
    const fd = new FormData()
    fd.append('foto', await comprimirImagen(file), 'factura.jpg')
    fd.append('folder', 'compras')
    const res = await fetch('/api/upload/foto', {
      method: 'POST', headers: { Authorization: `Bearer ${token}` }, body: fd,
    })
    const data = await res.json()
    if (data.url) {
      formComprado.value.factura_foto_url = data.url
    } else {
      toast.error('No se pudo subir la foto')
    }
  } catch {
    toast.error('No se pudo subir la foto')
  } finally {
    subiendoFactura.value = false
    e.target.value = ''
  }
}

async function guardarComprado() {
  if (!formComprado.value.comprador_nombre.trim()) {
    toast.error('Falta quién lo compró')
    return
  }
  if (!formComprado.value.precio || Number(formComprado.value.precio) <= 0) {
    toast.error('Falta cuánto costó')
    return
  }
  if (!formComprado.value.fecha_compra) {
    toast.error('Falta la fecha de compra')
    return
  }
  if (!formComprado.value.factura_foto_url) {
    toast.error('Falta la foto de la factura')
    return
  }
  if (material.value && !(parseFloat(String(cantidadMat.value).replace(',', '.')) > 0)) {
    toast.error(`Falta cuántas unidades de ${material.value.nombre} trae la factura`)
    return
  }
  guardandoComprado.value = true
  try {
    await marcarComprado(compraActual.value.id, {
      comprador_nombre: formComprado.value.comprador_nombre.trim(),
      precio: formComprado.value.precio,
      fecha_compra: formComprado.value.fecha_compra,
      factura_foto_url: formComprado.value.factura_foto_url,
      ...(material.value ? {
        material_id: material.value.id,
        cantidad_material: parseFloat(String(cantidadMat.value).replace(',', '.')),
        actualizar_precio: actualizarPrec.value,
      } : {}),
    })
    toast.success(material.value && actualizarPrec.value ? `Comprado · precio de ${material.value.nombre} actualizado en Costos` : 'Marcado como comprado')
    mostrarFormComprado.value = false
    await cargarPendientes()
    if (historialCargado) await cargarHistorial()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardandoComprado.value = false
  }
}
</script>

<template>
  <div :class="['pantalla px-4 py-4', seleccion.size ? 'pb-40' : 'pb-24']">
    <div class="flex items-center gap-3 mb-4">
      <BotonAtras />
      <h1 class="text-lg font-bold text-gray-800 flex items-center gap-2 flex-1">
        <ShoppingCartIcon class="w-5 h-5 text-blue-600" />
        Compras
      </h1>
    </div>

    <!-- Tabs -->
    <div class="flex gap-2 mb-4 bg-gray-100 rounded-xl p-1">
      <button
        @click="tab = 'pendientes'"
        :class="['flex-1 text-sm font-semibold rounded-lg py-2 transition-colors', tab === 'pendientes' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Por comprar
        <span v-if="pendientes.length" class="ml-1 text-xs bg-amber-500 text-white rounded-full px-1.5 py-0.5">{{ pendientes.length }}</span>
      </button>
      <button
        @click="tab = 'ordenes'"
        :class="['flex-1 text-sm font-semibold rounded-lg py-2 transition-colors', tab === 'ordenes' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Órdenes
        <span v-if="porAprobar" class="ml-1 text-xs bg-amber-500 text-white rounded-full px-1.5 py-0.5">{{ porAprobar }}</span>
      </button>
      <button
        @click="tab = 'historial'"
        :class="['flex-1 text-sm font-semibold rounded-lg py-2 transition-colors', tab === 'historial' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Historial
      </button>
    </div>

    <Buscador
      v-model="busqueda" class="mb-3"
      placeholder="Buscar por lo que hay que comprar o por notas..."
      v-if="tab !== 'ordenes'" :nombres="nombres" :sin-resultados="tab === 'historial' ? !cargandoHistorial && !historialFiltrado.length : !cargandoPend && !pendientesFiltrados.length"
    />

    <!-- ═══════════ PENDIENTES ═══════════ -->
    <template v-if="tab === 'pendientes'">
      <div class="flex items-center justify-between mb-3">
        <p class="text-xs text-gray-400">Lo que hace falta comprar. Marca varias para pedírselas a un proveedor.</p>
        <button
          @click="abrirNuevoPedido"
          class="flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold px-3 py-2 rounded-xl hover:bg-blue-700 transition-colors shadow-sm shrink-0"
        >
          <PlusIcon class="w-4 h-4" /> Necesito comprar algo
        </button>
      </div>

      <SugeridoComprar ref="refSugerido" @pasar="pasarSugeridos" />

      <div v-if="cargandoPend" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <div v-else-if="!pendientes.length" class="text-center py-12 px-6">
        <CheckCircleIcon class="w-10 h-10 text-green-400 mx-auto mb-3" />
        <p class="text-gray-500 text-sm font-medium">No hay nada pendiente por comprar.</p>
      </div>

      <div v-else-if="!pendientesFiltrados.length" class="text-center py-12 space-y-2">
        <p class="text-gray-500 text-sm">Nada pendiente coincide con "{{ busqueda }}".</p>
        <button type="button" @click="tab = 'historial'" class="text-sm font-semibold text-blue-600 hover:underline">Buscarlo en el historial</button>
      </div>

      <div v-else class="rejilla">
        <div v-for="c in pendientesFiltrados" :key="c.id"
          :class="['bg-white rounded-xl shadow-sm p-4', seleccion.has(c.id) ? 'ring-2 ring-blue-500' : '']">
          <div class="flex items-start justify-between gap-2">
            <input v-if="!c.orden_compra_id" type="checkbox" :checked="seleccion.has(c.id)" @change="alternar(c)"
              class="mt-0.5 w-5 h-5 rounded shrink-0" :aria-label="'Pasar ' + c.item + ' a una orden de compra'" />
            <div class="min-w-0 flex-1">
              <p class="font-semibold text-sm text-gray-800 truncate">
                {{ c.item }}
                <span v-if="c.cantidad" class="text-gray-400 font-normal">· {{ c.cantidad }}</span>
              </p>
              <p v-if="c.notas" class="text-xs text-gray-500 mt-0.5">{{ c.notas }}</p>
              <p class="text-[11px] text-gray-400 mt-1 flex items-center gap-1">
                <UserIcon class="w-3 h-3" /> Pidió {{ c.solicitado_por }} · {{ formatoFechaHora(c.solicitado_en) }}
              </p>
            </div>
            <button
              v-if="auth.isSupervisor && !c.orden_compra_id"
              @click="borrarPendiente(c)"
              class="p-1.5 text-gray-300 hover:text-red-600 transition-colors shrink-0"
              aria-label="Quitar"
            >
              <TrashIcon class="w-4 h-4" />
            </button>
          </div>
          <button v-if="c.orden_compra_id" @click="ocAbierta = c.orden_compra_id"
            class="w-full mt-3 bg-blue-50 text-blue-700 text-xs font-semibold rounded-lg px-3 py-2 flex items-center justify-center gap-1.5">
            <ClipboardDocumentListIcon class="w-4 h-4" /> En {{ c.orden_compra }} · {{ ESTADOS_OC[c.orden_compra_estado]?.texto ?? c.orden_compra_estado }}
          </button>
          <button v-else
            @click="abrirMarcarComprado(c)"
            class="w-full mt-3 bg-green-600 text-white text-xs font-semibold rounded-lg px-3 py-2 hover:bg-green-700 transition-colors flex items-center justify-center gap-1.5"
          >
            <CheckCircleIcon class="w-4 h-4" /> Ya lo compré
          </button>
        </div>
      </div>

      <div v-if="seleccion.size" class="fixed bottom-20 inset-x-0 z-40 px-4 flex justify-center pointer-events-none">
        <button @click="pasarAOrden"
          class="pointer-events-auto flex items-center gap-2 bg-blue-600 text-white text-sm font-semibold rounded-full px-5 py-3 shadow-lg">
          <ClipboardDocumentListIcon class="w-5 h-5" />
          Pasar {{ seleccion.size }} a orden de compra
        </button>
      </div>

      <!-- Nuevo pedido -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
        >
          <div v-if="mostrarFormPedido" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarFormPedido = false">
            <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md shadow-2xl">
              <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100">
                <div class="flex items-center gap-2.5">
                  <div class="w-9 h-9 rounded-xl bg-blue-50 flex items-center justify-center shrink-0">
                    <ShoppingCartIcon class="w-5 h-5 text-blue-600" />
                  </div>
                  <p class="font-semibold text-gray-800">Necesito comprar algo</p>
                </div>
                <button @click="mostrarFormPedido = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors">
                  <XMarkIcon class="w-5 h-5" />
                </button>
              </div>
              <div class="p-5 space-y-4">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Qué hace falta? *</label>
                  <input v-model="formPedido.item" placeholder="Taladros" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Cantidad</label>
                  <input v-model="formPedido.cantidad" placeholder="4" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Notas</label>
                  <textarea v-model="formPedido.notas" rows="2" placeholder="Para qué es, alguna preferencia..." class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 resize-none focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
              </div>
              <div class="flex gap-2.5 p-5 pt-2">
                <button @click="mostrarFormPedido = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
                <button
                  @click="guardarPedido" :disabled="guardandoPedido"
                  class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
                >
                  <IconoS v-if="guardandoPedido" class="w-3.5 h-3.5 text-white" />
                  {{ guardandoPedido ? 'Guardando...' : 'Agregar' }}
                </button>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </template>

    <!-- ═══════════ ÓRDENES DE COMPRA ═══════════ -->
    <template v-else-if="tab === 'ordenes'">
      <div class="flex items-center justify-between gap-2 mb-3">
        <div class="flex gap-1.5" role="radiogroup" aria-label="Qué órdenes ver">
          <button v-for="f in [{ v: 'abiertas', t: 'Abiertas' }, { v: 'cerradas', t: 'Cerradas' }]" :key="f.v" role="radio" :aria-checked="filtroOrdenes === f.v"
            @click="filtroOrdenes = f.v"
            :class="['rounded-full px-3 py-1 text-xs font-semibold', filtroOrdenes === f.v ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']">{{ f.t }}</button>
        </div>
        <button @click="nuevaOC = { solicitudes: [] }"
          class="flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold px-3 py-2 rounded-lg shadow-sm shrink-0">
          <PlusIcon class="w-4 h-4" /> Orden de compra
        </button>
      </div>
      <div class="flex items-center justify-between gap-3 mb-3">
        <button @click="verEvaluacion = true" class="flex items-center gap-1 text-xs font-semibold text-blue-600 whitespace-nowrap">
          <ChartBarIcon class="w-4 h-4" /> Proveedores
        </button>
        <button v-if="ajustes.puede_aprobar" @click="topeNuevo = ajustes.tope_aprobacion; editarTope = true"
          class="flex items-center gap-1 text-xs font-semibold text-gray-500 whitespace-nowrap" aria-label="Cambiar desde cuánto se aprueba una orden de compra">
          <Cog6ToothIcon class="w-4 h-4" /> Se aprueba desde {{ formatoPesos(ajustes.tope_aprobacion) }}
        </button>
      </div>

      <div v-if="cargandoOrd" class="flex justify-center py-12"><IconoS class="w-8 h-8 text-blue-500" /></div>
      <div v-else-if="!ordenes.length" class="text-center py-12 px-6">
        <ClipboardDocumentListIcon class="w-10 h-10 text-gray-300 mx-auto mb-3" />
        <p class="text-gray-500 text-sm font-medium">{{ filtroOrdenes === 'abiertas' ? 'No hay órdenes de compra esperando mercancía.' : 'Todavía no hay órdenes cerradas.' }}</p>
        <p v-if="filtroOrdenes === 'abiertas'" class="text-xs text-gray-400 mt-1">En "Por comprar" marca lo que vas a pedirle a un proveedor.</p>
      </div>
      <div v-else class="rejilla">
        <button v-for="o in ordenes" :key="o.id" @click="ocAbierta = o.id" class="w-full text-left bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <div class="flex items-center gap-1.5 flex-wrap">
                <span class="font-bold text-sm text-gray-900">{{ o.referencia }}</span>
                <span :class="['rounded-full px-2 py-0.5 text-xs font-semibold', ESTADOS_OC[o.estado]?.clase]">{{ ESTADOS_OC[o.estado]?.texto ?? o.estado }}</span>
                <span v-if="o.atrasada" class="rounded-full px-2 py-0.5 text-xs font-semibold bg-red-100 text-red-700">Atrasada</span>
              </div>
              <p class="text-sm text-gray-700 truncate mt-0.5">{{ o.proveedor }}</p>
              <p class="text-xs text-gray-500 truncate">{{ o.resumen_items.join(', ') }}<template v-if="o.renglones > 3"> y {{ o.renglones - 3 }} más</template></p>
            </div>
            <div class="text-right shrink-0">
              <p class="font-bold text-sm text-gray-900 tabular-nums">{{ formatoPesos(o.total) }}</p>
              <p v-if="o.saldo > 0" class="text-xs text-amber-700">debe {{ formatoPesos(o.saldo) }}</p>
            </div>
          </div>
          <div v-if="['aprobada', 'parcial'].includes(o.estado)" class="mt-2 flex items-center gap-2">
            <div class="flex-1 h-1.5 rounded-full bg-gray-100 overflow-hidden">
              <div class="h-full rounded-full bg-blue-500" :style="{ width: o.pct_recibido + '%' }" />
            </div>
            <span class="text-xs text-gray-500 shrink-0">
              {{ o.pct_recibido }} %<template v-if="o.fecha_entrega"> · <span :class="o.atrasada ? 'text-red-600 font-semibold' : ''">para el {{ fechaCorta(o.fecha_entrega) }}</span></template>
            </span>
          </div>
        </button>
      </div>
    </template>

    <!-- ═══════════ HISTORIAL ═══════════ -->
    <template v-else>
      <!-- Filtro de fechas -->
      <div class="space-y-2 mb-3">
        <div class="flex gap-1.5 flex-wrap">
          <button
            v-for="p in PRESETS_FECHA" :key="p.value"
            @click="elegirPreset(p.value)"
            :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
              !modoCustom && filtroFecha === p.value
                ? 'bg-blue-600 text-white border-blue-600'
                : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400']"
          >{{ p.label }}</button>
          <button
            @click="modoCustom = !modoCustom"
            :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
              modoCustom ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400']"
          >Rango de fechas</button>
        </div>
        <div v-if="modoCustom" class="flex gap-2 items-center">
          <input v-model="desdeCustom" type="date"
            class="flex-1 rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-blue-500" />
          <span class="text-gray-400 text-xs">→</span>
          <input v-model="hastaCustom" type="date"
            class="flex-1 rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-blue-500" />
        </div>
      </div>

      <AvisoFiltrosBusqueda
        class="mb-3" :busqueda="busqueda" :puestos="filtrosPuestos" :ampliada="ampliada" :hay="!cargandoHistorial && !!historialFiltrado.length"
        donde="todo el historial" @quitar="elegirPreset('todo')"
      />

      <div class="bg-white rounded-xl shadow-sm p-4 mb-3">
        <p class="text-xs text-gray-400">Total comprado</p>
        <p class="text-2xl font-bold text-gray-800">{{ formatoPesos(totalGastadoHistorial) }}</p>
      </div>

      <div v-if="cargandoHistorial" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <p v-else-if="!historial.length" class="text-center py-12 text-gray-400 text-sm">Todavía no hay compras registradas.</p>

      <p v-else-if="!historialFiltrado.length" class="text-center py-12 text-gray-400 text-sm">
        Nada coincide<span v-if="busqueda"> con "{{ busqueda }}"</span><span v-else-if="rangoFecha"> en ese rango de fechas</span>.
      </p>

      <div v-else class="rejilla">
        <div v-for="c in historialFiltrado" :key="c.id" class="bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="font-semibold text-sm text-gray-800 truncate">
                {{ c.item }}
                <span v-if="c.cantidad" class="text-gray-400 font-normal">· {{ c.cantidad }}</span>
              </p>
              <p class="text-xs text-gray-600 mt-0.5 flex items-center gap-1">
                <UserIcon class="w-3 h-3" /> Compró {{ c.comprador_nombre }}
              </p>
              <p class="text-[11px] text-gray-400 mt-0.5 flex items-center gap-1">
                <CalendarIcon class="w-3 h-3" /> {{ formatoFecha(c.fecha_compra) }}
                <span v-if="c.solicitado_por" class="text-gray-300">· pidió {{ c.solicitado_por }}</span>
              </p>
            </div>
            <div class="text-right shrink-0">
              <button v-if="c.orden_compra_id" @click="ocAbierta = c.orden_compra_id" class="text-xs font-semibold text-blue-600">Por {{ c.orden_compra }}</button>
              <p v-else class="font-bold text-sm text-gray-800">{{ formatoPesos(c.precio) }}</p>
              <a v-if="c.factura_foto_url" :href="c.factura_foto_url" target="_blank" class="text-[11px] text-blue-600 hover:text-blue-700 flex items-center gap-0.5 justify-end mt-1">
                <CameraIcon class="w-3 h-3" /> Factura
              </a>
              <p v-if="c.precio_material_actualizado" class="text-[11px] text-green-700 mt-0.5">Precio en Costos</p>
            </div>
          </div>
        </div>
      </div>
    </template>

    <!-- Marcar como comprado -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="mostrarFormComprado" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarFormComprado = false">
          <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
            <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
              <div class="flex items-center gap-2.5 min-w-0">
                <div class="w-9 h-9 rounded-xl bg-green-50 flex items-center justify-center shrink-0">
                  <CheckCircleIcon class="w-5 h-5 text-green-600" />
                </div>
                <p class="font-semibold text-gray-800 truncate">{{ compraActual?.item }}</p>
              </div>
              <button @click="mostrarFormComprado = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-4">
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Quién lo compró? *</label>
                <input v-model="formComprado.comprador_nombre" placeholder="Nombre de quien hizo la compra" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuánto costó? *</label>
                  <InputPesos v-model="formComprado.precio" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuándo? *</label>
                  <input v-model="formComprado.fecha_compra" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">Foto de la factura *</label>
                <label
                  class="flex items-center justify-center gap-2 w-full rounded-xl border-2 border-dashed border-gray-200 px-3.5 py-4 text-sm text-gray-500 cursor-pointer hover:border-blue-300 hover:bg-blue-50/30 transition-colors"
                  :class="formComprado.factura_foto_url ? 'border-green-300 bg-green-50/40' : ''"
                >
                  <input type="file" accept="image/*" capture="environment" class="hidden" @change="onFotoFactura" />
                  <span v-if="subiendoFactura" class="flex items-center gap-2">
                    <IconoS class="w-4 h-4 text-blue-500" /> Subiendo...
                  </span>
                  <span v-else-if="formComprado.factura_foto_url" class="flex items-center gap-2 text-green-700 font-medium">
                    <CheckCircleIcon class="w-4 h-4" /> Foto lista — toca para cambiarla
                  </span>
                  <span v-else class="flex items-center gap-2">
                    <CameraIcon class="w-4 h-4" /> Tomar o elegir foto
                  </span>
                </label>
                <img v-if="formComprado.factura_foto_url" :src="formComprado.factura_foto_url" class="mt-2 w-full max-h-40 object-contain rounded-lg border border-gray-100" />
              </div>

              <!-- Material de Costos (opcional): la factura le pone el precio -->
              <div v-if="puedeEnlazarMaterial" class="rounded-xl border border-gray-200 p-3 space-y-2">
                <div class="flex items-center justify-between gap-2">
                  <p class="text-xs font-semibold text-gray-500">¿Es un material de Costos? <span class="font-normal text-gray-400">(opcional)</span></p>
                  <button type="button" @click="pickerMat = true" class="text-xs font-semibold text-blue-600 hover:text-blue-800">{{ material ? 'Cambiar' : 'Escoger' }}</button>
                </div>
                <template v-if="material">
                  <p class="text-sm text-gray-800">{{ material.nombre }} <span class="text-xs text-gray-400">· hoy {{ formatoPesos(material.precio_unitario) }} por {{ material.unidad || 'und' }}</span></p>
                  <div class="flex items-center gap-2">
                    <input v-numero="'decimal'" v-model="cantidadMat" type="text" placeholder="Cantidad" aria-label="Cuántas unidades trae la factura"
                      class="w-24 rounded-lg border border-gray-200 px-3 py-2 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500" />
                    <span class="text-xs text-gray-500">{{ material.unidad || 'und' }} en la factura</span>
                  </div>
                  <label class="flex items-start gap-2 text-xs text-gray-600">
                    <input v-model="actualizarPrec" type="checkbox" class="mt-0.5 rounded" />
                    <span>Poner el precio nuevo en Costos<template v-if="precioPorUnidad">: <strong class="text-gray-800">{{ formatoPesos(precioPorUnidad) }}</strong> por {{ material.unidad || 'und' }}</template>. Se recalculan las recetas que lo usan.</span>
                  </label>
                  <button type="button" @click="material = null" class="text-xs text-gray-400 hover:text-red-600">Quitar material</button>
                </template>
              </div>
            </div>

            <div class="flex gap-2.5 p-5 pt-2">
              <button @click="mostrarFormComprado = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
              <button
                @click="guardarComprado" :disabled="guardandoComprado || subiendoFactura"
                class="flex-1 bg-green-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-green-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="guardandoComprado" class="w-3.5 h-3.5 text-white" />
                {{ guardandoComprado ? 'Guardando...' : 'Confirmar compra' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
    <NuevaOrdenCompra v-if="nuevaOC" :solicitudes="nuevaOC.solicitudes" :sugeridos="nuevaOC.sugeridos ?? []" @cerrar="nuevaOC = null" @creada="ocCreada" />
    <OrdenCompraDetalle v-if="ocAbierta" :key="ocAbierta" :id="ocAbierta" :puede-aprobar="ajustes.puede_aprobar"
      :puede-recetas="ajustes.precio_en_recetas" @cerrar="ocAbierta = null" @cambio="ocCambio" />
    <EvaluacionProveedores v-if="verEvaluacion" @cerrar="verEvaluacion = false" />
    <Teleport to="body">
      <div v-if="editarTope" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="editarTope = false">
        <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-4 space-y-3 shadow-xl">
          <div>
            <h3 class="font-bold text-gray-900">Aprobación de órdenes de compra</h3>
            <p class="text-xs text-gray-500">Una orden que pase de este total la aprueba un supervisor antes de mandarla al proveedor.</p>
          </div>
          <InputPesos v-model="topeNuevo" class="w-full rounded-lg border border-gray-200 px-3 py-2.5 text-sm text-right focus:outline-none focus:ring-2 focus:ring-blue-500" />
          <div class="flex gap-2">
            <button @click="editarTope = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5">Cancelar</button>
            <button @click="guardarTope" class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5">Guardar</button>
          </div>
        </div>
      </div>
    </Teleport>
    <PickerMaterial v-if="pickerMat" titulo="Material comprado" subtitulo="Del catálogo de Costos" :inicial="compraActual?.item ?? ''"
      @elegir="m => { material = m; pickerMat = false }" @cerrar="pickerMat = false" />
  </div>
</template>
