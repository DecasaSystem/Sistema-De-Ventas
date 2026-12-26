<script setup>
import IconoS from '@/components/common/IconoS.vue'
import CuentaDelPago from '@/components/common/CuentaDelPago.vue'
import { ref, watch, computed, onMounted } from 'vue'
import { registrarPago, getTiendas } from '@/api/ordenes'
import { useAuthStore } from '@/stores/auth'
import api from '@/api'
import { comprimirImagen, comprimirAlTomar, esPdf, nombreParaSubir } from '@/utils/comprimirImagen'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import { PhotoIcon, XMarkIcon, PlayIcon } from '@heroicons/vue/24/outline'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import { miniatura } from '@/utils/video'
import { nuevaClaveEnvio, tiendasDondeCobra } from '@/utils/claveEnvio'
import InputPesos from '@/components/common/InputPesos.vue'
import { formatPct } from '@/utils/descuentos'

const props = defineProps({
  show: { type: Boolean, required: true },
  ordenId: { type: [Number, String], required: true },
  valorTotal: { type: [Number, String], required: true },
  saldoPendiente: { type: [Number, String], required: true },
  // Tienda de la orden: es la que viene marcada por defecto
  tiendaOrdenId: { type: [Number, String], default: null },
  tiendaOrdenNombre: { type: String, default: '' },
  // Ids de las cajas a las que puede entrar el pago (null = cualquiera).
  cajas: { type: Array, default: null },
})

const valorTotalN     = computed(() => Number(props.valorTotal))
const saldoPendienteN = computed(() => Number(props.saldoPendiente))

const emit = defineEmits(['close', 'pago-registrado'])

const metodosOpts = [
  { value: 'efectivo',      label: 'Efectivo' },
  { value: 'transferencia', label: 'Transferencia' },
  { value: 'tarjeta',       label: 'Tarjeta' },
  { value: 'addi',          label: 'Addi' },
  { value: 'otro',          label: 'Otro' },
]

// Arranca vacío a propósito: venía con todo el saldo y los vendedores lo
// mandaban así aunque el cliente hubiera pagado solo una parte.
const monto         = ref('')
const metodo        = ref('efectivo')
const referencia    = ref('')
const cuentaId      = ref(null)   // a qué cuenta entró (solo si hay varias)
const notas         = ref('')

// ── Tienda donde se recibe el dinero ─────────────────────────────────────────
// El cliente puede abonar en una sede distinta a la que hizo la venta; el
// efectivo entra a la caja de donde abona, no a la de la orden.
const todas    = ref([])
const tiendas  = computed(() => tiendasDondeCobra(todas.value, props.cajas))
const tiendaId = ref(null)
const auth     = useAuthStore()

// Quien hoy cubre o apoya en otra tienda recibe la plata allá: si cobra una
// venta suya de su tienda de siempre, el efectivo entra por defecto a la caja
// de donde está (usuario, 2026-12-22). Se puede cambiar abajo, como siempre.
function tiendaPorDefecto() {
  const dondeEsta = auth.usuario?.reemplazo ? auth.usuario?.tienda_default_id : null
  return dondeEsta ?? props.tiendaOrdenId
}

const esOtraTienda = computed(() =>
  tiendaId.value && props.tiendaOrdenId && Number(tiendaId.value) !== Number(props.tiendaOrdenId)
)

onMounted(async () => {
  try {
    const { data } = await getTiendas()
    todas.value = Array.isArray(data) ? data : []
  } catch {
    todas.value = []
  }
})
const loading       = ref(false)
let claveEnvio      = nuevaClaveEnvio()
const error         = ref('')

// Una o varias fotos del comprobante: dos transferencias, o el pantallazo
// que no cabe en una sola captura. [{ file, preview, url }]
const comprobantes       = ref([])
const comprobanteFile    = computed(() => comprobantes.value[0]?.file ?? null)
const comprobanteUrl     = computed(() => comprobantes.value[0]?.url ?? '')

