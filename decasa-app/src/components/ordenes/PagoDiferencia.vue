<script setup>
/**
 * ¿Cómo paga lo que queda debiendo después de cambiar un producto? (usuario,
 * 2026-12-17: si lo nuevo es más caro "le toca pagar el resto… cuánto se va a
 * pagar, subir el comprobante"). Paga ahora —todo o una parte, en uno o varios
 * medios, cada uno con su comprobante— o queda debiendo.
 *
 * No inventa otra forma de cobrar: cada pago entra por POST /ordenes/{id}/pagos,
 * el mismo de "Registrar pago" (caja, bonificación, aviso a facturación, y el
 * descuento por efectivo que se pierde con tarjeta). Por eso se registra DESPUÉS
 * de guardar el cambio, cuando la orden ya debe la diferencia.
 *
 * Quien lo usa: `validar()` antes de guardar, `subir()` (los comprobantes
 * primero: si falla la red no se ha movido nada) y `pagar()` al final.
 */
import { ref, computed, onMounted } from 'vue'
import { registrarPago, getTiendas } from '@/api/ordenes'
import { comprimirAlTomar, esPdf } from '@/utils/comprimirImagen'
import { subirFoto } from '@/utils/subirFoto'
import { miniatura } from '@/utils/video'
import { nuevaClaveEnvio, tiendasDondeCobra } from '@/utils/claveEnvio'
import InputPesos from '@/components/common/InputPesos.vue'
import IconoS from '@/components/common/IconoS.vue'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import { XMarkIcon, PhotoIcon, PlusIcon, PlayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  orden: { type: Object, required: true },
  // Lo que va a deber la orden con el cambio ya hecho.
  saldo: { type: Number, required: true },
})

const METODOS = [
  { v: 'efectivo', t: 'Efectivo' }, { v: 'transferencia', t: 'Transferencia' },
  { v: 'tarjeta', t: 'Tarjeta' }, { v: 'addi', t: 'Addi' }, { v: 'otro', t: 'Otro' },
]
const plata = (v) => '$' + Math.round(Number(v) || 0).toLocaleString('es-CO')

// Sin nada marcado de entrada: que la persona lo diga, y no que la orden quede
// debiendo porque nadie miró esta parte.
const modo  = ref(null)          // null | 'ahora' | 'debe'
const pagos = ref([])            // { monto, metodo, referencia, fotos: [{file, preview, url}] }
const todas    = ref([])
const tiendas  = computed(() => tiendasDondeCobra(todas.value, props.orden.cajas_para_cobrar))
const tiendaId = ref(props.orden.tienda_id ?? null)
const procesando = ref(false)
let clave = 0

onMounted(async () => {
  try { todas.value = (await getTiendas()).data ?? [] } catch { todas.value = [] }
})

// Con tarjeta, Addi u otro se pierde el descuento por efectivo y el saldo sube.
const pierdeDescuento = computed(() => modo.value === 'ahora'
  && Number(props.orden.descuento_condicionado) > 0 && !props.orden.descuento_condicionado_revertido_at
  && pagos.value.some(p => !['efectivo', 'transferencia'].includes(p.metodo)))
const debe = computed(() => Math.round((props.saldo
  + (pierdeDescuento.value ? Number(props.orden.descuento_condicionado) : 0)) * 100) / 100)

// Arranca vacío, igual que en "Registrar pago": con el saldo ya puesto lo
// mandaban así aunque el cliente hubiera pagado solo una parte.
const montoDe = (p) => Number(p.monto) || 0
const pagando = computed(() => modo.value === 'ahora' ? pagos.value.reduce((s, p) => s + montoDe(p), 0) : 0)
const queda   = computed(() => debe.value - pagando.value)

function nuevoPago() {
  pagos.value.push({ clave: ++clave, monto: '', metodo: 'efectivo', referencia: '', fotos: [], claveEnvio: nuevaClaveEnvio() })
}
function escoger(m) {
  modo.value = m
  if (m === 'ahora' && !pagos.value.length) nuevoPago()
}
/** Atajo para cuando sí paga todo: lo que falta después de los otros renglones. */
function usarSaldo(p) {
  p.monto = Math.max(0, Math.round((queda.value + montoDe(p)) * 100) / 100)
}
function quitarPago(i) {
  pagos.value.splice(i, 1)
}

async function agregarFotos(p, e) {
  const archivos = Array.from(e.target.files ?? [])
  e.target.value = ''
  procesando.value = true
  try {
    for (const original of archivos) {
      if (p.fotos.length >= 10) break
      const file = await comprimirAlTomar(original)
      p.fotos.push({ file, preview: URL.createObjectURL(file), url: '' })
    }
  } finally {
    procesando.value = false
  }
}
function quitarFoto(p, i) {
  const [f] = p.fotos.splice(i, 1)
  if (f?.file) URL.revokeObjectURL(f.preview)
}

