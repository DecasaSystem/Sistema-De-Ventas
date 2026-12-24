<script setup>
/**
 * El comprobante de pago de bonificaciones: se ve como va a salir en papel, se
 * imprime para que firmen quien paga y quien recibe, y se puede guardar en PDF
 * (usuario, 2026-12-24).
 *
 * El HTML llega hecho del servidor (`GET /comisiones/comprobante`), el mismo
 * del PDF: aquí no se arma ni se suma nada. Con `fecha` es lo que ya se le
 * pagó ese día; sin ella, lo que se le va a pagar de los meses que se marquen.
 */
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { XMarkIcon, PrinterIcon, ArrowDownTrayIcon } from '@heroicons/vue/24/outline'
import api from '@/api'
import IconoS from '@/components/common/IconoS.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import { useToast } from '@/composables/useToast'
import { descargarPdf } from '@/utils/compartirPdf'

const props = defineProps({
  vendedorId: { type: Number, required: true },
  nombre:     { type: String, default: '' },
  meses:      { type: Array, default: () => [] },   // vacío = todos
  fecha:      { type: String, default: null },
  foto:       { type: String, default: null },       // la cuenta que ya hizo Listas
  puedePagar: { type: Boolean, default: false },
  pagando:    { type: Boolean, default: false },
})
const emit = defineEmits(['cerrar', 'pagar', 'foto'])
const toast = useToast()

const html      = ref('')
const persona   = ref(null)
const marcados  = ref([...props.meses])
const conOrdenes = ref(false)
const cargando  = ref(false)
const error     = ref('')
const bajando   = ref(false)
let foto   = props.foto
let pedido = 0

const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto',
  'septiembre', 'octubre', 'noviembre', 'diciembre']
const nombreMes = (m) => `${MESES[Number(m.slice(5)) - 1]} ${m.slice(0, 4)}`

/** Los meses que tiene por pagar, con lo que se entrega de cada uno. */
const opciones = computed(() => {
  const porMes = {}
  for (const b of persona.value?.bloques ?? []) {
    porMes[b.mes] ??= { mes: b.mes, entregar: 0, atrasada: false }
    porMes[b.mes].entregar += Number(b.entregar) || 0
    porMes[b.mes].atrasada ||= b.atrasada
  }
  return Object.values(porMes).sort((a, b) => a.mes.localeCompare(b.mes))
})

/** Meses más viejos que quedaron sin marcar: el sistema no deja registrar el pago saltándoselos. */
const saltados = computed(() => {
  const ultimo = [...marcados.value].sort().at(-1) ?? ''
  return opciones.value.filter(o => o.mes < ultimo && !marcados.value.includes(o.mes))
})

const parametros = () => ({
  vendedor_id: props.vendedorId,
  ...(props.fecha ? { fecha: props.fecha } : {}),
  ...(foto ? { foto } : {}),
  ...(marcados.value.length ? { meses: [...marcados.value].sort().join(',') } : {}),
  ...(conOrdenes.value ? { ordenes: 1 } : {}),
})

async function cargar() {
  const este = ++pedido
  cargando.value = true
  error.value = ''
  try {
    const { data } = await api.get('/comisiones/comprobante', { params: parametros() })
    if (este !== pedido) return
    html.value = data.html
    foto = data.foto ?? null
    if (foto) emit('foto', foto)   // si la de Listas ya no servía, la próxima persona usa esta
    persona.value = data.persona ?? null
    marcados.value = data.meses
  } catch (e) {
    if (este !== pedido) return
    html.value = ''
    error.value = e.response?.data?.error || 'No se pudo hacer el comprobante. Intenta de nuevo.'
  } finally {
    if (este === pedido) cargando.value = false
  }
}

function marcar(mes) {
  const quedan = marcados.value.includes(mes) ? marcados.value.filter(m => m !== mes) : [...marcados.value, mes]
  if (!quedan.length) return toast.info('Deja marcado al menos un mes')
  marcados.value = quedan
  cargar()
}

// La hoja mide lo de una carta (816 px) y se achica entera para que quepa: así
// en el celular se ve igual que en el papel, y no con las columnas apretadas.
const ANCHO_CARTA = 816
const marco = ref(null)
const caja  = ref(null)
const anchoCaja = ref(ANCHO_CARTA)
const MEDIA_HOJA = 528   // todo va en la mitad de arriba de la carta
const alto  = ref(MEDIA_HOJA)
const escala = computed(() => Math.min(1, anchoCaja.value / ANCHO_CARTA))
const observador = new ResizeObserver(([e]) => {
  // En el cuadro siguiente: cambiar el tamaño dentro del aviso vuelve a dispararlo.
  requestAnimationFrame(() => { anchoCaja.value = e.contentRect.width || ANCHO_CARTA })
})

function medir() {
  const doc = marco.value?.contentDocument
  if (doc?.body) alto.value = Math.max(MEDIA_HOJA, doc.body.scrollHeight)
}

function imprimir() {
  const ventana = marco.value?.contentWindow
  if (!ventana) return
  ventana.focus()
  ventana.print()
}

async function bajarPdf() {
  bajando.value = true
  try {
    const { data } = await api.get('/comisiones/comprobante', { params: { ...parametros(), pdf: 1 }, responseType: 'blob' })
    descargarPdf(data, `Comprobante bonificaciones ${props.nombre} ${[...marcados.value].sort().join(' ')}.pdf`)
  } catch {
    toast.error('No se pudo hacer el PDF')
  } finally {
    bajando.value = false
  }
}