// ── Descuento condicionado al medio de pago ───────────────────────────────────
// Algunas órdenes tienen descuento por pagar en efectivo o transferencia. Si el
// cliente saca la tarjeta se pierde y el total sube: hay que avisarle antes de
// cobrar, no después.
const avisoDescuento = ref(null)
const verificando    = ref(false)

async function verificarMetodo() {
  avisoDescuento.value = null
  if (!props.ordenId) return

  verificando.value = true
  try {
    const { data } = await api.post(`/ordenes/${props.ordenId}/verificar-pago`, { metodo: metodo.value })
    if (data.pierde_descuento) {
      avisoDescuento.value = data
      // El monto no se toca: es lo que el cliente pagó y lo escribe el
      // vendedor. Lo que quede faltando se ve debajo del campo.
    }
  } catch {
    // Si la consulta falla no se bloquea el cobro: el backend vuelve a validar
    // y responde 409 si hace falta.
  } finally {
    verificando.value = false
  }
}

watch(metodo, verificarMetodo)

// ── Lo que escribe el vendedor contra lo que se debe ─────────────────────────
// Con el descuento perdido el saldo sube, así que el tope es el saldo nuevo.
const topeSaldo = computed(() => avisoDescuento.value
  ? Number(avisoDescuento.value.saldo_sin_descuento)
  : saldoPendienteN.value)

// El campo no recibe centavos, pero un descuento en % puede dejarlos en el
// saldo: si la diferencia es de menos de un peso, se está pagando todo.
const montoPagado = computed(() => {
  const n = Number(monto.value) || 0
  return n > 0 && Math.abs(n - topeSaldo.value) < 1 ? topeSaldo.value : n
})
const sePasa      = computed(() => montoPagado.value > topeSaldo.value + 0.01)
const quedaDebiendo = computed(() => Math.max(0, topeSaldo.value - montoPagado.value))

watch(() => props.show, (val) => {
  if (val) {
    claveEnvio             = nuevaClaveEnvio()
    monto.value            = ''
    metodo.value           = 'efectivo'
    referencia.value       = ''
    notas.value            = ''
    error.value            = ''
    avisoDescuento.value   = null
    tiendaId.value         = tiendaPorDefecto()
    comprobantes.value.forEach(c => c.preview && URL.revokeObjectURL(c.preview))
    comprobantes.value = []
  }
})

function money(v) {
  return '$' + Math.round(Number(v) || 0).toLocaleString('es-CO')
}

// Las fotos se achican APENAS se eligen, no al enviar. Antes la vista previa
// mostraba la original de la cámara (decenas de MB ya decodificada) y en un
// celular de gama media eso dejaba la pantalla en blanco al subir el
// comprobante.
const procesandoFotos = ref(false)
const arrastrando     = ref(false)

async function agregarComprobantes(archivos) {
  const todos = Array.from(archivos ?? [])
  // Fotos o PDF (el comprobante del banco suele venir en PDF).
  const imagenes = todos.filter(f => f.type?.startsWith('image/') || esPdf(f) || /\.(jpe?g|png|webp|heic|heif)$/i.test(f.name ?? ''))
  if (todos.length && !imagenes.length) {
    error.value = 'Eso no es una foto ni un PDF. Adjunta la foto o el PDF del comprobante.'
    return
  }
  procesandoFotos.value = true
  try {
    for (const original of imagenes) {
      if (comprobantes.value.length >= 10) break
      const file = await comprimirAlTomar(original)
      comprobantes.value.push({ file, preview: URL.createObjectURL(file), url: '' })
    }
  } finally {
    procesandoFotos.value = false
  }
}

async function onComprobanteChange(e) {
  const archivos = Array.from(e.target.files ?? [])
  e.target.value = ''
  await agregarComprobantes(archivos)
}

function alSoltarComprobante(e) {
  arrastrando.value = false
  if (e.dataTransfer?.files?.length) agregarComprobantes(e.dataTransfer.files)
}

