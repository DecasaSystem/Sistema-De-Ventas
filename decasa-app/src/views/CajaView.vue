<script setup>
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { ref, computed, reactive, onMounted, watch } from 'vue'
import api from '@/api'
import { getBalance, getMovimientos, registrarMovimiento, eliminarMovimiento } from '@/api/caja'
import { hoyBogota } from '@/utils/fechas'
import { useAuthStore } from '@/stores/auth'
import {
  BanknotesIcon,
  ArrowUpCircleIcon,
  ArrowDownCircleIcon,
  ShoppingCartIcon,
  PhotoIcon,
  XMarkIcon,
  TrashIcon,
  ChevronDownIcon,
  ArrowDownTrayIcon,
  ArrowUturnLeftIcon,
  PencilSquareIcon,
} from '@heroicons/vue/24/outline'
import { exportarExcel } from '@/utils/exportarExcel'
import InputPesos from '@/components/common/InputPesos.vue'
import SesionDeCaja from '@/components/caja/SesionDeCaja.vue'
import EfectivoDeEntregas from '@/components/caja/EfectivoDeEntregas.vue'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'

const auth = useAuthStore()
const toast = useToast()

// ── Selección (tienda o ebanista) ─────────────────────────────────────────────
const tiendas   = ref([])
const ebanistas = ref([])
const seleccion = ref('')  // 't:{id}' | 'e:{id}'

const viendo = computed(() => {
  if (seleccion.value.startsWith('e:')) return 'ebanista'
  return 'tienda'
})

function buildParams() {
  if (!auth.isSupervisor) return {}
  if (seleccion.value.startsWith('e:')) return { ebanista_id: seleccion.value.slice(2) }
  if (seleccion.value.startsWith('t:')) return { tienda_id:   seleccion.value.slice(2) }
  return {}
}

async function cargarTiendas() {
  if (!auth.isSupervisor) return
  const pidoVendedores = api.get('/usuarios', { params: { rol: 'vendedor' } })
  pidoVendedores.catch(() => {})   // si falla antes de esperarla, no es un error suelto
  const tRes = await api.get('/tiendas')
  // Ni la fábrica ni la sede de independientes son cajas de tienda: su plata
  // está en la caja personal de cada quien, que se lista aparte.
  tiendas.value = tRes.data.filter(t => !t.es_fabrica && !t.es_independientes)

  // Con la tienda escogida ya se puede cargar su caja (watch de `seleccion`): las
  // cajas propias son para la lista y no la hacen esperar.
  if (!seleccion.value && tiendas.value.length) seleccion.value = 't:' + tiendas.value[0].id

  const vendRes = await pidoVendedores
  // "Cajas propias": los vendedores independientes. Antes se sumaba además
  // a todo el que tuviera rol "ebanista", y eso metía en la lista a los seis
  // ebanistas de fábrica, que no venden ni manejan plata.
  ebanistas.value = (vendRes.data.data ?? []).filter(u => u.independiente && u.activo)

  if (!seleccion.value && ebanistas.value.length) seleccion.value = 'e:' + ebanistas.value[0].id
}

// ── Balance ───────────────────────────────────────────────────────────────────
const balance  = ref({ balance: 0, ingreso_ventas: 0, devoluciones: 0, ingreso_manual: 0, egresos: 0 })
const cargando = ref(true)

async function cargarBalance() {
  const { data } = await getBalance(buildParams())
  balance.value = data
}

// ── Movimientos ───────────────────────────────────────────────────────────────
const movimientos  = ref([])
const cargandoMovs = ref(false)
const mostrarTodos = ref(false)
const expandidos   = reactive({})

const movimientosMostrados = computed(() =>
  mostrarTodos.value ? movimientos.value : movimientos.value.slice(0, 20)
)

function toggleExpand(id) {
  expandidos[id] = !expandidos[id]
}

// Filtro de días (2026-12-22): sin días, los últimos 60; con días, todo lo de
// esos días (días de Colombia, los cuenta el servidor).
const filtroDesde = ref('')
const filtroHasta = ref('')
const hayFiltro   = computed(() => !!(filtroDesde.value || filtroHasta.value))
const filtroMal   = computed(() => !!(filtroDesde.value && filtroHasta.value && filtroHasta.value < filtroDesde.value))
function quitarFiltro() {
  filtroDesde.value = ''
  filtroHasta.value = ''
  cargarMovimientos()
}
function aplicarFiltro() {
  if (filtroMal.value) return
  mostrarTodos.value = false
  cargarMovimientos()
}