const raiz = ref(null)
/** Lo que falta para poder guardar (y lleva ahí), o null. */
function validar() {
  const falta = loQueFalta()
  if (falta) raiz.value?.scrollIntoView({ block: 'center', behavior: 'smooth' })
  return falta
}
function loQueFalta() {
  if (props.saldo <= 0.5) return null
  if (!modo.value) return 'Di si paga la diferencia ahora o queda debiendo.'
  if (modo.value === 'debe') return null
  if (procesando.value) return 'Espera a que termine de cargar el comprobante.'
  if (pagos.value.some(p => montoDe(p) < 1)) return 'Escribe cuánto paga.'
  if (queda.value <= -1) return `Está pagando más de lo que debe (${plata(debe.value)}).`
  if (pagos.value.some(p => !p.fotos.length)) {
    return pagos.value.length > 1 ? 'Cada pago lleva su comprobante.' : 'Sube el comprobante del pago.'
  }
  return null
}

/** Sube los comprobantes que falten. Lanza error si alguno no sube. */
async function subir() {
  if (modo.value !== 'ahora' || props.saldo <= 0.5) return
  for (const p of pagos.value) {
    for (const f of p.fotos) {
      if (f.url) continue
      f.url = await subirFoto(f.file, 'comprobantes').catch(() => null) ?? ''
      if (!f.url) throw new Error('No se pudo subir el comprobante. Revisa la conexión e intenta otra vez.')
    }
  }
}

/** Lo que se va a cobrar, fijo: al guardar el cambio el saldo de la pantalla ya no sirve. */
function preparar() {
  if (modo.value !== 'ahora' || props.saldo <= 0.5) return null
  // El campo no recibe centavos: si la diferencia es de menos de un peso, está
  // pagando todo y el último renglón lleva el saldo exacto.
  const completo = Math.abs(queda.value) < 1
  const ultimo   = pagos.value.length - 1
  return {
    completo,
    pagos: pagos.value.map((p, i) => ({
      monto: Math.round((montoDe(p) + (completo && i === ultimo ? queda.value : 0)) * 100) / 100, metodo: p.metodo, referencia: p.referencia || undefined,
      comprobante_fotos: p.fotos.map(f => f.url), tienda_id: tiendaId.value || undefined,
      notas: 'Diferencia por cambio de producto', clave_envio: p.claveEnvio,
      ...(pierdeDescuento.value ? { aceptar_perdida_descuento: true } : {}),
    })),
  }
}

/**
 * Registra lo preparado. Los que hacen perder el descuento van primero: suben
 * el saldo y así los demás caben. Si iba a quedar en cero, el último toma lo
 * que de verdad falta (un juego partido en piezas baja centavos).
 */
async function pagar(plan) {
  if (!plan) return
  const orden = [...plan.pagos].sort((a, b) =>
    ['efectivo', 'transferencia'].includes(a.metodo) - ['efectivo', 'transferencia'].includes(b.metodo))
  let saldoReal = null
  for (const [i, p] of orden.entries()) {
    const ultimo = i === orden.length - 1
    const monto  = ultimo && plan.completo && saldoReal != null && Math.abs(saldoReal - p.monto) < 10 ? saldoReal : p.monto
    const { data } = await registrarPago(props.orden.id, { ...p, monto })
    saldoReal = Number(data.saldo_pendiente)
  }
}

defineExpose({ validar, subir, preparar, pagar })
</script>