function quitarComprobante(i = 0) {
  const [q] = comprobantes.value.splice(i, 1)
  if (q?.preview) URL.revokeObjectURL(q.preview)
}

function closeModal() {
  if (loading.value) return
  emit('close')
}

async function submit() {
  error.value = ''

  if (montoPagado.value <= 0) {
    error.value = 'Escribe cuánto pagó el cliente.'
    return
  }
  if (sePasa.value) {
    error.value = `El monto no puede superar el saldo pendiente (${money(topeSaldo.value)}).`
    return
  }
  if (!comprobanteFile.value && !comprobanteUrl.value) {
    error.value = 'Adjunta la foto del comprobante de pago.'
    return
  }

  loading.value = true
  try {
    // Subir las fotos que falten, una por una: si se cae la red a mitad,
    // las que ya subieron se quedan.
    for (const c of comprobantes.value) {
      if (c.url) continue
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(c.file), nombreParaSubir(c.file, 'comprobante'))
      fd.append('folder', 'comprobantes')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      c.url = up.url
    }

    await registrarPago(props.ordenId, {
      monto:            montoPagado.value,
      metodo:           metodo.value,
      referencia:       referencia.value || undefined,
      notas:            notas.value || undefined,
      comprobante_url:  comprobanteUrl.value,
      comprobante_fotos: comprobantes.value.map(c => c.url).filter(Boolean),
      tienda_id:        tiendaId.value || undefined,
      cuenta_bancaria_id: cuentaId.value || undefined,
      clave_envio:      claveEnvio,
      // El vendedor ya vio el aviso y le informó al cliente
      aceptar_perdida_descuento: avisoDescuento.value ? true : undefined,
    })
    emit('pago-registrado')
    emit('close')
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Error al registrar el pago.'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <Transition name="fade">
    <div v-if="show" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="closeModal">
      <div class="absolute inset-0 bg-black/40" />

      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[90vh] overflow-y-auto">

        <div class="flex items-center justify-between">
          <h3 class="text-lg font-bold text-gray-800">Registrar pago</h3>
          <button @click="closeModal" class="text-gray-400 text-2xl leading-none">&times;</button>
        </div>

        <!-- Resumen -->
        <div class="bg-gray-50 rounded-xl p-3 space-y-1 text-sm">
          <div class="flex justify-between">
            <span class="text-gray-500">Valor total</span>
            <span class="font-medium text-gray-800">${{ valorTotalN.toLocaleString('es-CO') }}</span>
          </div>
          <div class="flex justify-between">
            <span class="text-gray-500">Saldo pendiente</span>
            <span class="font-bold text-red-600">${{ saldoPendienteN.toLocaleString('es-CO') }}</span>
          </div>
        </div>

        <!-- Monto -->
        <div>
          <div class="flex items-center justify-between gap-2 mb-1">
            <label for="monto-pagado" class="text-sm font-medium text-gray-700">
              ¿Cuánto pagó el cliente? <span class="text-red-500">*</span>
            </label>
            <!-- Atajo para cuando sí pagó todo: hay que tocarlo, no viene puesto -->
            <button
              type="button" @click="monto = topeSaldo" :disabled="verificando"
              class="shrink-0 rounded-full bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-100 disabled:opacity-50"
            >Usar saldo</button>
          </div>
          <InputPesos
            id="monto-pagado"
            v-model="monto"
            permite-vacio
            :class="['w-full rounded-lg border px-3 py-2 text-sm focus:outline-none focus:ring-2',
              sePasa ? 'border-red-400 focus:ring-red-400' : 'border-gray-300 focus:ring-blue-500']"
            placeholder="Escribe el monto"
          />
          <p v-if="sePasa" class="text-xs text-red-600 mt-1" aria-live="polite">
            Se pasa: el saldo pendiente es {{ money(topeSaldo) }}.
          </p>
          <p v-else-if="montoPagado > 0" class="text-xs text-gray-500 mt-1" aria-live="polite">
            <template v-if="quedaDebiendo > 0">Queda debiendo <b class="text-gray-700">{{ money(quedaDebiendo) }}</b></template>
            <template v-else>Con esto la orden queda <b class="text-gray-700">pagada por completo</b></template>
          </p>
        </div>

        <!-- Método -->
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Método de pago</label>
          <div class="flex gap-2 flex-wrap">
            <button
              v-for="m in metodosOpts" :key="m.value"
              @click="metodo = m.value"
              :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
                metodo === m.value ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300']"
            >{{ m.label }}</button>
          </div>
        </div>

        <!-- Tienda donde se recibe el dinero -->
        <div v-if="tiendas.length">
          <label class="block text-sm font-medium text-gray-700 mb-1">
            ¿En qué tienda se recibe el pago?
          </label>
          <select
            v-model="tiendaId"
            class="w-full rounded-lg border px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            :class="esOtraTienda ? 'border-amber-400 bg-amber-50' : 'border-gray-300'"
          >
            <option v-for="t in tiendas" :key="t.id" :value="t.id">
              {{ t.nombre }}{{ Number(t.id) === Number(tiendaOrdenId) ? ' (tienda de la orden)' : '' }}
            </option>
          </select>
          <p v-if="esOtraTienda" class="text-xs text-amber-700 mt-1">
            El dinero entra a la caja de esta tienda, no a la de
            {{ tiendaOrdenNombre || 'la orden' }}. La venta sigue siendo del mismo vendedor.
          </p>
          <p v-else class="text-xs text-gray-500 mt-1">
            Cámbiala si el cliente está abonando en otra sede.
          </p>
        </div>

        <!-- Aviso: este método hace perder el descuento -->
        <div v-if="verificando" class="text-xs text-gray-400">Revisando el descuento...</div>

        <div
          v-else-if="avisoDescuento"
          class="bg-amber-50 border border-amber-300 rounded-xl p-3 space-y-2"
        >
          <p class="text-sm font-semibold text-amber-900">
            Se pierde el descuento de {{ money(avisoDescuento.descuento) }}
          </p>
          <p class="text-xs text-amber-800">
            Esta orden tenía {{ formatPct(avisoDescuento.pct) }}% de descuento por pagar en efectivo o
            transferencia. Al cobrar con {{ metodo }}, el descuento se pierde completo.
          </p>

          <div class="bg-white rounded-lg p-2.5 space-y-1 text-xs">
            <div class="flex justify-between">
              <span class="text-gray-500">Total de la orden</span>
              <span class="text-gray-400 line-through">{{ money(avisoDescuento.valor_actual) }}</span>
            </div>
            <div class="flex justify-between font-semibold">
              <span class="text-gray-700">Total nuevo</span>
              <span class="text-amber-900">{{ money(avisoDescuento.valor_sin_descuento) }}</span>
            </div>
            <div class="flex justify-between border-t border-gray-100 pt-1 mt-1 font-bold">
              <span class="text-gray-700">Saldo a cobrar</span>
              <span class="text-amber-900">{{ money(avisoDescuento.saldo_sin_descuento) }}</span>
            </div>
          </div>

          <p class="text-xs text-amber-700">
            Avísale al cliente antes de continuar. Al registrar el pago queda constancia y se
            notifica a supervisión.
          </p>
        </div>

        <!-- A qué cuenta entró (conciliación): solo si hay varias -->
        <CuentaDelPago v-model="cuentaId" :metodo="metodo" />

        <!-- Referencia -->
        <div v-if="metodo !== 'efectivo'">
          <label class="block text-sm font-medium text-gray-700 mb-1">Referencia</label>
          <input v-model="referencia" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Número de transacción" />
        </div>

        <!-- Comprobante: tocando o arrastrando la foto -->
        <div
          @dragover.prevent="arrastrando = true"
          @dragleave.self="arrastrando = false"
          @drop.prevent="alSoltarComprobante"
          :class="['rounded-xl transition-colors', arrastrando ? 'ring-2 ring-blue-300 bg-blue-50 p-2 -m-2' : '']"
        >
          <label class="block text-sm font-medium text-gray-700 mb-1">
            Foto o PDF del comprobante <span class="text-red-500">*</span>
          </label>
          <p v-if="procesandoFotos" class="flex items-center justify-center gap-2 py-4 text-sm text-blue-700" aria-live="polite">
            <IconoS class="w-4 h-4 text-blue-700" aria-hidden="true" />
            Procesando comprobante…
          </p>
          <div v-else-if="comprobantes.length" class="space-y-1.5">
            <div :class="comprobantes.length > 1 ? 'grid grid-cols-2 gap-2' : ''">
              <div v-for="(c, i) in comprobantes" :key="c.preview" class="relative">
                <TarjetaPdf v-if="esPdf(c.file)" :href="c.preview" :nombre="c.file.name" :compacta="comprobantes.length > 1" :class="comprobantes.length > 1 ? '!h-28' : 'pr-12'" />
                <img v-else :src="c.preview" :class="['w-full rounded-xl border-2 border-gray-200 bg-gray-50', comprobantes.length > 1 ? 'h-28 object-cover' : 'object-contain max-h-40']" />
                <span v-if="!c.file && c.url" class="absolute inset-0 flex items-center justify-center pointer-events-none"><PlayIcon class="w-8 h-8 text-white drop-shadow" /></span>
                <button @click="quitarComprobante(i)" class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow">
                  <XMarkIcon class="w-3.5 h-3.5" />
                </button>
              </div>
            </div>
            <label v-if="comprobantes.length < 10" class="flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg py-1.5 cursor-pointer text-xs text-gray-500 hover:border-blue-400">
              <PhotoIcon class="w-4 h-4 text-gray-400" /> Agregar otra foto o PDF
              <input type="file" accept="image/*,application/pdf" multiple @change="onComprobanteChange" class="hidden" />
            </label>
            <AgregarVideo
              v-if="comprobantes.length < 10"
              carpeta="comprobantes"
              class="flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg py-1.5 cursor-pointer text-xs text-gray-500 hover:border-blue-400"
              @subido="url => comprobantes.push({ file: null, preview: miniatura(url), url })"
            >o un video corto (máx. 30 s)</AgregarVideo>
          </div>
          <label v-else class="flex flex-col items-center gap-2 border-2 border-dashed border-amber-300 rounded-xl p-4 cursor-pointer hover:border-blue-400 hover:bg-blue-50 transition-colors">
            <PhotoIcon class="w-7 h-7 text-amber-300" />
            <span class="text-sm text-gray-500">Toca para adjuntar comprobante<span class="hidden sm:inline"> o arrástralo aquí</span></span>
            <span class="text-xs text-gray-400">foto o PDF · puedes subir varios</span>
            <input type="file" accept="image/*,application/pdf" multiple @change="onComprobanteChange" class="hidden" />
          </label>
          <AgregarVideo
            v-if="!procesandoFotos && !comprobantes.length"
            carpeta="comprobantes"
            class="mt-1.5 flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg py-1.5 cursor-pointer text-xs text-gray-500 hover:border-blue-400"
            @subido="url => comprobantes.push({ file: null, preview: miniatura(url), url })"
          >o un video corto (máx. 30 s)</AgregarVideo>
        </div>

        <!-- Notas -->
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Notas (opcional)</label>
          <textarea v-model="notas" rows="2" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none" placeholder="Observaciones..." />
        </div>

        <p v-if="error" class="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ error }}</p>

        <div class="flex gap-3">
          <button @click="closeModal" :disabled="loading" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold hover:bg-gray-200 transition-colors disabled:opacity-50">Cancelar</button>
          <button @click="submit" :disabled="loading || verificando || montoPagado <= 0 || sePasa || (!comprobanteFile && !comprobanteUrl)" class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors">
            {{ loading ? 'Guardando...' : 'Registrar pago' }}
          </button>
        </div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