async function cargarMovimientos() {
  cargandoMovs.value = true
  try {
    const params = { ...buildParams() }
    if (filtroDesde.value) params.desde = filtroDesde.value
    if (filtroHasta.value) params.hasta = filtroHasta.value
    const { data } = await getMovimientos(params)
    movimientos.value = data
  } finally {
    cargandoMovs.value = false
  }
}

// Apertura y cierre del día (2026-12-22). La tarjeta trae lo suyo y se vuelve a
// montar con cada carga (está dentro del v-else de cargando): se pone al día sola.
const sesionRef   = ref(null)
const paramsCaja  = computed(() => buildParams())

async function cargarTodo() {
  cargando.value = true
  try {
    await Promise.all([cargarBalance(), cargarMovimientos()])
  } finally {
    cargando.value = false
  }
}

watch(seleccion, () => { if (auth.isSupervisor) cargarTodo() })

onMounted(async () => {
  await cargarTiendas()
  // Con una caja escogida ya la cargó el watch: aquí se cargaba dos veces.
  if (!auth.isSupervisor || !seleccion.value) await cargarTodo()
})

// ── Egreso modal ──────────────────────────────────────────────────────────────
const abrirEgreso = ref(false)
const guardandoE  = ref(false)
const subiendo    = ref(false)
const egresoForm  = ref({ concepto: '', monto: '', descripcion: '', comprobante_url: '' })

function resetEgreso() {
  egresoForm.value = { concepto: '', monto: '', descripcion: '', comprobante_url: '' }
}

async function onFotoChange(e) {
  const file = e.target.files[0]
  if (!file) return
  subiendo.value = true
  try {
    const fd = new FormData()
    fd.append('foto', file)
    fd.append('folder', 'comprobantes')
    // fetch en lugar de axios para que el browser ponga el Content-Type
    // correcto (multipart/form-data con boundary) sin interferencia del
    // Content-Type: application/json que tiene el instance de axios por defecto
    const token = localStorage.getItem('token')
    const res = await fetch('/api/upload/foto', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
      body: fd,
    })
    if (!res.ok) {
      const err = await res.json().catch(() => ({}))
      throw new Error(err.message ?? 'Error al subir foto')
    }
    const result = await res.json()
    egresoForm.value.comprobante_url = result.url
  } finally {
    subiendo.value = false
    e.target.value = ''
  }
}

function quitarFoto() {
  egresoForm.value.comprobante_url = ''
}

const puedeGuardarEgreso = computed(() =>
  egresoForm.value.concepto.trim() &&
  Number(egresoForm.value.monto) > 0 &&
  !subiendo.value
)

async function guardarEgreso() {
  if (!puedeGuardarEgreso.value) return
  guardandoE.value = true
  try {
    await registrarMovimiento({
      tipo:            'egreso',
      concepto:        egresoForm.value.concepto.trim(),
      monto:           Number(egresoForm.value.monto),
      descripcion:     egresoForm.value.descripcion.trim() || null,
      comprobante_url: egresoForm.value.comprobante_url || null,
      ...(auth.isSupervisor ? buildParams() : {}),
    })
    abrirEgreso.value = false
    resetEgreso()
    await cargarTodo()
  } finally {
    guardandoE.value = false
  }
}

// ── Ingreso manual modal ──────────────────────────────────────────────────────
const abrirIngreso = ref(false)
const guardandoI   = ref(false)
const ingresoForm  = ref({ concepto: '', monto: '', descripcion: '' })

function resetIngreso() {
  ingresoForm.value = { concepto: '', monto: '', descripcion: '' }
}

const puedeGuardarIngreso = computed(() =>
  ingresoForm.value.concepto.trim() && Number(ingresoForm.value.monto) > 0
)

