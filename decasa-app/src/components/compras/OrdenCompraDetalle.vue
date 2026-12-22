<script setup>
/**
 * Una orden de compra: qué se pidió, qué ha llegado, qué se ha facturado y si cuadra (ciclo de
 * compras, 2026-12-22). Desde aquí se aprueba, se le manda al proveedor, se recibe, se registra la
 * factura y se cierra o anula. La plata de las facturas se paga en Finanzas → Por pagar.
 */
import { ref, computed, onMounted } from 'vue'
import {
  XMarkIcon, CheckCircleIcon, TruckIcon, DocumentTextIcon, ExclamationTriangleIcon,
  PaperAirplaneIcon, ChartBarIcon, NoSymbolIcon, LockClosedIcon,
} from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { getOrdenCompra, accionOrdenCompra, getPreciosMaterial } from '@/api/compras'
import RecibirOFacturar from './RecibirOFacturar.vue'
import { ESTADOS_OC, pesos, cantidad, fechaCorta, textoParaProveedor, enlaceWhatsApp } from './comprasUtil'

const props = defineProps({
  id:           { type: Number, required: true },
  puedeAprobar: { type: Boolean, default: false },
  puedeRecetas: { type: Boolean, default: false },
})
const emit = defineEmits(['cerrar', 'cambio'])
const toast = useToast()

const oc = ref(null)
const cargando = ref(true)
const trabajando = ref(false)
const hoja = ref(null)          // recibir | factura
const motivo = ref(null)        // { accion, titulo, boton, tono }
const textoMotivo = ref('')
const precios = ref(null)       // { material, compras }