<template>
  <section v-if="saldo > 0.5" ref="raiz" class="space-y-2.5">
    <div class="grid grid-cols-2 gap-2">
      <button
        v-for="o in [{ v: 'ahora', t: 'Paga ahora', d: 'Todo o una parte' }, { v: 'debe', t: 'Queda debiendo', d: 'Lo paga después' }]"
        :key="o.v" type="button" @click="escoger(o.v)"
        :class="['text-left rounded-xl px-3 py-2 border-2 bg-white transition-colors',
          modo === o.v ? 'border-blue-500' : 'border-gray-200 hover:border-gray-300']"
      >
        <span :class="['block text-xs font-semibold', modo === o.v ? 'text-blue-800' : 'text-gray-700']">{{ o.t }}</span>
        <span class="block text-[11px] text-gray-500 leading-tight">{{ o.d }}</span>
      </button>
    </div>

    <p v-if="modo === 'debe'" class="text-xs text-gray-600">
      La orden queda debiendo <strong>{{ plata(saldo) }}</strong>. Cuando pague, se registra en la orden con "Registrar pago".
    </p>

    <template v-else-if="modo === 'ahora'">
      <div v-for="(p, i) in pagos" :key="p.clave" class="rounded-xl border border-gray-200 bg-white p-3 space-y-2.5">
        <div class="flex items-end gap-2">
          <div class="flex-1 min-w-0">
            <div class="flex items-center justify-between gap-2 mb-1">
              <label class="text-xs font-semibold text-gray-500">¿Cuánto paga?</label>
              <button type="button" @click="usarSaldo(p)"
                class="shrink-0 rounded-full bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-100">Usar saldo</button>
            </div>
            <InputPesos v-model="p.monto" permite-vacio placeholder="Escribe el monto"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>
          <button v-if="pagos.length > 1" type="button" @click="quitarPago(i)" aria-label="Quitar este pago"
            class="w-9 h-9 rounded-lg flex items-center justify-center text-gray-500 hover:bg-gray-100 shrink-0">
            <XMarkIcon class="w-4 h-4" />
          </button>
        </div>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="m in METODOS" :key="m.v" type="button" @click="p.metodo = m.v"
            :class="['px-2.5 py-1.5 rounded-lg text-xs font-semibold border transition-colors',
              p.metodo === m.v ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white border-gray-300 text-gray-700']">{{ m.t }}</button>
        </div>
        <input v-if="p.metodo !== 'efectivo'" v-model="p.referencia" maxlength="100" placeholder="Referencia o número (opcional)"
          class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />

        <div>
          <p class="text-xs font-semibold text-gray-500 mb-1">Comprobante <span class="text-red-500">*</span></p>
          <div class="flex flex-wrap gap-2">
            <div v-for="(f, j) in p.fotos" :key="f.preview" class="relative w-20 h-20">
              <TarjetaPdf v-if="f.file && esPdf(f.file)" :href="f.preview" :nombre="f.file.name" compacta class="!w-20 !h-20" />
              <img v-else :src="f.preview" alt="Comprobante" class="w-20 h-20 object-cover rounded-lg border border-gray-200" />
              <PlayIcon v-if="!f.file" class="absolute inset-0 m-auto w-6 h-6 text-white drop-shadow pointer-events-none" />
              <button type="button" @click="quitarFoto(p, j)" aria-label="Quitar comprobante"
                class="absolute -top-1.5 -right-1.5 bg-red-500 text-white rounded-full p-1 shadow"><XMarkIcon class="w-3 h-3" /></button>
            </div>
            <template v-if="p.fotos.length < 10">
              <label :class="['w-20 h-20 rounded-lg border-2 border-dashed flex flex-col items-center justify-center gap-1 cursor-pointer text-[11px] text-gray-500 hover:border-blue-400',
                              p.fotos.length ? 'border-gray-300' : 'border-amber-300']">
                <IconoS v-if="procesando" class="w-5 h-5" />
                <PhotoIcon v-else class="w-5 h-5" />
                Foto o PDF
                <input type="file" accept="image/*,application/pdf" multiple class="hidden" @change="e => agregarFotos(p, e)" />
              </label>
              <AgregarVideo carpeta="comprobantes"
                class="w-20 h-20 rounded-lg border-2 border-dashed border-gray-300 flex flex-col items-center justify-center gap-1 cursor-pointer text-[11px] text-gray-500 hover:border-blue-400"
                @subido="url => p.fotos.push({ file: null, preview: miniatura(url), url })">Video</AgregarVideo>
            </template>
          </div>
        </div>
      </div>

      <button v-if="pagos.length < 4" type="button" @click="nuevoPago()"
        class="flex items-center gap-1 text-xs font-semibold text-blue-600">
        <PlusIcon class="w-3.5 h-3.5" /> Paga con otro medio también
      </button>

      <div v-if="tiendas.length">
        <label class="block text-xs font-semibold text-gray-500 mb-1">¿En qué tienda se recibe?</label>
        <select v-model="tiendaId" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}{{ t.id === orden.tienda_id ? ' (tienda de la orden)' : '' }}</option>
        </select>
      </div>

      <p v-if="pierdeDescuento" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
        Con ese medio se pierde el descuento por efectivo de <strong>{{ plata(orden.descuento_condicionado) }}</strong>:
        pasa a deber {{ plata(debe) }}. Avísale al cliente.
      </p>

      <div v-if="pagando > 0" class="text-xs space-y-1">
        <p class="flex justify-between text-gray-600"><span>Paga ahora</span><span>{{ plata(pagando) }}</span></p>
        <p :class="['flex justify-between font-semibold', queda <= -1 ? 'text-red-600' : queda >= 1 ? 'text-amber-700' : 'text-green-700']">
          <span>{{ queda <= -1 ? 'Se pasa por' : queda >= 1 ? 'Queda debiendo' : 'Queda a paz y salvo' }}</span>
          <span v-if="Math.abs(queda) >= 1">{{ plata(Math.abs(queda)) }}</span>
        </p>
      </div>
    </template>
  </section>
</template>
