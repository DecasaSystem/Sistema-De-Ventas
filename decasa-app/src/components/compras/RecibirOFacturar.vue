<script setup>
/**
 * Recibir mercancía de una orden de compra (con o sin la factura) o registrar la factura que llegó
 * después (ciclo de compras, 2026-12-22). La factura queda como la cuenta por pagar de Finanzas.
 * Si el servidor dice que no cuadra (409, precio o cantidad), se muestran las diferencias y se
 * puede guardar igual: el proveedor manda lo que manda, pero que se sepa.
 */
import { ref, computed } from 'vue'
import { XMarkIcon, ExclamationTriangleIcon, CameraIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import { useToast } from '@/composables/useToast'
import { hoyBogota } from '@/utils/fechas'
import { subirFoto } from '@/utils/subirFoto'
import { recibirOrdenCompra, facturaOrdenCompra } from '@/api/compras'
import { pesos, cantidad, numero, fechaCorta } from './comprasUtil'

const props = defineProps({
  oc:           { type: Object, required: true },
  modo:         { type: String, default: 'recibir' },   // recibir | factura
  puedeRecetas: { type: Boolean, default: false },
})
const emit = defineEmits(['cerrar', 'listo'])
const toast = useToast()

const esRecibir = props.modo === 'recibir'

// Recibir: lo que falta por llegar. Factura: lo que llegó y no se ha facturado (o lo pedido).
const lineas = ref(props.oc.items.map(i => {
  const sugerida = esRecibir ? i.falta : Math.max(0, i.recibida - i.facturada) || Math.max(0, i.cantidad - i.facturada)
  return { id: i.id, descripcion: i.descripcion, unidad: i.unidad || 'und', pactado: i.precio, material_id: i.material_id,
           lleva_existencias: i.lleva_existencias, falta: i.falta, cant: sugerida > 0 ? String(+sugerida.toFixed(2)) : '',
           precio: Math.round(i.precio), recetas: false }
}))

const conFactura  = ref(!esRecibir)
const fecha       = ref(hoyBogota())
const numeroFact  = ref('')
const fechaFact   = ref(hoyBogota())
const deContado   = ref(props.oc.dias_credito === 0)
const metodo      = ref('efectivo')
const fotos       = ref([])
const notas       = ref('')
const subiendo    = ref(false)
const guardando   = ref(false)
const diferencias = ref([])

const vence = computed(() => {
  if (deContado.value) return fechaFact.value
  const d = new Date(fechaFact.value + 'T12:00:00')
  d.setDate(d.getDate() + (Number(props.oc.dias_credito) || 0))
  return d.toISOString().slice(0, 10)
})
const totalFactura = computed(() => lineas.value.reduce((s, l) => s + numero(l.cant) * (Number(l.precio) || 0), 0))

async function onFoto(e) {
  const file = (e.target.files || [])[0]
  if (!file) return
  subiendo.value = true
  try {
    const url = await subirFoto(file, 'compras')
    if (url) fotos.value.push(url)
    else toast.error('No se pudo subir la foto')
  } catch {
    toast.error('No se pudo subir la foto')
  } finally {
    subiendo.value = false
    e.target.value = ''
  }
}

async function guardar(confirmar = false) {
  const conCant = lineas.value.filter(l => numero(l.cant) > 0)
  if (!conCant.length) { toast.error(esRecibir ? 'Escribe cuánto llegó' : 'Escribe cuánto cobra la factura'); return }

  const factura = {
    numero_factura: numeroFact.value.trim() || null,
    fecha_factura: fechaFact.value,
    de_contado: deContado.value,
    metodo_pago: deContado.value ? metodo.value : null,
    comprobante_fotos: fotos.value.length ? fotos.value : null,
    actualizar_precios: lineas.value.filter(l => l.recetas && l.material_id).map(l => l.id),
  }
  guardando.value = true
  try {
    let res
    if (esRecibir) {
      res = await recibirOrdenCompra(props.oc.id, {
        fecha: fecha.value, notas: notas.value.trim() || null,
        fotos: !conFactura.value && fotos.value.length ? fotos.value : null,
        items: conCant.map(l => ({ orden_compra_item_id: l.id, cantidad: numero(l.cant) })),
        con_factura: conFactura.value,
        confirmar_diferencias: confirmar,
        ...(conFactura.value ? { factura: { ...factura, precios: Object.fromEntries(conCant.map(l => [l.id, Number(l.precio) || 0])) } } : {}),
      })
    } else {
      res = await facturaOrdenCompra(props.oc.id, {
        ...factura, notas: notas.value.trim() || null, confirmar_diferencias: confirmar,
        items: conCant.map(l => ({ orden_compra_item_id: l.id, cantidad: numero(l.cant), precio: Number(l.precio) || 0 })),
      })
    }
    toast.success(esRecibir ? 'Recibido: entró a las existencias' : 'Factura registrada en Por pagar')
    emit('listo', res.data)
  } catch (e) {
    if (e.response?.status === 409 && e.response.data?.diferencias) {
      diferencias.value = e.response.data.diferencias
    } else {
      const errores = e.response?.data?.errors
      toast.error((errores && Object.values(errores)[0]?.[0]) || e.response?.data?.message || 'No se pudo guardar')
    }
  } finally {
    guardando.value = false
  }
}

const campo = 'w-full rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[94vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100 shrink-0">
          <div class="min-w-0">
            <h3 class="font-bold text-gray-900 truncate">{{ esRecibir ? 'Recibir mercancía' : 'Factura del proveedor' }}</h3>
            <p class="text-xs text-gray-500 truncate">{{ oc.referencia }} · {{ oc.proveedor }}</p>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <!-- No cuadra -->
        <div v-if="diferencias.length" class="overflow-y-auto p-4 space-y-3">
          <div class="flex items-start gap-2 rounded-xl bg-amber-50 p-3">
            <ExclamationTriangleIcon class="w-5 h-5 text-amber-600 shrink-0" />
            <div>
              <p class="text-sm font-semibold text-amber-900">La factura no cuadra con la orden</p>
              <p class="text-xs text-amber-800">Revísala con el proveedor. Si así es, guárdala igual: queda anotado.</p>
            </div>
          </div>
          <ul class="divide-y divide-gray-100 rounded-xl border border-gray-200">
            <li v-for="(d, i) in diferencias" :key="i" class="px-3 py-2">
              <p class="text-sm font-semibold text-gray-800">{{ d.descripcion }}</p>
              <p class="text-xs text-gray-600">{{ d.texto }}</p>
            </li>
          </ul>
          <div class="flex gap-2">
            <button @click="diferencias = []" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5">Corregir</button>
            <button @click="guardar(true)" :disabled="guardando" class="flex-1 bg-amber-600 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50 flex items-center justify-center gap-1.5">
              <IconoS v-if="guardando" class="w-4 h-4 text-white" /> Guardar igual
            </button>
          </div>
        </div>

        <template v-else>
          <div class="overflow-y-auto p-4 space-y-4">
            <label v-if="esRecibir" class="block">
              <span class="block text-xs font-semibold text-gray-500 mb-1">¿Cuándo llegó?</span>
              <input v-model="fecha" type="date" :max="hoyBogota()" :class="campo" />
            </label>

            <!-- Renglones -->
            <div class="space-y-2">
              <p class="text-xs font-semibold text-gray-500">{{ esRecibir ? '¿Cuánto llegó de cada cosa?' : '¿Qué cobra la factura?' }}</p>
              <div v-for="l in lineas" :key="l.id" class="rounded-xl border border-gray-200 p-3 space-y-2">
                <div class="flex items-start justify-between gap-2">
                  <p class="text-sm font-semibold text-gray-800 min-w-0">{{ l.descripcion }}</p>
                  <span v-if="l.lleva_existencias" class="shrink-0 rounded-full bg-green-100 text-green-700 text-xs font-semibold px-2 py-0.5">Existencias</span>
                </div>
                <p class="text-xs text-gray-500">
                  Pactado {{ pesos(l.pactado) }} por {{ l.unidad }}<template v-if="esRecibir"> · faltan {{ cantidad(l.falta) }}</template>
                </p>
                <div :class="['grid gap-2', conFactura ? 'grid-cols-2' : 'grid-cols-1']">
                  <label class="block min-w-0">
                    <span class="block text-[11px] text-gray-500 mb-0.5">{{ esRecibir ? 'Llegaron' : 'Cobra' }} ({{ l.unidad }})</span>
                    <input v-numero="'decimal'" v-model="l.cant" placeholder="0" :class="[campo, 'text-right']" />
                  </label>
                  <label v-if="conFactura" class="block min-w-0">
                    <span class="block text-[11px] text-gray-500 mb-0.5">Precio de la factura c/u</span>
                    <InputPesos v-model="l.precio" :class="[campo, 'text-right', Number(l.precio) !== Math.round(l.pactado) ? 'border-amber-300' : '']" />
                  </label>
                </div>
                <label v-if="conFactura && l.material_id && puedeRecetas" class="flex items-start gap-2 text-xs text-gray-600">
                  <input v-model="l.recetas" type="checkbox" class="mt-0.5 rounded" />
                  <span>Poner {{ pesos(l.precio) }} en Costos (se recalculan las recetas que lo usan)</span>
                </label>
              </div>
            </div>

            <!-- Factura -->
            <label v-if="esRecibir" class="flex items-center justify-between gap-3 rounded-xl border border-gray-200 px-3 py-2.5 cursor-pointer">
              <span>
                <span class="block text-sm font-semibold text-gray-800">Llegó con la factura</span>
                <span class="block text-xs text-gray-500">Entra al precio de la factura y queda en Por pagar</span>
              </span>
              <input v-model="conFactura" type="checkbox" class="rounded w-5 h-5" />
            </label>

            <div v-if="conFactura" class="space-y-3">
              <div class="grid grid-cols-2 gap-3">
                <label class="block">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">N.º de factura</span>
                  <input v-model="numeroFact" :class="campo" placeholder="FE-1234" />
                </label>
                <label class="block">
                  <span class="block text-xs font-semibold text-gray-500 mb-1">Fecha de la factura</span>
                  <input v-model="fechaFact" type="date" :max="hoyBogota()" :class="campo" />
                </label>
              </div>
              <label class="flex items-center justify-between gap-3 rounded-xl border border-gray-200 px-3 py-2.5 cursor-pointer">
                <span>
                  <span class="block text-sm font-semibold text-gray-800">Se pagó de contado</span>
                  <span class="block text-xs text-gray-500">{{ deContado ? 'Queda pagada en Finanzas' : `Vence el ${fechaCorta(vence)} (${oc.dias_credito || 0} días)` }}</span>
                </span>
                <input v-model="deContado" type="checkbox" class="rounded w-5 h-5" />
              </label>
              <div v-if="deContado" class="flex gap-1.5 flex-wrap" role="radiogroup" aria-label="Cómo se pagó">
                <button v-for="m in ['efectivo', 'transferencia', 'tarjeta', 'otro']" :key="m" type="button" role="radio" :aria-checked="metodo === m"
                  @click="metodo = m"
                  :class="['rounded-full px-3 py-1 text-xs font-semibold capitalize', metodo === m ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']">{{ m }}</button>
              </div>
              <div class="flex items-center justify-between rounded-xl bg-gray-50 px-3 py-2">
                <span class="text-xs text-gray-500">Total de la factura</span>
                <span class="text-base font-bold text-gray-900 tabular-nums">{{ pesos(totalFactura) }}</span>
              </div>
            </div>

            <!-- Fotos -->
            <div>
              <span class="block text-xs font-semibold text-gray-500 mb-1">{{ conFactura ? 'Foto de la factura' : 'Foto de la remisión (opcional)' }}</span>
              <div class="flex gap-2 flex-wrap">
                <img v-for="f in fotos" :key="f" :src="f" class="w-16 h-16 object-cover rounded-lg border border-gray-200" alt="Foto" />
                <label class="w-16 h-16 rounded-lg border-2 border-dashed border-gray-200 flex items-center justify-center text-gray-400 cursor-pointer">
                  <input type="file" accept="image/*" capture="environment" class="hidden" @change="onFoto" />
                  <IconoS v-if="subiendo" class="w-5 h-5 text-blue-500" />
                  <CameraIcon v-else class="w-6 h-6" />
                </label>
              </div>
            </div>

            <label class="block">
              <span class="block text-xs font-semibold text-gray-500 mb-1">Notas</span>
              <textarea v-model="notas" rows="2" :class="[campo, 'resize-none']" placeholder="Llegó una lámina rayada…" />
            </label>
          </div>

          <div class="border-t border-gray-100 p-4 shrink-0">
            <button @click="guardar(false)" :disabled="guardando || subiendo"
              class="w-full bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50 flex items-center justify-center gap-1.5">
              <IconoS v-if="guardando" class="w-4 h-4 text-white" />
              <CheckCircleIcon v-else class="w-4 h-4" />
              {{ guardando ? 'Guardando…' : (esRecibir ? 'Registrar lo que llegó' : 'Registrar factura') }}
            </button>
          </div>
        </template>
      </div>
    </div>
  </Teleport>
</template>