async function cargar() {
  try {
    const { data } = await getOrdenCompra(props.id)
    oc.value = data
  } catch {
    toast.error('No se pudo abrir la orden de compra')
    emit('cerrar')
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

const estado = computed(() => ESTADOS_OC[oc.value?.estado] ?? { texto: oc.value?.estado, clase: 'bg-gray-100 text-gray-600' })
const abierta = computed(() => ['aprobada', 'parcial'].includes(oc.value?.estado))
const hayRecibido = computed(() => oc.value?.items.some(i => i.recibida > 0))
const puedeFacturar = computed(() => oc.value && !['por_aprobar', 'anulada'].includes(oc.value.estado))

function actualizar(data) {
  oc.value = data
  hoja.value = null
  emit('cambio', data)
}

async function hacer(accion, payload = {}, exito = 'Listo') {
  trabajando.value = true
  try {
    const { data } = await accionOrdenCompra(props.id, accion, payload)
    toast.success(exito)
    actualizar(data)
    return true
  } catch (e) {
    const errores = e.response?.data?.errors
    toast.error((errores && Object.values(errores)[0]?.[0]) || e.response?.data?.message || 'No se pudo')
    return false
  } finally {
    trabajando.value = false
  }
}

function pedirMotivo(accion) {
  motivo.value = {
    rechazar: { accion, titulo: 'No aprobar la orden', ayuda: 'Queda anulada y las solicitudes vuelven a Por comprar.', boton: 'No aprobar', tono: 'bg-red-600' },
    anular:   { accion, titulo: 'Anular la orden', ayuda: 'No ha llegado nada. Las solicitudes vuelven a Por comprar.', boton: 'Anular', tono: 'bg-red-600' },
    cerrar:   { accion, titulo: 'Cerrar con lo que llegó', ayuda: 'Lo que falta ya no va a llegar. Lo recibido se queda.', boton: 'Cerrar orden', tono: 'bg-gray-800' },
  }[accion]
  textoMotivo.value = ''
}

async function confirmarMotivo() {
  if (!textoMotivo.value.trim()) { toast.error('Escribe el motivo'); return }
  const m = motivo.value
  if (await hacer(m.accion, { motivo: textoMotivo.value.trim() }, m.accion === 'cerrar' ? 'Orden cerrada' : 'Orden anulada')) motivo.value = null
}

function mandarAlProveedor() {
  const texto = textoParaProveedor(oc.value)
  const tel = oc.value.whatsapp || oc.value.telefono
  if (tel) {
    window.open(enlaceWhatsApp(tel, texto), '_blank')
  } else {
    navigator.clipboard?.writeText(texto)
    toast.info('El proveedor no tiene celular: se copió el texto para mandarlo')
  }
  if (!oc.value.enviada) hacer('enviada', {}, 'Marcada como enviada')
}

async function verPrecios(item) {
  try {
    const { data } = await getPreciosMaterial(item.material_id)
    precios.value = data
  } catch {
    toast.error('No se pudo cargar el historial de precios')
  }
}

function avance(i) {
  return i.cantidad > 0 ? Math.min(100, Math.round(i.recibida / i.cantidad * 100)) : 0
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[94vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100 shrink-0">
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <h3 class="font-bold text-gray-900">{{ oc?.referencia ?? 'Orden de compra' }}</h3>
              <span v-if="oc" :class="['rounded-full px-2 py-0.5 text-xs font-semibold', estado.clase]">{{ estado.texto }}</span>
              <span v-if="oc?.atrasada" class="rounded-full px-2 py-0.5 text-xs font-semibold bg-red-100 text-red-700">Atrasada</span>
            </div>
            <p v-if="oc" class="text-xs text-gray-500 truncate">{{ oc.proveedor }}</p>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div v-if="cargando" class="py-16 flex justify-center"><IconoS class="w-8 h-8 text-blue-500" /></div>

        <div v-else-if="oc" class="overflow-y-auto p-4 space-y-4">
          <!-- Cifras -->
          <div class="grid grid-cols-3 gap-2 text-center">
            <div class="rounded-xl bg-gray-50 p-2">
              <p class="text-[11px] text-gray-500">Total</p>
              <p class="text-sm font-bold text-gray-900 tabular-nums">{{ pesos(oc.total) }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 p-2">
              <p class="text-[11px] text-gray-500">Llegó</p>
              <p class="text-sm font-bold text-gray-900 tabular-nums">{{ oc.pct_recibido }} %</p>
            </div>
            <div class="rounded-xl bg-gray-50 p-2">
              <p class="text-[11px] text-gray-500">Por pagar</p>
              <p :class="['text-sm font-bold tabular-nums', oc.saldo > 0 ? 'text-amber-700' : 'text-gray-900']">{{ pesos(oc.saldo) }}</p>
            </div>
          </div>

          <div class="text-xs text-gray-500 space-y-0.5">
            <p v-if="oc.fecha_entrega">Entregar a más tardar el <strong class="text-gray-700">{{ fechaCorta(oc.fecha_entrega) }}</strong></p>
            <p>{{ oc.dias_credito ? `${oc.dias_credito} días para pagar` : 'De contado' }} · la hizo {{ oc.creada_por }}<template v-if="oc.aprobada_por && oc.estado !== 'por_aprobar'"> · aprobó {{ oc.aprobada_por }}</template></p>
            <p v-if="oc.enviada" class="text-green-700">Ya se le mandó al proveedor</p>
            <p v-if="oc.motivo_cierre" class="text-gray-700">Motivo: {{ oc.motivo_cierre }}</p>
            <p v-if="oc.notas" class="text-gray-600">Notas: {{ oc.notas }}</p>
          </div>

          <!-- No cuadra -->
          <div v-if="oc.avisos?.length" class="rounded-xl bg-amber-50 p-3 space-y-1">
            <p class="flex items-center gap-1.5 text-sm font-semibold text-amber-900"><ExclamationTriangleIcon class="w-4 h-4" /> Revisar</p>
            <p v-for="(a, i) in oc.avisos" :key="i" class="text-xs text-amber-800"><strong>{{ a.descripcion }}:</strong> {{ a.texto }}</p>
          </div>

          <!-- Renglones -->
          <div class="space-y-2">
            <p class="text-xs font-semibold text-gray-500">Qué se pidió</p>
            <div v-for="i in oc.items" :key="i.id" class="rounded-xl border border-gray-200 p-3">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <p class="text-sm font-semibold text-gray-800">{{ i.descripcion }}</p>
                  <p class="text-xs text-gray-500">{{ cantidad(i.cantidad) }} {{ i.unidad || 'und' }} × {{ pesos(i.precio) }}</p>
                </div>
                <p class="text-sm font-semibold text-gray-900 tabular-nums shrink-0">{{ pesos(i.subtotal) }}</p>
              </div>
              <div class="mt-2 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                <div :class="['h-full rounded-full', avance(i) >= 100 ? 'bg-green-500' : 'bg-blue-500']" :style="{ width: avance(i) + '%' }" />
              </div>
              <div class="mt-1.5 flex items-center justify-between gap-2 text-xs text-gray-500">
                <span>Llegó {{ cantidad(i.recibida) }} · facturado {{ cantidad(i.facturada) }}<template v-if="i.precio_facturado !== null && i.precio_facturado !== i.precio"> a {{ pesos(i.precio_facturado) }}</template></span>
                <button v-if="i.material_id" @click="verPrecios(i)" class="flex items-center gap-0.5 font-semibold text-blue-600 shrink-0">
                  <ChartBarIcon class="w-3.5 h-3.5" /> Precios
                </button>
              </div>
            </div>
          </div>

          <!-- Recepciones -->
          <div v-if="oc.recepciones.length" class="space-y-2">
            <p class="text-xs font-semibold text-gray-500">Lo que ha llegado</p>
            <ul class="divide-y divide-gray-100 rounded-xl border border-gray-200">
              <li v-for="r in oc.recepciones" :key="r.id" class="px-3 py-2">
                <p class="text-sm text-gray-800">
                  <strong>{{ fechaCorta(r.fecha) }}</strong> · {{ r.items.length }} {{ r.items.length === 1 ? 'renglón' : 'renglones' }}
                  <span v-if="r.con_factura" class="ml-1 rounded-full bg-green-100 text-green-700 text-xs font-semibold px-2 py-0.5">con factura</span>
                </p>
                <p class="text-xs text-gray-500">Recibió {{ r.recibida_por }}<template v-if="r.notas"> · {{ r.notas }}</template></p>
                <div v-if="r.fotos.length" class="flex gap-1.5 mt-1">
                  <img v-for="f in r.fotos" :key="f" :src="f" class="w-10 h-10 object-cover rounded border border-gray-200" alt="Remisión" data-galeria="remisiones" />
                </div>
              </li>
            </ul>
          </div>

          <!-- Facturas -->
          <div v-if="oc.facturas_lista.length" class="space-y-2">
            <p class="text-xs font-semibold text-gray-500">Facturas del proveedor</p>
            <ul class="divide-y divide-gray-100 rounded-xl border border-gray-200">
              <li v-for="f in oc.facturas_lista" :key="f.id" class="px-3 py-2 flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <p class="text-sm text-gray-800"><strong>{{ f.numero_factura || 'Sin número' }}</strong> · {{ fechaCorta(f.fecha_factura) }}</p>
                  <p class="text-xs" :class="f.estado === 'anulada' ? 'text-red-600' : f.vencida ? 'text-red-600' : 'text-gray-500'">
                    <template v-if="f.estado === 'anulada'">Anulada</template>
                    <template v-else-if="f.estado === 'pagada'">Pagada</template>
                    <template v-else>Debe {{ pesos(f.saldo) }} · vence {{ fechaCorta(f.fecha_vencimiento) }}</template>
                  </p>
                </div>
                <p class="text-sm font-semibold text-gray-900 tabular-nums shrink-0">{{ pesos(f.monto) }}</p>
              </li>
            </ul>
            <p class="text-[11px] text-gray-400">Se pagan en Finanzas → Por pagar.</p>
          </div>
        </div>

        <!-- Acciones -->
        <div v-if="oc && !cargando" class="border-t border-gray-100 p-4 space-y-2 shrink-0">
          <template v-if="oc.estado === 'por_aprobar'">
            <div v-if="puedeAprobar" class="flex gap-2">
              <button @click="pedirMotivo('rechazar')" :disabled="trabajando" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5">No aprobar</button>
              <button @click="hacer('aprobar', {}, 'Orden aprobada')" :disabled="trabajando"
                class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50 flex items-center justify-center gap-1.5">
                <IconoS v-if="trabajando" class="w-4 h-4 text-white" /><CheckCircleIcon v-else class="w-4 h-4" /> Aprobar
              </button>
            </div>
            <p v-else class="text-xs text-amber-800 bg-amber-50 rounded-lg px-3 py-2">Espera que un supervisor la apruebe.</p>
          </template>

          <template v-if="abierta">
            <button @click="mandarAlProveedor" :class="['w-full text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5', oc.enviada ? 'bg-gray-100 text-gray-700' : 'bg-green-600 text-white']">
              <PaperAirplaneIcon class="w-4 h-4" /> {{ oc.enviada ? 'Mandar otra vez al proveedor' : 'Mandar al proveedor' }}
            </button>
            <div class="flex gap-2">
              <button @click="hoja = 'recibir'" class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5">
                <TruckIcon class="w-4 h-4" /> Recibir
              </button>
              <button @click="hoja = 'factura'" class="flex-1 bg-white border border-gray-200 text-gray-700 text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5">
                <DocumentTextIcon class="w-4 h-4" /> Factura
              </button>
            </div>
          </template>
          <button v-else-if="puedeFacturar && oc.estado !== 'por_aprobar'" @click="hoja = 'factura'"
            class="w-full bg-white border border-gray-200 text-gray-700 text-sm font-semibold rounded-lg py-2.5 flex items-center justify-center gap-1.5">
            <DocumentTextIcon class="w-4 h-4" /> Registrar una factura
          </button>

          <div v-if="['por_aprobar', 'aprobada', 'parcial'].includes(oc.estado) && !(oc.estado === 'por_aprobar' && puedeAprobar)" class="flex justify-center gap-4 pt-1">
            <button v-if="hayRecibido" @click="pedirMotivo('cerrar')" class="flex items-center gap-1 text-xs font-semibold text-gray-500 hover:text-gray-800">
              <LockClosedIcon class="w-3.5 h-3.5" /> Cerrar con lo que llegó
            </button>
            <button v-else-if="!oc.facturas" @click="pedirMotivo('anular')" class="flex items-center gap-1 text-xs font-semibold text-gray-500 hover:text-red-600">
              <NoSymbolIcon class="w-3.5 h-3.5" /> Anular
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Motivo -->
    <div v-if="motivo" class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="motivo = null">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md p-4 space-y-3 shadow-xl">
        <div>
          <h3 class="font-bold text-gray-900">{{ motivo.titulo }}</h3>
          <p class="text-xs text-gray-500">{{ motivo.ayuda }}</p>
        </div>
        <textarea v-model="textoMotivo" rows="2" maxlength="200" placeholder="Motivo" aria-label="Motivo"
          class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm resize-none focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <div class="flex gap-2">
          <button @click="motivo = null" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg py-2.5">Volver</button>
          <button @click="confirmarMotivo" :disabled="trabajando" :class="['flex-1 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50', motivo.tono]">{{ motivo.boton }}</button>
        </div>
      </div>
    </div>

    <!-- Historial de precios -->
    <div v-if="precios" class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="precios = null">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[85vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-2 px-4 py-3 border-b border-gray-100">
          <div class="min-w-0">
            <h3 class="font-bold text-gray-900 truncate">{{ precios.material.nombre }}</h3>
            <p class="text-xs text-gray-500">
              Recetas {{ pesos(precios.material.precio) }}<template v-if="precios.material.costo_promedio"> · promedio en bodega {{ pesos(precios.material.costo_promedio) }}</template> por {{ precios.material.unidad || 'und' }}
            </p>
          </div>
          <button @click="precios = null" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>
        <div class="overflow-y-auto p-4">
          <p v-if="!precios.compras.length" class="text-sm text-gray-400 text-center py-6">Todavía no hay facturas de este material.</p>
          <ul v-else class="divide-y divide-gray-100 rounded-xl border border-gray-200">
            <li v-for="(c, n) in precios.compras" :key="n" class="px-3 py-2 flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="text-sm text-gray-800 truncate">{{ c.proveedor || 'Proveedor' }}</p>
                <p class="text-xs text-gray-500">{{ fechaCorta(c.fecha) }}<template v-if="c.oc"> · {{ c.oc }}</template> · {{ cantidad(c.cantidad) }} {{ precios.material.unidad || 'und' }}</p>
              </div>
              <div class="text-right shrink-0">
                <p class="text-sm font-semibold text-gray-900 tabular-nums">{{ pesos(c.precio) }}</p>
                <p v-if="precios.compras[n + 1] && precios.compras[n + 1].precio" :class="['text-xs font-semibold tabular-nums', c.precio > precios.compras[n + 1].precio ? 'text-red-600' : c.precio < precios.compras[n + 1].precio ? 'text-green-700' : 'text-gray-400']">
                  {{ c.precio === precios.compras[n + 1].precio ? 'igual' : ((c.precio > precios.compras[n + 1].precio ? '+' : '') + String(Math.round((c.precio / precios.compras[n + 1].precio - 1) * 1000) / 10).replace('.', ',') + ' %') }}
                </p>
              </div>
            </li>
          </ul>
        </div>
      </div>
    </div>
  </Teleport>

  <RecibirOFacturar v-if="hoja && oc" :oc="oc" :modo="hoja" :puede-recetas="puedeRecetas" @cerrar="hoja = null" @listo="actualizar" />
</template>