async function guardarIngreso() {
  if (!puedeGuardarIngreso.value) return
  guardandoI.value = true
  try {
    await registrarMovimiento({
      tipo:        'ingreso_manual',
      concepto:    ingresoForm.value.concepto.trim(),
      monto:       Number(ingresoForm.value.monto),
      descripcion: ingresoForm.value.descripcion.trim() || null,
      ...(auth.isSupervisor ? buildParams() : {}),
    })
    abrirIngreso.value = false
    resetIngreso()
    await cargarTodo()
  } finally {
    guardandoI.value = false
  }
}

// ── Anular movimiento ─────────────────────────────────────────────────────────
// Ya no se borra: deja de sumar y queda tachado con quién, cuándo y por qué.
// Antes se borraba de verdad y la caja cambiaba sin dejar rastro.
const eliminando = ref(null)
const motivosAnular = reactive({})

async function eliminar(mov) {
  if (!mov.id.startsWith('mov_') || mov.anulado) return
  if (!await confirmar(`¿Anular "${mov.concepto}"? Deja de sumar en la caja y queda a la vista como anulado.`, { boton: 'Anular', tono: 'peligro' })) return
  eliminando.value = mov.id
  try {
    await eliminarMovimiento(mov.id.replace('mov_', ''), (motivosAnular[mov.id] || '').trim() || null)
    toast.success('Movimiento anulado')
    await cargarTodo()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo anular.')
  } finally {
    eliminando.value = null
  }
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function formatMonto(n) {
  // Redondeado: los montos llegan con centavos del backend y sin esto salían
  // como "1.234.567,5". Y con `undefined` imprimía "NaN".
  return Math.round(Number(n) || 0).toLocaleString('es-CO')
}

function formatFecha(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  const diffMin = Math.floor((Date.now() - d) / 60000)
  if (diffMin < 1)  return 'Ahora'
  if (diffMin < 60) return `Hace ${diffMin} min`
  const h = Math.floor(diffMin / 60)
  if (h < 24) return `Hace ${h} h`
  return d.toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })
}

function tipoLabel(tipo) {
  return {
    ingreso_venta: 'Venta', ingreso_manual: 'Ingreso', egreso: 'Egreso',
    devolucion: 'Devolución', correccion: 'Corrección',
  }[tipo] ?? tipo
}

function tipoBadgeClass(tipo) {
  return {
    ingreso_venta:  'bg-green-100 text-green-700',
    ingreso_manual: 'bg-blue-100 text-blue-700',
    egreso:         'bg-red-100 text-red-700',
    devolucion:     'bg-red-100 text-red-700',
    correccion:     'bg-amber-100 text-amber-800',
  }[tipo] ?? 'bg-gray-100 text-gray-600'
}

function tipoIcono(tipo) {
  return {
    ingreso_venta:  ShoppingCartIcon,
    ingreso_manual: ArrowUpCircleIcon,
    egreso:         ArrowDownCircleIcon,
    devolucion:     ArrowUturnLeftIcon,
    correccion:     PencilSquareIcon,
  }[tipo] ?? BanknotesIcon
}

// Cuánto movió la caja, con su signo. La devolución y el egreso restan; la
// corrección trae su propio signo (cuánto subió o bajó el saldo).
function efecto(mov) {
  const n = Number(mov.monto) || 0
  if (mov.tipo === 'egreso' || mov.tipo === 'devolucion') return -Math.abs(n)
  return n
}

function montoTexto(mov) {
  const n = efecto(mov)
  return (n < 0 ? '-' : '+') + '$' + formatMonto(Math.abs(n))
}

function montoClase(mov) {
  if (mov.anulado) return 'text-gray-400 line-through'
  if (mov.tipo === 'correccion') return 'text-amber-700'
  return efecto(mov) < 0 ? 'text-red-600' : 'text-green-600'
}

function iconoFondo(mov) {
  return {
    ingreso_venta: 'bg-green-100', ingreso_manual: 'bg-blue-100', egreso: 'bg-red-100',
    devolucion: 'bg-red-100', correccion: 'bg-amber-100',
  }[mov.tipo] ?? 'bg-gray-100'
}

function iconoColor(mov) {
  return {
    ingreso_venta: 'text-green-600', ingreso_manual: 'text-blue-600', egreso: 'text-red-600',
    devolucion: 'text-red-600', correccion: 'text-amber-700',
  }[mov.tipo] ?? 'text-gray-500'
}