function pagar() {
  emit('pagar', { persona: persona.value, bloques: persona.value.bloques.filter(b => marcados.value.includes(b.mes)) })
}

const alTeclado = (e) => { if (e.key === 'Escape') emit('cerrar') }

onMounted(() => {
  observador.observe(caja.value)
  window.addEventListener('keydown', alTeclado)
  cargar()
})
onBeforeUnmount(() => {
  observador.disconnect()
  window.removeEventListener('keydown', alTeclado)
})
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white w-full sm:max-w-3xl rounded-t-2xl sm:rounded-2xl flex flex-col max-h-[94dvh]" role="dialog" aria-modal="true" aria-label="Comprobante de pago">
        <div class="flex items-start justify-between gap-2 px-4 pt-4 pb-2">
          <div class="min-w-0">
            <h3 class="text-base font-bold text-gray-800">Comprobante de pago</h3>
            <p class="text-xs text-gray-500 truncate">{{ nombre }}</p>
          </div>
          <button type="button" @click="emit('cerrar')" class="w-8 h-8 -mr-1 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="flex-1 min-h-0 overflow-y-auto px-4 pb-3 space-y-3">
          <!-- Qué meses se van a pagar -->
          <div v-if="opciones.length > 1">
            <p class="text-xs font-semibold text-gray-600 mb-1.5">Meses que se pagan</p>
            <div class="flex flex-wrap gap-2">
              <button
                v-for="o in opciones"
                :key="o.mes"
                type="button"
                role="checkbox"
                :aria-checked="marcados.includes(o.mes)"
                @click="marcar(o.mes)"
                :class="['text-left rounded-xl border px-3 py-1.5 transition-colors',
                  marcados.includes(o.mes) ? 'border-blue-600 bg-blue-50 text-blue-800' : 'border-gray-200 text-gray-500 hover:bg-gray-50']"
              >
                <span class="block text-xs font-semibold capitalize">{{ nombreMes(o.mes) }}</span>
                <span class="block text-[11px]"><MoneyDisplay :amount="o.entregar" /><template v-if="o.atrasada"> · atrasada</template></span>
              </button>
            </div>
            <p v-if="saltados.length" class="text-xs text-amber-700 mt-2 leading-snug">
              Sin marcar {{ saltados.map(o => nombreMes(o.mes)).join(' y ') }}, que es más viejo. El comprobante se puede imprimir,
              pero el pago se registra del mes más viejo al más nuevo: para registrarlo hay que incluirlo.
            </p>
          </div>

          <label class="flex items-center gap-2 text-xs text-gray-600 w-fit">
            <input type="checkbox" v-model="conOrdenes" @change="cargar" class="rounded" />
            Incluir la lista de órdenes de cada mes
          </label>

          <!-- La hoja, como sale en papel -->
          <div ref="caja" class="relative">
            <div v-if="error" class="text-center py-14 text-sm text-gray-500">{{ error }}</div>
            <div
              v-else-if="html"
              :class="['papel border border-gray-200 overflow-hidden transition-opacity', cargando ? 'opacity-40' : '']"
              :style="{ width: `${ANCHO_CARTA * escala}px`, height: `${alto * escala}px`, margin: '0 auto' }"
            >
              <iframe
                ref="marco"
                :srcdoc="html"
                title="Vista previa del comprobante"
                sandbox="allow-same-origin allow-modals"
                @load="medir"
                :style="{ width: `${ANCHO_CARTA}px`, height: `${alto}px`, transform: `scale(${escala})`, transformOrigin: '0 0', border: 0 }"
              />
            </div>
            <div v-if="cargando" class="flex justify-center" :class="html ? 'absolute inset-x-0 top-24' : 'py-14'">
              <IconoS class="w-8 h-8 text-blue-600" />
            </div>
          </div>
        </div>

        <div class="border-t border-gray-100 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] space-y-2">
          <div class="flex gap-2">
            <button
              type="button" @click="bajarPdf" :disabled="cargando || !html || bajando"
              class="flex-1 flex items-center justify-center gap-1.5 border border-gray-200 text-gray-700 hover:bg-gray-50 disabled:opacity-50 rounded-lg py-2.5 text-xs font-semibold"
            ><ArrowDownTrayIcon class="w-4 h-4" /> {{ bajando ? 'Haciendo…' : 'Descargar PDF' }}</button>
            <button
              type="button" @click="imprimir" :disabled="cargando || !html"
              class="flex-1 flex items-center justify-center gap-1.5 bg-blue-600 hover:bg-blue-700 disabled:opacity-50 text-white rounded-lg py-2.5 text-xs font-semibold"
            ><PrinterIcon class="w-4 h-4" /> Imprimir</button>
          </div>
          <button
            v-if="!fecha && puedePagar && persona && !saltados.length"
            type="button" @click="pagar" :disabled="cargando || pagando"
            class="w-full border border-green-600 text-green-700 hover:bg-green-50 disabled:opacity-50 rounded-lg py-2.5 text-xs font-semibold"
          >{{ pagando ? 'Pagando…' : `Registrar el pago ${opciones.length > 1 ? 'de lo marcado' : ''}` }}</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
