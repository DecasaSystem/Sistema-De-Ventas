<script setup>
// Conciliación bancaria (usuario, 2026-12-22): "subir el extracto y cruzar".
// Las cuentas se crean aquí cuando se sepan ("un apartado donde se puedan
// seleccionar cuando sepa o por si cambian"). Se sube el Excel/CSV del banco o
// de Bold, se dice una vez qué columna es cada cosa (la cuenta lo recuerda) y
// el sistema cruza cada entrada con su pago. Nada de aquí mueve plata.
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import {
  getCuentasBancarias, crearCuentaBancaria, editarCuentaBancaria, leerExtracto, importarExtracto,
  getLineasExtracto, getSinLlegar, getCandidatosLinea, confirmarLinea, ignorarLinea, soltarLinea,
} from '@/api/conciliacion'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import {
  BuildingLibraryIcon, PlusIcon, PencilSquareIcon, ArrowUpTrayIcon, CheckCircleIcon,
  QuestionMarkCircleIcon, ExclamationTriangleIcon, MagnifyingGlassIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const toast = useToast()
const router = useRouter()
const pesos = (n) => (Number(n) < 0 ? '-$' : '$') + Math.abs(Math.round(Number(n) || 0)).toLocaleString('es-CO')
const dia = (v) => v ? new Date(v.length === 10 ? v + 'T12:00:00' : v).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', timeZone: 'America/Bogota' }) : ''
const METODO = { transferencia: 'Transferencia', tarjeta: 'Tarjeta', addi: 'Addi', otro: 'Otro' }

// ── Cuentas ────────────────────────────────────────────────────────────────
const cuentas  = ref([])
const cargando = ref(true)
const cuentaId = ref(null)
const cuenta   = computed(() => cuentas.value.find(c => c.id === cuentaId.value) || null)

async function cargarCuentas() {
  try {
    const { data } = await getCuentasBancarias()
    cuentas.value = data
    if (!cuentaId.value || !data.some(c => c.id === cuentaId.value)) {
      cuentaId.value = (data.find(c => c.activa) || data[0])?.id ?? null
    }
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudieron cargar las cuentas.')
  } finally {
    cargando.value = false
  }
}

const TIPOS = [
  { id: 'banco', label: 'Banco' }, { id: 'datafono', label: 'Datáfono' },
  { id: 'billetera', label: 'Billetera' }, { id: 'otro', label: 'Otra' },
]
const hojaCuenta = ref(false)
const formCuenta = ref({})
const guardandoCuenta = ref(false)
function nuevaCuenta() {
  formCuenta.value = { id: null, nombre: '', tipo: 'banco', ultimos_digitos: '', recibe_transferencias: true, recibe_tarjeta: false, activa: true, notas: '' }
  hojaCuenta.value = true
}
function editarCuenta(c) {
  formCuenta.value = { ...c }
  hojaCuenta.value = true
}
function cambiarTipo(t) {
  formCuenta.value.tipo = t
  if (!formCuenta.value.id) {
    formCuenta.value.recibe_transferencias = t !== 'datafono'
    formCuenta.value.recibe_tarjeta = t === 'datafono'
  }
}
async function guardarCuenta() {
  const f = formCuenta.value
  guardandoCuenta.value = true
  try {
    const datos = { nombre: f.nombre.trim(), tipo: f.tipo, ultimos_digitos: f.ultimos_digitos?.trim() || null,
      recibe_transferencias: !!f.recibe_transferencias, recibe_tarjeta: !!f.recibe_tarjeta, activa: !!f.activa, notas: f.notas?.trim() || null }
    const { data } = f.id ? await editarCuentaBancaria(f.id, datos) : await crearCuentaBancaria(datos)
    hojaCuenta.value = false
    cuentaId.value = data.id
    await cargarCuentas()
    cargarLineas()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar la cuenta.')
  } finally {
    guardandoCuenta.value = false
  }
}

// ── Entradas del extracto ──────────────────────────────────────────────────
const VISTAS = [
  { id: 'por_revisar', label: 'Por revisar' },
  { id: 'conciliada',  label: 'Cruzadas' },
  { id: 'ignorada',    label: 'No son de ventas' },
]
const vista   = ref('por_revisar')
const lineas  = ref([])
const conteo  = ref({})
const cargandoLineas = ref(false)

async function cargarLineas() {
  if (!cuentaId.value) { lineas.value = []; return }
  cargandoLineas.value = true
  try {
    const { data } = await getLineasExtracto(cuentaId.value, vista.value)
    lineas.value = data.lineas
    conteo.value = data.conteo
  } finally {
    cargandoLineas.value = false
  }
}
function escogerCuenta(id) { cuentaId.value = id; cargarLineas() }
function escogerVista(v) { vista.value = v; cargarLineas() }
const porRevisar = computed(() => (conteo.value.sin_pago?.n ?? 0) + (conteo.value.sugerida?.n ?? 0))

function reemplazar(l) {
  const i = lineas.value.findIndex(x => x.id === l.id)
  const sigueAqui = vista.value === 'por_revisar' ? ['sin_pago', 'sugerida'].includes(l.estado) : l.estado === vista.value
  if (i >= 0) sigueAqui ? lineas.value.splice(i, 1, l) : lineas.value.splice(i, 1)
  refrescarConteo()
}
async function refrescarConteo() {
  try {
    const { data } = await getLineasExtracto(cuentaId.value, 'ninguna')
    conteo.value = data.conteo
  } catch { /* el conteo se pone al día en la próxima carga */ }
  cargarCuentas()
  cargarSinLlegar()
}

async function confirmarSugerida(l) {
  try {
    reemplazar((await confirmarLinea(l.id, l.pago.id)).data)
  } catch (e) { toast.error(e.response?.data?.message ?? 'No se pudo cruzar.') }
}
async function soltar(l) {
  const ok = await confirmar('¿Deshacer el cruce de esta entrada? Vuelve a buscar su pago sola.', { boton: 'Deshacer', tono: 'normal' })
  if (!ok) return
  try {
    reemplazar((await soltarLinea(l.id)).data)
  } catch (e) { toast.error(e.response?.data?.message ?? 'No se pudo deshacer.') }
}

// Buscar el pago a mano
const hojaBuscar  = ref(false)
const lineaActual = ref(null)
const candidatos  = ref([])
const textoBuscar = ref('')
const buscando    = ref(false)
async function abrirBuscar(l) {
  lineaActual.value = l
  textoBuscar.value = ''
  hojaBuscar.value = true
  await buscarCandidatos()
}
async function buscarCandidatos() {
  buscando.value = true
  try {
    candidatos.value = (await getCandidatosLinea(lineaActual.value.id, textoBuscar.value.trim())).data
  } catch { candidatos.value = [] } finally { buscando.value = false }
}
async function escogerPago(p) {
  try {
    reemplazar((await confirmarLinea(lineaActual.value.id, p.id)).data)
    hojaBuscar.value = false
  } catch (e) { toast.error(e.response?.data?.message ?? 'No se pudo cruzar.') }
}

// No es de ventas
const hojaIgnorar = ref(false)
const notaIgnorar = ref('')
function abrirIgnorar(l) { lineaActual.value = l; notaIgnorar.value = ''; hojaIgnorar.value = true }
async function guardarIgnorar() {
  try {
    reemplazar((await ignorarLinea(lineaActual.value.id, notaIgnorar.value.trim())).data)
    hojaIgnorar.value = false
  } catch (e) { toast.error(e.response?.data?.message ?? 'No se pudo guardar.') }
}

// ── Subir un extracto ──────────────────────────────────────────────────────
const hojaSubir = ref(false)
const archivo   = ref(null)
const leido     = ref(null)
const mapeo     = ref({})
const leyendo   = ref(false)
const importando = ref(false)
const usaCredito = ref(false)

function abrirSubir() {
  archivo.value = null; leido.value = null; mapeo.value = {}; hojaSubir.value = true
}
async function alEscogerArchivo(ev) {
  archivo.value = ev.target.files?.[0] ?? null
  ev.target.value = ''
  if (archivo.value) await leer(null)
}
async function leer(m) {
  leyendo.value = true
  try {
    const { data } = await leerExtracto(cuentaId.value, archivo.value, m)
    leido.value = data
    mapeo.value = { ...data.mapeo }
    usaCredito.value = data.mapeo.credito !== null && data.mapeo.credito !== undefined
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo leer el archivo.')
    if (!leido.value) archivo.value = null
  } finally {
    leyendo.value = false
  }
}
const columnas = computed(() => {
  const fila = leido.value?.filas?.[mapeo.value.encabezado ?? 0] ?? []
  return fila.map((t, i) => ({ id: i, nombre: (t === null || t === '' ? `Columna ${i + 1}` : String(t)) }))
})
function cambiarMapeo(campo, valor) {
  mapeo.value = { ...mapeo.value, [campo]: valor === '' || valor === null ? null : Number(valor) }
  leer(mapeo.value)
}
function cambiarModo(credito) {
  usaCredito.value = credito
  mapeo.value = credito ? { ...mapeo.value, valor: null } : { ...mapeo.value, credito: null, debito: null }
  leer(mapeo.value)
}
const sePuedeImportar = computed(() => leido.value && leido.value.entradas > 0 && mapeo.value.fecha !== null
  && (mapeo.value.valor !== null || mapeo.value.credito !== null))
async function importar() {
  importando.value = true
  try {
    const { data } = await importarExtracto(cuentaId.value, archivo.value, mapeo.value)
    hojaSubir.value = false
    toast.success(`${data.nuevas} entradas nuevas: ${data.conciliada} cruzadas solas, ${data.sugerida} por confirmar, ${data.sin_pago} sin pago.`
      + (data.repetidas ? ` ${data.repetidas} ya estaban.` : ''))
    vista.value = 'por_revisar'
    await Promise.all([cargarCuentas(), cargarLineas(), cargarSinLlegar()])
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo subir el extracto.')
  } finally {
    importando.value = false
  }
}

// ── Pagos registrados que no llegaron ──────────────────────────────────────
const sinLlegar = ref([])
const verSinLlegar = ref(false)
async function cargarSinLlegar() {
  try { sinLlegar.value = (await getSinLlegar()).data } catch { sinLlegar.value = [] }
}
const totalSinLlegar = computed(() => sinLlegar.value.reduce((s, p) => s + Number(p.monto || 0), 0))
function irAOrden(p) { if (p?.orden_id) router.push({ name: 'orden-detalle', params: { id: p.orden_id } }) }

onMounted(async () => {
  await cargarCuentas()
  await Promise.all([cargarLineas(), cargarSinLlegar()])
})
</script>

<template>
  <div class="space-y-4">
    <div v-if="cargando" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>

    <!-- Sin cuentas todavía -->
    <div v-else-if="!cuentas.length" class="bg-white rounded-xl shadow-sm p-6 text-center space-y-3">
      <BuildingLibraryIcon class="w-10 h-10 text-gray-300 mx-auto" />
      <p class="text-sm font-semibold text-gray-800">Todavía no hay cuentas</p>
      <p class="text-xs text-gray-500">
        Crea las cuentas donde los clientes pagan (el banco, el datáfono…) cuando sepas cuáles son.
        Después subes el extracto que bajas del banco y el sistema lo cruza con los pagos.
      </p>
      <button @click="nuevaCuenta" class="bg-blue-600 hover:bg-blue-700 text-white rounded-lg px-4 py-2 text-xs font-semibold">
        Agregar cuenta
      </button>
    </div>

    <template v-else>
      <!-- Cuentas -->
      <FilaDesliza class="flex gap-2 overflow-x-auto pb-1">
        <button v-for="c in cuentas" :key="c.id" @click="escogerCuenta(c.id)"
          :class="['shrink-0 rounded-xl px-3 py-2 text-left border transition-colors',
            c.id === cuentaId ? 'bg-blue-50 border-blue-300' : 'bg-white border-gray-200',
            !c.activa && 'opacity-60']">
          <p class="text-sm font-semibold text-gray-800 whitespace-nowrap">
            {{ c.nombre }}<span v-if="c.ultimos_digitos" class="text-gray-400 font-normal"> ··{{ c.ultimos_digitos }}</span>
          </p>
          <p class="text-xs text-gray-500 whitespace-nowrap">
            {{ c.activa ? c.tipo_nombre : 'Apagada' }}
            <span v-if="c.por_revisar" class="ml-1 px-1.5 rounded-full bg-amber-100 text-amber-700 font-semibold">{{ c.por_revisar }}</span>
          </p>
        </button>
        <button @click="nuevaCuenta" class="shrink-0 rounded-xl px-3 py-2 border border-dashed border-gray-300 text-gray-500 text-xs font-semibold flex items-center gap-1">
          <PlusIcon class="w-4 h-4" /> Cuenta
        </button>
      </FilaDesliza>

      <div v-if="cuenta" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="text-sm font-bold text-gray-900">{{ cuenta.nombre }}</p>
            <p class="text-xs text-gray-500">
              Recibe {{ [cuenta.recibe_transferencias && 'transferencias', cuenta.recibe_tarjeta && 'tarjeta y Addi'].filter(Boolean).join(' y ') }}.
              <span v-if="cuenta.extracto_hasta">Extracto hasta el {{ dia(cuenta.extracto_hasta) }}.</span>
              <span v-else>Todavía no se ha subido ningún extracto.</span>
            </p>
          </div>
          <button @click="editarCuenta(cuenta)" class="shrink-0 p-1.5 rounded-lg text-gray-400 hover:bg-gray-100" aria-label="Editar la cuenta">
            <PencilSquareIcon class="w-5 h-5" />
          </button>
        </div>
        <button @click="abrirSubir" :disabled="!cuenta.activa"
          class="w-full bg-blue-600 hover:bg-blue-700 text-white rounded-lg py-2.5 text-xs font-semibold flex items-center justify-center gap-1.5 disabled:opacity-50">
          <ArrowUpTrayIcon class="w-4 h-4" /> Subir extracto (Excel o CSV)
        </button>
      </div>

      <!-- Registrados que no llegaron -->
      <div v-if="sinLlegar.length" class="bg-white rounded-xl shadow-sm p-4">
        <button @click="verSinLlegar = !verSinLlegar" class="w-full flex items-start gap-2 text-left">
          <ExclamationTriangleIcon class="w-5 h-5 text-amber-500 shrink-0" />
          <span class="flex-1 min-w-0">
            <span class="block text-sm font-semibold text-gray-800">{{ sinLlegar.length === 1 ? '1 pago registrado no aparece' : sinLlegar.length + ' pagos registrados no aparecen' }} en el banco</span>
            <span class="block text-xs text-gray-500">{{ pesos(totalSinLlegar) }} en días que ya cubre un extracto. Revisa si de verdad llegaron.</span>
          </span>
          <span class="text-xs font-semibold text-blue-600 shrink-0">{{ verSinLlegar ? 'Ocultar' : 'Ver' }}</span>
        </button>
        <div v-if="verSinLlegar" class="mt-3 divide-y divide-gray-100">
          <button v-for="p in sinLlegar" :key="p.id" @click="irAOrden(p)" class="w-full py-2 flex items-center gap-2 text-left">
            <span class="flex-1 min-w-0">
              <span class="block text-sm text-gray-800 truncate">{{ p.orden }} · {{ p.cliente || 'Sin cliente' }}</span>
              <span class="block text-xs text-gray-500">{{ METODO[p.metodo] || p.metodo }} · {{ dia(p.fecha) }} · {{ p.vendedor }} · {{ p.cuenta }}</span>
            </span>
            <span class="text-sm font-semibold text-gray-900 shrink-0">{{ pesos(p.monto) }}</span>
          </button>
        </div>
      </div>

      <!-- Entradas -->
      <div v-if="cuenta" class="rejilla">
        <div class="col-span-full flex gap-1 bg-gray-100 rounded-xl p-1">
          <button v-for="v in VISTAS" :key="v.id" @click="escogerVista(v.id)"
            :class="['flex-1 text-xs font-semibold rounded-lg px-2 py-2 whitespace-nowrap',
              vista === v.id ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
            {{ v.label }}
            <span v-if="v.id === 'por_revisar' && porRevisar">({{ porRevisar }})</span>
          </button>
        </div>

        <div v-if="cargandoLineas" class="col-span-full flex justify-center py-8"><IconoS class="w-7 h-7 text-blue-500" /></div>
        <p v-else-if="!lineas.length" class="col-span-full py-8 text-center text-sm text-gray-400">
          {{ vista === 'por_revisar' ? (cuenta.extracto_hasta ? 'Todo cruzado. No hay nada por revisar.' : 'Sube un extracto para empezar.') : 'No hay nada aquí.' }}
        </p>

        <div v-for="l in lineas" v-else :key="l.id" class="bg-white rounded-xl shadow-sm p-3 space-y-2">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-900 truncate">{{ l.descripcion || 'Sin descripción' }}</p>
              <p class="text-xs text-gray-500">{{ dia(l.fecha) }}<span v-if="l.referencia"> · Ref. {{ l.referencia }}</span></p>
            </div>
            <p class="text-sm font-bold text-green-700 shrink-0">{{ pesos(l.valor) }}</p>
          </div>

          <!-- Sugerida -->
          <template v-if="l.estado === 'sugerida' && l.pago">
            <div class="rounded-lg bg-amber-50 border border-amber-200 p-2.5">
              <p class="text-xs font-semibold text-amber-800 flex items-center gap-1"><QuestionMarkCircleIcon class="w-4 h-4" /> ¿Es este pago? Hay más de uno igual.</p>
              <p class="text-xs text-gray-700 mt-1">{{ l.pago.orden }} · {{ l.pago.cliente || 'Sin cliente' }} · {{ METODO[l.pago.metodo] || l.pago.metodo }} · {{ dia(l.pago.fecha) }}</p>
            </div>
            <div class="flex gap-2">
              <button @click="confirmarSugerida(l)" class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-xs font-semibold">Sí, es este</button>
              <button @click="abrirBuscar(l)" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2 text-xs font-semibold">Es otro</button>
            </div>
          </template>

          <!-- Sin pago -->
          <template v-else-if="l.estado === 'sin_pago'">
            <p class="text-xs text-red-600">No hay ningún pago registrado con este valor en esos días.</p>
            <div class="flex gap-2">
              <button @click="abrirBuscar(l)" class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-xs font-semibold">Buscar el pago</button>
              <button @click="abrirIgnorar(l)" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2 text-xs font-semibold">No es de ventas</button>
            </div>
          </template>

          <!-- Cruzada -->
          <template v-else-if="l.estado === 'conciliada' && l.pago">
            <div class="flex items-start gap-2">
              <CheckCircleIcon class="w-4 h-4 text-green-600 shrink-0 mt-0.5" />
              <button @click="irAOrden(l.pago)" class="flex-1 min-w-0 text-left">
                <span class="block text-xs text-gray-700">{{ l.pago.orden }} · {{ l.pago.cliente || 'Sin cliente' }} · {{ METODO[l.pago.metodo] || l.pago.metodo }} · {{ dia(l.pago.fecha) }}</span>
                <span class="block text-xs text-gray-400">{{ l.automatica ? 'Se cruzó sola' : 'La cruzó ' + (l.conciliada_por || 'alguien') }}</span>
              </button>
              <button @click="soltar(l)" class="text-xs font-semibold text-gray-500 shrink-0">Deshacer</button>
            </div>
          </template>

          <!-- No es de ventas -->
          <template v-else-if="l.estado === 'ignorada'">
            <div class="flex items-start gap-2">
              <p class="flex-1 text-xs text-gray-600">{{ l.nota }} <span class="text-gray-400">· {{ l.conciliada_por }}</span></p>
              <button @click="soltar(l)" class="text-xs font-semibold text-gray-500 shrink-0">Deshacer</button>
            </div>
          </template>
        </div>
      </div>
    </template>

    <Teleport to="body">
      <!-- Cuenta -->
      <Transition name="fade">
        <div v-if="hojaCuenta" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="hojaCuenta = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
            <p class="text-sm font-bold text-gray-900">{{ formCuenta.id ? 'Editar cuenta' : 'Nueva cuenta' }}</p>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Nombre *</label>
              <input v-model="formCuenta.nombre" maxlength="120" placeholder="Ej. Davivienda ahorros"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>
            <div>
              <p class="text-xs font-semibold text-gray-500 mb-1.5">Qué es</p>
              <div class="flex flex-wrap gap-2">
                <button v-for="t in TIPOS" :key="t.id" type="button" @click="cambiarTipo(t.id)"
                  :class="['px-3 py-1.5 rounded-full text-xs font-semibold border',
                    formCuenta.tipo === t.id ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300']">
                  {{ t.label }}
                </button>
              </div>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Últimos números de la cuenta</label>
              <input v-numero="'entero'" v-model="formCuenta.ultimos_digitos" maxlength="8" placeholder="Opcional, para reconocerla"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>
            <div class="space-y-2">
              <p class="text-xs font-semibold text-gray-500">Qué recibe</p>
              <label class="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" v-model="formCuenta.recibe_transferencias" /> Transferencias (y "otro")
              </label>
              <label class="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" v-model="formCuenta.recibe_tarjeta" /> Tarjeta y Addi
              </label>
              <p class="text-xs text-gray-400">Si solo una cuenta recibe transferencias, cada transferencia se le pone sola. Con varias, al registrar el pago se pregunta a cuál entró.</p>
            </div>
            <label v-if="formCuenta.id" class="flex items-center gap-2 text-sm text-gray-700">
              <input type="checkbox" v-model="formCuenta.activa" /> Activa (apagada ya no se ofrece al pagar)
            </label>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Notas</label>
              <input v-model="formCuenta.notas" maxlength="1000" placeholder="Opcional" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>
            <div class="flex gap-3">
              <button @click="hojaCuenta = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="guardarCuenta"
                :disabled="guardandoCuenta || !formCuenta.nombre?.trim() || (!formCuenta.recibe_transferencias && !formCuenta.recibe_tarjeta)"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50">
                {{ guardandoCuenta ? 'Guardando...' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>

      <!-- Subir extracto -->
      <Transition name="fade">
        <div v-if="hojaSubir" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="hojaSubir = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-lg p-5 space-y-4 max-h-[92vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-3">
              <div>
                <p class="text-sm font-bold text-gray-900">Subir extracto · {{ cuenta?.nombre }}</p>
                <p class="text-xs text-gray-500 mt-1">El Excel o CSV que bajas del banco o de Bold. Lo que ya estaba no se repite.</p>
              </div>
              <button @click="hojaSubir = false" class="p-1 text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
            </div>

            <label class="block">
              <span class="sr-only">Archivo</span>
              <input type="file" accept=".csv,.txt,.xlsx,.xls" @change="alEscogerArchivo"
                class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-blue-600 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-white" />
            </label>
            <p v-if="archivo" class="text-xs text-gray-500 truncate">{{ archivo.name }}</p>

            <div v-if="leyendo && !leido" class="flex justify-center py-6"><IconoS class="w-7 h-7 text-blue-500" /></div>

            <template v-if="leido">
              <p class="text-xs text-gray-600">
                {{ leido.recordado ? 'Se usaron las columnas de la vez pasada.' : 'Revisa qué columna es cada cosa (la cuenta lo recuerda para la próxima).' }}
              </p>

              <div class="grid grid-cols-2 gap-2">
                <label class="min-w-0 col-span-2">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">Fila de los títulos</span>
                  <select :value="mapeo.encabezado" @change="cambiarMapeo('encabezado', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                    <option v-for="(f, i) in leido.filas.slice(0, 20)" :key="i" :value="i">
                      Fila {{ i + 1 }}: {{ f.filter(v => v !== null && v !== '').slice(0, 3).join(' · ') }}
                    </option>
                  </select>
                </label>
                <label class="min-w-0">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">Fecha *</span>
                  <select :value="mapeo.fecha ?? ''" @change="cambiarMapeo('fecha', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                    <option value="">Escoger…</option>
                    <option v-for="c in columnas" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                  </select>
                </label>
                <label class="min-w-0">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">Descripción</span>
                  <select :value="mapeo.descripcion ?? ''" @change="cambiarMapeo('descripcion', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                    <option value="">Ninguna</option>
                    <option v-for="c in columnas" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                  </select>
                </label>
                <div class="col-span-2 flex gap-1 bg-gray-100 rounded-xl p-1">
                  <button type="button" @click="cambiarModo(false)"
                    :class="['flex-1 text-xs font-semibold rounded-lg py-1.5', !usaCredito ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
                    Una columna de valor
                  </button>
                  <button type="button" @click="cambiarModo(true)"
                    :class="['flex-1 text-xs font-semibold rounded-lg py-1.5', usaCredito ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
                    Crédito y débito
                  </button>
                </div>
                <label v-if="!usaCredito" class="min-w-0">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">Valor *</span>
                  <select :value="mapeo.valor ?? ''" @change="cambiarMapeo('valor', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                    <option value="">Escoger…</option>
                    <option v-for="c in columnas" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                  </select>
                </label>
                <template v-else>
                  <label class="min-w-0">
                    <span class="block text-xs font-semibold text-gray-500 mb-1">Crédito (entra) *</span>
                    <select :value="mapeo.credito ?? ''" @change="cambiarMapeo('credito', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                      <option value="">Escoger…</option>
                      <option v-for="c in columnas" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                    </select>
                  </label>
                  <label class="min-w-0">
                    <span class="block text-xs font-semibold text-gray-500 mb-1">Débito (sale)</span>
                    <select :value="mapeo.debito ?? ''" @change="cambiarMapeo('debito', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                      <option value="">Ninguna</option>
                      <option v-for="c in columnas" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                    </select>
                  </label>
                </template>
                <label class="min-w-0">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">Referencia</span>
                  <select :value="mapeo.referencia ?? ''" @change="cambiarMapeo('referencia', $event.target.value)" class="w-full px-2 py-1.5 text-sm">
                    <option value="">Ninguna</option>
                    <option v-for="c in columnas" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                  </select>
                </label>
              </div>

              <div class="rounded-lg bg-gray-50 p-3 space-y-1.5">
                <p class="text-xs font-semibold text-gray-700">
                  {{ leido.entradas }} entradas de plata<span v-if="leido.salidas"> · {{ leido.salidas }} salidas (no se cruzan)</span><span v-if="leido.sin_leer"> · {{ leido.sin_leer }} filas sin fecha o valor</span>
                </p>
                <div v-for="(e, i) in leido.vista" :key="i" class="flex items-center gap-2 text-xs">
                  <span class="text-gray-500 shrink-0 w-14">{{ dia(e.fecha) }}</span>
                  <span class="flex-1 min-w-0 truncate text-gray-700">{{ e.descripcion || '—' }}</span>
                  <span class="font-semibold text-gray-900 shrink-0">{{ pesos(e.valor) }}</span>
                </div>
                <p v-if="!leido.entradas" class="text-xs text-red-600">Con estas columnas no sale ninguna entrada: revisa la fecha y el valor.</p>
              </div>

              <div class="flex gap-3">
                <button @click="hojaSubir = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
                <button @click="importar" :disabled="importando || leyendo || !sePuedeImportar"
                  class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50">
                  {{ importando ? 'Cruzando...' : 'Subir y cruzar' }}
                </button>
              </div>
            </template>
          </div>
        </div>
      </Transition>

      <!-- Buscar el pago -->
      <Transition name="fade">
        <div v-if="hojaBuscar" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="hojaBuscar = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-3 max-h-[92vh] overflow-y-auto">
            <div>
              <p class="text-sm font-bold text-gray-900">¿Qué pago es? · {{ pesos(lineaActual?.valor) }}</p>
              <p class="text-xs text-gray-500 mt-1">{{ dia(lineaActual?.fecha) }} · {{ lineaActual?.descripcion }}</p>
            </div>
            <div class="relative">
              <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
              <input v-model="textoBuscar" @keyup.enter="buscarCandidatos" placeholder="Número de orden o cliente (Enter)"
                class="w-full pl-9 pr-3 py-2 rounded-lg border border-gray-200 text-sm" />
            </div>
            <p class="text-xs text-gray-400">{{ textoBuscar.trim() ? 'Pagos de esa orden o cliente, de cualquier valor.' : 'Pagos del mismo valor en los días cercanos.' }}</p>
            <div v-if="buscando" class="flex justify-center py-6"><IconoS class="w-7 h-7 text-blue-500" /></div>
            <p v-else-if="!candidatos.length" class="py-4 text-center text-sm text-gray-400">No hay pagos que puedan ser este.</p>
            <div v-else class="divide-y divide-gray-100">
              <button v-for="p in candidatos" :key="p.id" @click="escogerPago(p)" class="w-full py-2.5 flex items-center gap-2 text-left">
                <span class="flex-1 min-w-0">
                  <span class="block text-sm text-gray-800 truncate">{{ p.orden }} · {{ p.cliente || 'Sin cliente' }}</span>
                  <span class="block text-xs text-gray-500">{{ METODO[p.metodo] || p.metodo }} · {{ dia(p.fecha) }} · {{ p.vendedor }}</span>
                </span>
                <span class="text-sm font-semibold shrink-0" :class="Math.abs(p.monto - (lineaActual?.valor || 0)) < 1 ? 'text-gray-900' : 'text-amber-600'">{{ pesos(p.monto) }}</span>
              </button>
            </div>
            <button @click="hojaBuscar = false" class="w-full bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cerrar</button>
          </div>
        </div>
      </Transition>

      <!-- No es de ventas -->
      <Transition name="fade">
        <div v-if="hojaIgnorar" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
          <div class="absolute inset-0 bg-black/40" @click="hojaIgnorar = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4">
            <div>
              <p class="text-sm font-bold text-gray-900">No es de ventas · {{ pesos(lineaActual?.valor) }}</p>
              <p class="text-xs text-gray-500 mt-1">Intereses, un traslado entre cuentas, un préstamo… Sale de la lista por revisar.</p>
            </div>
            <input v-model="notaIgnorar" maxlength="500" placeholder="¿Qué es? *" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            <div class="flex gap-3">
              <button @click="hojaIgnorar = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="guardarIgnorar" :disabled="!notaIgnorar.trim()" class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50">Guardar</button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