function fechaCompleta(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString('es-CO', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
  })
}

function exportarExcelCaja() {
  const filas = movimientos.value.map(m => ({
    'Fecha':       fechaCompleta(m.fecha),
    'Tipo':        tipoLabel(m.tipo) + (m.anulado ? ' (anulado)' : ''),
    'Concepto':    m.concepto ?? '',
    'Método':      m.metodo ?? '',
    'Monto':       efecto(m),
    // La corrección explica un cambio que el saldo ya trae; lo anulado no cuenta.
    'Suma al saldo': m.no_suma ? 'No (ya está en el saldo)' : (m.anulado ? 'No (anulado)' : 'Sí'),
    'Registrado por': m.usuario ?? '',
    'Descripción': [m.descripcion, m.anulado ? `Anulado por ${m.anulado_por ?? '—'}${m.motivo_anulacion ? ': ' + m.motivo_anulacion : ''}` : null].filter(Boolean).join(' · '),
  }))
  exportarExcel(filas, { nombreArchivo: 'caja_movimientos', hoja: 'Movimientos' })
}

const balancePositivo = computed(() => balance.value.balance >= 0)
</script>

<template>
  <div class="pantalla px-4 py-6 space-y-4">

    <!-- Header -->
    <div class="flex items-center justify-between">
      <div class="flex items-center gap-2">
        <BotonAtras />
        <BanknotesIcon class="w-6 h-6 text-blue-600" />
        <h1 class="text-xl font-bold text-gray-900">Caja</h1>
      </div>

      <div v-if="auth.isSupervisor && (tiendas.length + ebanistas.length) > 0" class="relative">
        <select
          v-model="seleccion"
          class="appearance-none bg-white border border-gray-200 rounded-lg pl-3 pr-8 py-1.5 text-sm font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <optgroup v-if="tiendas.length" label="Tiendas">
            <option v-for="t in tiendas" :key="'t:'+t.id" :value="'t:'+t.id">{{ t.nombre }}</option>
          </optgroup>
          <optgroup v-if="ebanistas.length" label="Cajas propias">
            <option v-for="e in ebanistas" :key="'e:'+e.id" :value="'e:'+e.id">{{ e.nombre }}</option>
          </optgroup>
        </select>
        <ChevronDownIcon class="w-4 h-4 text-gray-400 absolute right-2 top-1/2 -translate-y-1/2 pointer-events-none" />
      </div>
    </div>

    <AppSpinner v-if="cargando" />

    <template v-else>

      <!-- Tarjeta de balance -->
      <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-1">Balance actual</p>
        <div :class="balancePositivo ? 'text-green-600' : 'text-red-600'" class="text-4xl font-bold mb-5">
          ${{ formatMonto(balance.balance) }}
        </div>
        <div class="grid gap-2 text-center" :class="Number(balance.devoluciones) > 0 ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-3'">
          <div class="bg-green-50 rounded-xl p-3">
            <p class="text-[11px] text-gray-500 font-medium mb-1">Ventas</p>
            <p class="text-sm font-bold text-green-700">+${{ formatMonto(balance.ingreso_ventas) }}</p>
          </div>
          <!-- Plata devuelta a clientes en efectivo (Devoluciones, Garantías,
               saldo a favor). Antes se restaba dentro de "Ventas" sin decirlo. -->
          <div v-if="Number(balance.devoluciones) > 0" class="bg-red-50 rounded-xl p-3">
            <p class="text-[11px] text-gray-500 font-medium mb-1">Devoluciones</p>
            <p class="text-sm font-bold text-red-700">-${{ formatMonto(balance.devoluciones) }}</p>
          </div>
          <div class="bg-blue-50 rounded-xl p-3">
            <p class="text-[11px] text-gray-500 font-medium mb-1">Ingresos</p>
            <p class="text-sm font-bold text-blue-700">+${{ formatMonto(balance.ingreso_manual) }}</p>
          </div>
          <div class="bg-red-50 rounded-xl p-3">
            <p class="text-[11px] text-gray-500 font-medium mb-1">Egresos</p>
            <p class="text-sm font-bold text-red-700">-${{ formatMonto(balance.egresos) }}</p>
          </div>
        </div>
      </div>

      <!-- Apertura con base y cierre con arqueo -->
      <SesionDeCaja ref="sesionRef" :params="paramsCaja" :puede-operar="!(auth.isSupervisor && viendo === 'ebanista')" />

      <!-- Caja del conductor (apagada de fábrica): la tienda recibe lo cobrado al entregar. -->
      <EfectivoDeEntregas v-if="viendo === 'tienda'" :params="paramsCaja" @recibido="cargarTodo" />

      <!-- Botones de acción (ocultos si supervisor ve caja de ebanista) -->
      <div v-if="!(auth.isSupervisor && viendo === 'ebanista')" class="grid grid-cols-2 gap-3">
        <button
          @click="abrirEgreso = true"
          class="bg-red-500 hover:bg-red-600 active:bg-red-700 text-white rounded-xl py-3 font-semibold text-sm flex items-center justify-center gap-2 transition-colors"
        >
          <ArrowDownCircleIcon class="w-5 h-5" />
          Registrar Egreso
        </button>
        <button
          @click="abrirIngreso = true"
          class="bg-green-500 hover:bg-green-600 active:bg-green-700 text-white rounded-xl py-3 font-semibold text-sm flex items-center justify-center gap-2 transition-colors"
        >
          <ArrowUpCircleIcon class="w-5 h-5" />
          Registrar Ingreso
        </button>
      </div>

      <!-- Lista de movimientos -->
      <div>
        <div class="flex items-center justify-between mb-2">
          <h2 class="text-sm font-semibold text-gray-600">{{ hayFiltro ? 'Movimientos de esos días' : 'Movimientos recientes' }}</h2>
          <div class="flex items-center gap-3">
            <button
              v-if="movimientos.length"
              @click="exportarExcelCaja"
              title="Descargar Excel"
              class="flex items-center gap-1 px-2.5 py-1 rounded-lg bg-green-600 text-white text-xs font-semibold hover:bg-green-700 transition-colors"
            >
              <ArrowDownTrayIcon class="w-3.5 h-3.5" />
              Excel
            </button>
            <span class="text-xs text-gray-400">{{ movimientos.length }} entradas</span>
          </div>
        </div>

        <!-- Filtro por días -->
        <div class="bg-white rounded-xl shadow-sm p-3 mb-2 space-y-2">
          <div class="grid grid-cols-2 gap-2">
            <label class="min-w-0">
              <span class="block text-xs font-semibold text-gray-500 mb-1">Desde</span>
              <input v-model="filtroDesde" type="date" :max="hoyBogota()" @change="aplicarFiltro"
                class="w-full min-w-0 rounded-lg border border-gray-200 px-2 py-1.5 text-sm" />
            </label>
            <label class="min-w-0">
              <span class="block text-xs font-semibold text-gray-500 mb-1">Hasta</span>
              <input v-model="filtroHasta" type="date" :max="hoyBogota()" :min="filtroDesde || undefined" @change="aplicarFiltro"
                class="w-full min-w-0 rounded-lg border border-gray-200 px-2 py-1.5 text-sm" />
            </label>
          </div>
          <div class="flex items-center justify-between gap-2">
            <p class="text-xs" :class="filtroMal ? 'text-red-600' : 'text-gray-400'">
              {{ filtroMal ? '"Hasta" no puede ser antes de "Desde".' : hayFiltro ? 'Todo lo de esos días.' : 'Sin días escogidos se ven los últimos 60.' }}
            </p>
            <button v-if="hayFiltro" @click="quitarFiltro" class="shrink-0 text-xs font-semibold text-blue-600">Quitar</button>
          </div>
        </div>

        <div v-if="cargandoMovs" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>

        <div v-else-if="movimientos.length === 0" class="bg-white rounded-xl border border-gray-200 p-8 text-center">
          <BanknotesIcon class="w-10 h-10 text-gray-300 mx-auto mb-2" />
          <p class="text-sm text-gray-400">{{ hayFiltro ? 'Sin movimientos esos días' : 'Sin movimientos aún' }}</p>
        </div>

        <div v-else class="rejilla">
          <div
            v-for="mov in movimientosMostrados"
            :key="mov.id"
            class="bg-white rounded-xl border border-gray-200 overflow-hidden"
          >
            <!-- Fila principal — clic para expandir -->
            <button
              class="w-full flex items-center gap-3 p-4 text-left hover:bg-gray-50 transition-colors"
              @click="toggleExpand(mov.id)"
            >
              <!-- Ícono tipo -->
              <div
                :class="[iconoFondo(mov), mov.anulado ? 'opacity-50' : '']"
                class="w-9 h-9 rounded-full flex items-center justify-center flex-shrink-0"
              >
                <component
                  :is="tipoIcono(mov.tipo)"
                  :class="iconoColor(mov)"
                  class="w-4 h-4"
                />
              </div>

              <!-- Info -->
              <div class="flex-1 min-w-0 text-left">
                <div class="flex items-center gap-1.5 mb-0.5">
                  <span :class="tipoBadgeClass(mov.tipo)" class="text-[10px] font-semibold px-1.5 py-0.5 rounded-full">
                    {{ tipoLabel(mov.tipo) }}
                  </span>
                  <span v-if="mov.anulado" class="text-[10px] font-semibold px-1.5 py-0.5 rounded-full bg-gray-100 text-gray-500">Anulado</span>
                  <span v-if="mov.metodo" class="text-[10px] text-gray-400">· {{ mov.metodo }}</span>
                  <!-- Dot si tiene comprobante -->
                  <PhotoIcon v-if="mov.comprobante_url" class="w-3 h-3 text-gray-300" title="Tiene comprobante" />
                </div>
                <p class="text-sm font-medium truncate" :class="mov.anulado ? 'text-gray-400 line-through' : 'text-gray-900'">{{ mov.concepto }}</p>
                <p class="text-xs text-gray-400">{{ mov.usuario }} · {{ formatFecha(mov.fecha) }}</p>
              </div>

              <!-- Monto + chevron -->
              <div class="flex items-center gap-2 flex-shrink-0">
                <span
                  :class="montoClase(mov)"
                  class="font-bold text-sm min-w-[80px] text-right"
                >
                  {{ montoTexto(mov) }}
                </span>
                <ChevronDownIcon
                  class="w-4 h-4 text-gray-400 transition-transform duration-200 flex-shrink-0"
                  :class="expandidos[mov.id] ? 'rotate-180' : ''"
                />
              </div>
            </button>

            <!-- Sección expandida -->
            <Transition name="expand">
              <div v-if="expandidos[mov.id]" class="border-t border-gray-100 px-4 pb-4 pt-3 space-y-3">

                <!-- Corrección: explica un cambio que el saldo ya trae -->
                <p v-if="mov.no_suma" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg p-2.5">
                  {{ mov.motivo === 'borrado' ? 'Se borró un pago en efectivo' : 'Se corrigió un pago en efectivo' }}
                  y por eso el saldo {{ efecto(mov) < 0 ? 'bajó' : 'subió' }} ${{ formatMonto(Math.abs(efecto(mov))) }}.
                  Este renglón no se suma otra vez: el saldo ya lo tiene en cuenta.
                </p>

                <!-- Anulado: ya no suma -->
                <p v-if="mov.anulado" class="text-xs text-gray-600 bg-gray-50 border border-gray-200 rounded-lg p-2.5">
                  Anulado{{ mov.anulado_por ? ' por ' + mov.anulado_por : '' }}{{ mov.anulado_at ? ' el ' + fechaCompleta(mov.anulado_at) : '' }}.
                  Ya no suma en la caja.{{ mov.motivo_anulacion ? ' Motivo: ' + mov.motivo_anulacion : '' }}
                </p>

                <!-- Descripción -->
                <div>
                  <p class="text-[11px] font-semibold text-gray-400 uppercase tracking-wide mb-1">Descripción</p>
                  <p class="text-sm text-gray-700">
                    {{ mov.descripcion || '—' }}
                  </p>
                </div>

                <!-- Comprobante -->
                <div v-if="mov.comprobante_url">
                  <p class="text-[11px] font-semibold text-gray-400 uppercase tracking-wide mb-2">Comprobante</p>
                  <a :href="mov.comprobante_url" target="_blank" class="block">
                    <img
                      :src="cloudinaryOpt(mov.comprobante_url, 700)"
                      class="w-full rounded-xl object-contain max-h-64 border border-gray-200 bg-gray-50"
                      alt="Comprobante"
                    />
                    <p class="text-xs text-blue-500 text-center mt-1">Toca para ver en tamaño completo</p>
                  </a>
                </div>

                <!-- Anular (solo supervisor, solo movimientos manuales). No se borra:
                     queda tachado con quién y por qué. -->
                <div v-if="auth.isSupervisor && mov.id.startsWith('mov_') && !mov.anulado" class="space-y-2">
                  <input
                    v-model="motivosAnular[mov.id]"
                    maxlength="500"
                    placeholder="¿Por qué se anula? (opcional)"
                    class="w-full rounded-lg border border-gray-200 px-3 py-2 text-xs text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                  <button
                    @click="eliminar(mov)"
                    :disabled="eliminando === mov.id"
                    class="flex items-center gap-1.5 text-xs text-red-500 hover:text-red-700 disabled:opacity-40 transition-colors"
                  >
                    <TrashIcon class="w-3.5 h-3.5" />
                    {{ eliminando === mov.id ? 'Anulando...' : 'Anular movimiento' }}
                  </button>
                </div>

              </div>
            </Transition>
          </div>

          <button
            v-if="movimientos.length > 20 && !mostrarTodos"
            @click="mostrarTodos = true"
            class="col-span-full w-full py-2 text-xs text-blue-600 font-medium hover:underline"
          >
            Ver todos ({{ movimientos.length }})
          </button>
        </div>
      </div>

    </template>

    <!-- ── Modal Egreso ──────────────────────────────────────────────────────── -->
    <Teleport to="body">
      <Transition name="modal">
        <div
          v-if="abrirEgreso"
          class="fixed inset-0 z-50 bg-black/40 flex items-end sm:items-center justify-center p-4"
          @click.self="abrirEgreso = false"
        >
          <div class="bg-white rounded-2xl w-full max-w-sm shadow-xl max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 sticky top-0 bg-white z-10">
              <h3 class="font-bold text-gray-900 flex items-center gap-2">
                <ArrowDownCircleIcon class="w-5 h-5 text-red-500" />
                Registrar Egreso
              </h3>
              <button @click="abrirEgreso = false; resetEgreso()" class="text-gray-400 hover:text-gray-600">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-3">
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Concepto *</label>
                <input
                  v-model="egresoForm.concepto"
                  type="text"
                  placeholder="Ej: Arriendo, Servicios públicos..."
                  maxlength="255"
                  class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400"
                />
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Monto *</label>
                <InputPesos
                  v-model="egresoForm.monto"
                  placeholder="0"
                  class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400"
                />
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Descripción</label>
                <textarea
                  v-model="egresoForm.descripcion"
                  rows="2"
                  placeholder="Detalles adicionales..."
                  class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400 resize-none"
                />
              </div>

              <!-- Foto comprobante -->
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Foto comprobante</label>

                <!-- Sin foto: botón de subir -->
                <label
                  v-if="!egresoForm.comprobante_url && !subiendo"
                  class="flex items-center gap-2 border border-dashed border-gray-300 rounded-lg px-3 py-3 cursor-pointer hover:border-red-400 hover:bg-red-50 transition-colors"
                >
                  <PhotoIcon class="w-5 h-5 text-gray-400" />
                  <span class="text-sm text-gray-500">Adjuntar comprobante</span>
                  <input type="file" accept="image/*" capture="environment" class="hidden" @change="onFotoChange" />
                </label>
                <!-- O un video corto del comprobante (máx. 30 s). -->
                <AgregarVideo
                  v-if="!egresoForm.comprobante_url && !subiendo"
                  carpeta="comprobantes"
                  class="mt-1.5 flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg px-3 py-2 cursor-pointer text-xs text-gray-500 hover:border-red-400"
                  @subido="url => { egresoForm.comprobante_url = url }"
                >o un video corto (máx. 30 s)</AgregarVideo>

                <!-- Subiendo: spinner -->
                <div
                  v-else-if="subiendo"
                  class="flex items-center justify-center gap-2 border border-dashed border-blue-300 rounded-lg px-3 py-4 bg-blue-50"
                >
                  <IconoS class="w-4 h-4 text-blue-500" />
                  <span class="text-sm text-blue-600 font-medium">Subiendo foto...</span>
                </div>

                <!-- Preview con foto subida -->
                <div v-else-if="egresoForm.comprobante_url">
                  <div class="relative">
                    <img
                      :src="cloudinaryOpt(egresoForm.comprobante_url, 800)"
                      class="w-full rounded-xl object-contain max-h-52 border border-gray-200 bg-gray-50"
                      alt="Vista previa del comprobante"
                    />
                    <!-- Botón quitar -->
                    <button
                      @click="quitarFoto"
                      class="absolute top-2 right-2 bg-red-500 hover:bg-red-600 text-white rounded-full p-1 shadow-md transition-colors"
                      title="Quitar foto"
                    >
                      <XMarkIcon class="w-3.5 h-3.5" />
                    </button>
                  </div>
                  <!-- Cambiar foto -->
                  <label class="mt-2 flex items-center justify-center gap-1.5 text-xs text-blue-600 cursor-pointer hover:underline">
                    <PhotoIcon class="w-3.5 h-3.5" />
                    Cambiar foto
                    <input type="file" accept="image/*" capture="environment" class="hidden" @change="onFotoChange" />
                  </label>
                </div>
              </div>
            </div>

            <div class="flex gap-2 px-5 pb-5 sticky bottom-0 bg-white pt-2 border-t border-gray-100">
              <button
                @click="abrirEgreso = false; resetEgreso()"
                class="flex-1 bg-gray-100 hover:bg-gray-200 rounded-xl py-2.5 text-sm font-semibold text-gray-700 transition-colors"
              >
                Cancelar
              </button>
              <button
                @click="guardarEgreso"
                :disabled="!puedeGuardarEgreso || guardandoE"
                class="flex-1 bg-red-500 hover:bg-red-600 text-white rounded-xl py-2.5 text-sm font-semibold transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {{ guardandoE ? 'Guardando...' : 'Registrar Egreso' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- ── Modal Ingreso Manual ──────────────────────────────────────────────── -->
    <Teleport to="body">
      <Transition name="modal">
        <div
          v-if="abrirIngreso"
          class="fixed inset-0 z-50 bg-black/40 flex items-end sm:items-center justify-center p-4"
          @click.self="abrirIngreso = false"
        >
          <div class="bg-white rounded-2xl w-full max-w-sm shadow-xl">
            <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100">
              <h3 class="font-bold text-gray-900 flex items-center gap-2">
                <ArrowUpCircleIcon class="w-5 h-5 text-green-500" />
                Registrar Ingreso
              </h3>
              <button @click="abrirIngreso = false; resetIngreso()" class="text-gray-400 hover:text-gray-600">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-3">
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Concepto *</label>
                <input
                  v-model="ingresoForm.concepto"
                  type="text"
                  placeholder="Ej: Efectivo del jefe, Saldo inicial..."
                  maxlength="255"
                  class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400"
                />
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Monto *</label>
                <InputPesos
                  v-model="ingresoForm.monto"
                  placeholder="0"
                  class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400"
                />
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1">Descripción</label>
                <textarea
                  v-model="ingresoForm.descripcion"
                  rows="2"
                  placeholder="Detalles adicionales..."
                  class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400 resize-none"
                />
              </div>
            </div>

            <div class="flex gap-2 px-5 pb-5">
              <button
                @click="abrirIngreso = false; resetIngreso()"
                class="flex-1 bg-gray-100 hover:bg-gray-200 rounded-xl py-2.5 text-sm font-semibold text-gray-700 transition-colors"
              >
                Cancelar
              </button>
              <button
                @click="guardarIngreso"
                :disabled="!puedeGuardarIngreso || guardandoI"
                class="flex-1 bg-green-500 hover:bg-green-600 text-white rounded-xl py-2.5 text-sm font-semibold transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {{ guardandoI ? 'Guardando...' : 'Registrar Ingreso' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

  </div>
</template>

<style scoped>
.modal-enter-active,
.modal-leave-active {
  transition: opacity 0.2s ease;
}
.modal-enter-from,
.modal-leave-to {
  opacity: 0;
}

.expand-enter-active,
.expand-leave-active {
  transition: opacity 0.18s ease, transform 0.18s ease;
}
.expand-enter-from,
.expand-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}
</style>
