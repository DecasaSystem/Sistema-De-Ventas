<script setup>
import IconoS from '@/components/common/IconoS.vue'
import { diaSinHora } from '@/utils/fechas'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { nombreEmpresa } from '@/utils/textosNegocio'
import { listasEmbudo, MOTIVOS_FABRICA } from '@/utils/listasEmbudo'
import { ref, onMounted, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from '@/composables/useToast'
import { descuentoDelItem, formatPct } from '@/utils/descuentos'
import {
  getCotizacion, cambiarEstadoCotizacion, eliminarCotizacion,
  descargarPdfCotizacion, enviarCotizacionEmail,
} from '@/api/cotizaciones'
import { urlWhatsapp, tieneWhatsapp } from '@/utils/whatsapp'
import { confirmar } from '@/composables/useConfirmar'
import { getReceptores, crearConsulta, getConsultas } from '@/api/consultas'
import {
  DocumentArrowDownIcon, PaperAirplaneIcon, CheckCircleIcon,
  XCircleIcon, TrashIcon, ClockIcon,
  EnvelopeIcon, ChatBubbleLeftRightIcon, CurrencyDollarIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'

const route  = useRoute()
const router = useRouter()
const toast  = useToast()

const cotizacion = ref(null)
const loading    = ref(true)
const guardando  = ref(false)

const esActiva = computed(() =>
  ['abierta', 'enviada'].includes(cotizacion.value?.cotizacion_estado)
)

// ── Consulta de costo ────────────────────────────────────────────────────────
// Lo que va sin precio se le pregunta a un supervisor o al ebanista. Cuando
// responde, ese precio entra directo en la cotización y en el PDF: aquí no hay
// nada que el cliente tenga que aceptar todavía.
const consulta = ref(null)

async function cargarConsulta() {
  try {
    const { data } = await getConsultas()
    consulta.value = (data ?? []).find(c => c.orden_id === Number(route.params.id)) ?? null
  } catch {
    consulta.value = null
  }
}

async function cargar() {
  loading.value = true
  try {
    const { data } = await getCotizacion(route.params.id)
    cotizacion.value = data
    await cargarConsulta()
  } catch {
    toast.error('No se pudo cargar la cotización.')
  } finally {
    loading.value = false
  }
}

/** Ítems que todavía no tienen precio: son los que hay que preguntar. */
const itemsSinPrecio = computed(() =>
  (cotizacion.value?.items ?? []).filter(i => i.es_personalizado && !Number(i.precio_unitario))
)

const receptores        = ref([])
const showPedirCosto    = ref(false)
const receptorId        = ref(null)
const notasCosto        = ref('')
const pidiendoCosto     = ref(false)

async function abrirPedirCosto() {
  if (!receptores.value.length) {
    try {
      const { data } = await getReceptores()
      receptores.value = data
    } catch { receptores.value = [] }
  }
  receptorId.value = null
  notasCosto.value = ''
  showPedirCosto.value = true
}

async function pedirCosto() {
  if (!receptorId.value) return
  pidiendoCosto.value = true
  try {
    await crearConsulta({
      orden_id:          cotizacion.value.id,
      asignado_a_id:     receptorId.value,
      notas_adicionales: notasCosto.value.trim() || null,
    })
    toast.success('Consulta de costo enviada.')
    showPedirCosto.value = false
    await cargar()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo enviar la consulta.')
  } finally {
    pidiendoCosto.value = false
  }
}

// El PDF lo arma el servidor y tarda; eliminar navega a otra pantalla. En los
// dos casos el usuario se queda mirando un botón que no reacciona.
const descargandoPdf = ref(false)
const borrando       = ref(false)

async function descargarPdf() {
  if (descargandoPdf.value) return
  descargandoPdf.value = true
  try {
    const response = await descargarPdfCotizacion(cotizacion.value.id)
    const blob = new Blob([response.data], { type: 'application/pdf' })
    const url  = window.URL.createObjectURL(blob)
    window.open(url, '_blank')
    setTimeout(() => window.URL.revokeObjectURL(url), 5000)
  } catch {
    toast.error('Error al descargar el PDF.')
  } finally {
    descargandoPdf.value = false
  }
}

// ── Enviarla al cliente: por correo o por WhatsApp ──────────────────────────
// El correo es opcional en todo el módulo, así que casi siempre solo hay
// teléfono. Se ofrecen los dos caminos y se usa el que el cliente haya dejado.
const emailDestino  = computed(() =>
  cotizacion.value?.cliente?.email || cotizacion.value?.contacto_email || ''
)
const telefonoDestino = computed(() =>
  cotizacion.value?.cliente?.telefono || cotizacion.value?.contacto_telefono || ''
)
const puedeWhatsapp = computed(() => tieneWhatsapp(telefonoDestino.value))

const mostrarEmailManual = ref(false)
const emailManual        = ref('')
const enviandoEmail      = ref(false)

/** El mensaje que va escrito al abrir WhatsApp. */
const mensajeWhatsapp = computed(() => {
  const c = cotizacion.value
  if (!c) return ''

  const pesos = v => '$' + new Intl.NumberFormat('es-CO').format(Math.round(Number(v) || 0))
  const lineas = (c.items ?? []).map(i => {
    const nombre = i.producto?.nombre ?? i.nombre_custom ?? 'Producto'
    return `• ${nombre} x${i.cantidad} — ${pesos(i.cantidad * i.precio_unitario)}`
  })

  const partes = [
    `Hola! Te comparto la cotización ${c.cotizacion_ref ?? ''} de ${nombreEmpresa()}.`,
    '',
    ...lineas,
    ...(Number(c.costo_envio) > 0 ? [`• Flete (envío) — ${pesos(c.costo_envio)}`] : []),
    '',
    `Total: ${pesos(c.valor_total)}`,
  ]

  if (c.cotizacion_valida_hasta) {
    const f = diaSinHora(c.cotizacion_valida_hasta).toLocaleDateString('es-CO')
    partes.push(`Válida hasta el ${f}.`)
  }
  partes.push('', 'Cualquier duda me escribes.')

  return partes.join('\n')
})

function abrirWhatsapp() {
  const url = urlWhatsapp(telefonoDestino.value, mensajeWhatsapp.value)
  if (!url) {
    toast.error('El teléfono no sirve para WhatsApp.')
    return
  }
  window.open(url, '_blank', 'noopener')
  // Mandarla es lo que la vuelve "enviada": ya salió para el cliente
  if (cotizacion.value?.cotizacion_estado === 'abierta') marcar('enviada')
}

async function enviarPorEmail() {
  const destino = emailManual.value.trim() || emailDestino.value
  if (!destino) {
    mostrarEmailManual.value = true
    return
  }
  enviandoEmail.value = true
  try {
    const { data } = await enviarCotizacionEmail(cotizacion.value.id, emailManual.value.trim() || undefined)
    toast.success(data.message ?? 'Cotización enviada.')
    mostrarEmailManual.value = false
    emailManual.value = ''
    await cargar()
    if (cotizacion.value?.cotizacion_estado === 'abierta') marcar('enviada')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo enviar el correo.')
    if (e.response?.status === 422) mostrarEmailManual.value = true
  } finally {
    enviandoEmail.value = false
  }
}

async function marcar(estado, motivo = null) {
  guardando.value = true
  try {
    await cambiarEstadoCotizacion(cotizacion.value.id, {
      cotizacion_estado: estado,
      motivo_perdida:    motivo,
      ...(estado === 'perdida' ? { motivo_lista: motivoLista.value } : {}),
    })
    toast.success(estado === 'enviada' ? 'Marcada como enviada.' : 'Marcada como perdida.')
    showPerdida.value = false
    await cargar()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo actualizar.')
  } finally {
    guardando.value = false
  }
}

// ── Marcar perdida ────────────────────────────────────────────────────────────
// El motivo se escoge de la lista de Gestión → Ajustes y es obligatorio
// (embudo, usuario 2026-12-23): así Reportes → Tablero dice por qué se pierden.
// Lo escrito debajo es un detalle opcional.
const showPerdida  = ref(false)
const motivoPerdida = ref('')
const motivoLista   = ref('')
const motivosPerdida = ref(MOTIVOS_FABRICA)
listasEmbudo().then(l => { motivosPerdida.value = l.motivos })

// ── Pasar a orden ────────────────────────────────────────────────────────────
// Se hace en Nueva orden con la cotización cargada (usuario, 2026-12-03): así
// la orden pide y guarda lo mismo que cualquier venta (cliente, dirección,
// anexo firmado aquí o a distancia, anticipo en dos medios, comprobantes,
// venta compartida, se lo lleva ahora) y antes de crearla se ve el resumen
// completo. Antes este modal pedía solo una parte y lo demás se perdía.
function abrirConvertir() {
  router.push({ name: 'nueva-orden', query: { cotizacion: cotizacion.value.id } })
}

async function borrar() {
  if (!await confirmar('¿Eliminar esta cotización? No afecta inventario ni ventas.', { boton: 'Eliminar', tono: 'peligro' })) return
  if (borrando.value) return
  borrando.value = true
  try {
    await eliminarCotizacion(cotizacion.value.id)
    toast.success('Cotización eliminada.')
    router.push({ name: 'cotizaciones' })
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo eliminar.')
    borrando.value = false
  }
}

function formatMoney(val) {
  return new Intl.NumberFormat('es-CO', {
    style: 'currency', currency: 'COP', maximumFractionDigits: 0,
  }).format(val ?? 0)
}

function formatFecha(str) {
  if (!str) return '—'
  return new Date(str).toLocaleDateString('es-CO', { day: '2-digit', month: 'long', year: 'numeric' })
}

onMounted(cargar)
</script>

<template>
  <div class="p-4 pantalla space-y-3 pb-8">

    <!-- Header -->
    <div class="flex items-center gap-3">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800 flex-1">
        {{ cotizacion?.cotizacion_ref ?? 'Cotización' }}
      </h2>
    </div>

    <AppSpinner v-if="loading" />

    <template v-else-if="cotizacion">

      <!-- Lo que se viene a mirar: de quién es, cuánto vale y si aceptó (2026-12-24). -->
      <div class="bg-white rounded-xl shadow-sm p-4 flex flex-wrap items-center justify-between gap-x-8 gap-y-3">
        <div class="min-w-0">
          <p class="text-base font-bold text-gray-800">{{ cotizacion.contacto_display }}</p>
          <p class="text-sm text-gray-600">{{ [cotizacion.tienda?.nombre, cotizacion.vendedor?.nombre].filter(Boolean).join(' · ') }}</p>
        </div>
        <div>
          <p class="text-xs text-gray-500">Precio total</p>
          <p class="text-xl font-bold text-gray-800 tabular-nums">{{ formatMoney(cotizacion.valor_total) }}</p>
          <p v-if="itemsSinPrecio.length" class="text-xs text-amber-700">Falta el precio de {{ itemsSinPrecio.length }}</p>
        </div>
        <button
          v-if="esActiva"
          @click="abrirConvertir"
          class="w-full sm:w-auto sm:px-5 py-3 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl font-semibold text-sm flex items-center justify-center gap-1.5 transition-colors"
        >
          <CheckCircleIcon class="w-4 h-4" />
          El cliente aceptó — convertir en orden
        </button>
      </div>

      <div class="dos-columnas">
      <div class="columna">
      <!-- Estado -->
      <div
        v-if="cotizacion.cotizacion_estado === 'convertida'"
        class="bg-emerald-50 border border-emerald-200 rounded-xl p-3 flex items-start gap-2"
      >
        <CheckCircleIcon class="w-5 h-5 text-emerald-600 flex-shrink-0" />
        <div>
          <p class="text-sm font-semibold text-emerald-800">Convertida en orden</p>
          <p class="text-xs text-emerald-600">
            Es la orden #{{ cotizacion.numero_orden }}.
            <button
              @click="router.push({ name: 'orden-detalle', params: { id: cotizacion.id } })"
              class="underline font-medium"
            >Ver orden</button>
          </p>
        </div>
      </div>

      <div
        v-else-if="cotizacion.cotizacion_estado === 'perdida'"
        class="bg-gray-100 border border-gray-200 rounded-xl p-3"
      >
        <p class="text-sm font-semibold text-gray-700">Marcada como perdida</p>
        <p v-if="cotizacion.motivo_perdida_lista || cotizacion.motivo_perdida" class="text-xs text-gray-500 mt-0.5">
          <span v-if="cotizacion.motivo_perdida_lista" class="font-semibold">{{ cotizacion.motivo_perdida_lista }}</span><span v-if="cotizacion.motivo_perdida_lista && cotizacion.motivo_perdida"> · </span>{{ cotizacion.motivo_perdida }}
        </p>
      </div>

      <div
        v-else-if="cotizacion.esta_vencida"
        class="bg-red-50 border border-red-200 rounded-xl p-3 flex items-start gap-2"
      >
        <ClockIcon class="w-5 h-5 text-red-600 flex-shrink-0" />
        <div>
          <p class="text-sm font-semibold text-red-800">Vencida</p>
          <p class="text-xs text-red-600">
            Venció el {{ formatFecha(diaSinHora(cotizacion.cotizacion_valida_hasta)) }}.
            Puedes convertirla igual, pero revisa que los precios sigan vigentes.
          </p>
        </div>
      </div>

      <div v-else class="bg-violet-50 border border-violet-200 rounded-xl p-3">
        <p class="text-sm font-semibold text-violet-800">
          {{ cotizacion.cotizacion_estado === 'enviada' ? 'Enviada al cliente' : 'Abierta' }}
        </p>
        <p class="text-xs text-violet-600 mt-0.5">
          Válida hasta el {{ formatFecha(diaSinHora(cotizacion.cotizacion_valida_hasta)) }}. No reserva inventario.
        </p>
      </div>

      <!-- Ítems -->
      <div class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-xs font-semibold text-gray-500 uppercase mb-2">
          Ítems ({{ cotizacion.items?.length ?? 0 }})
        </p>
        <ul class="divide-y divide-gray-100">
          <li v-for="item in cotizacion.items" :key="item.id" class="py-2 flex justify-between gap-2">
            <div class="min-w-0">
              <p class="text-sm text-gray-800 truncate">
                {{ item.producto?.nombre ?? item.nombre_custom ?? 'Producto personalizado' }}
              </p>
              <!-- Qué versión se cotizó (la cama de 1.40, la tela): antes no se veía. -->
              <p v-if="item.variante_texto" class="text-xs font-semibold text-red-600">{{ item.variante_texto }}</p>
              <div v-if="item.es_restauracion || item.es_regalo || item.promocion || item.tela_por_definir" class="flex flex-wrap gap-1 mt-0.5">
                <span v-if="item.es_restauracion" class="bg-indigo-100 text-indigo-700 text-xs font-semibold px-2 py-0.5 rounded-full">Restauración</span>
                <span v-if="item.es_regalo" class="bg-green-100 text-green-700 text-xs font-semibold px-2 py-0.5 rounded-full">Obsequio</span>
                <span v-if="item.promocion" class="bg-rose-100 text-rose-700 text-xs font-semibold px-2 py-0.5 rounded-full">🏷️ {{ item.promocion.nombre || 'Promoción' }}</span>
                <span v-if="item.tela_por_definir" class="bg-amber-100 text-amber-800 text-xs font-semibold px-2 py-0.5 rounded-full">Tela por definir</span>
              </div>
              <p class="text-xs text-gray-400">
                {{ item.cantidad }} ×
                <span v-if="descuentoDelItem(item)" class="line-through">{{ formatMoney(descuentoDelItem(item).antes) }}</span>
                {{ formatMoney(item.precio_unitario) }}
              </p>
              <p v-if="descuentoDelItem(item)" class="text-xs text-emerald-600">
                Desc. − {{ formatMoney(descuentoDelItem(item).total) }} ({{ formatPct(descuentoDelItem(item).pct) }}%)
              </p>
            </div>
            <span class="text-sm font-semibold text-gray-800 whitespace-nowrap">
              {{ formatMoney(item.cantidad * item.precio_unitario) }}
            </span>
          </li>
        </ul>
        <div v-if="cotizacion.descuento_total > 0" class="flex justify-between text-sm pt-2 border-t border-gray-100 mt-1">
          <span class="text-emerald-600">Descuento</span>
          <span class="text-emerald-600">− {{ formatMoney(cotizacion.descuento_total) }}</span>
        </div>
        <!-- Solo si paga en efectivo o transferencia (ya está restado del total). -->
        <div v-if="Number(cotizacion.descuento_condicionado) > 0" class="flex justify-between text-sm pt-1">
          <span class="text-emerald-600">Descuento pagando en efectivo o transferencia</span>
          <span class="text-emerald-600">− {{ formatMoney(cotizacion.descuento_condicionado) }}</span>
        </div>
        <!-- El flete: se cobra entero, sin descuentos. -->
        <div v-if="Number(cotizacion.costo_envio) > 0" class="flex justify-between text-sm pt-1">
          <span class="text-gray-600">Flete (costo de envío)</span>
          <span class="text-gray-700">+ {{ formatMoney(cotizacion.costo_envio) }}</span>
        </div>
        <div class="flex justify-between font-bold pt-2 border-t border-gray-100 mt-1">
          <span>Total</span>
          <span class="text-violet-700">{{ formatMoney(cotizacion.valor_total) }}</span>
        </div>
      </div>

      <!-- Datos -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-1.5">
        <p class="text-xs font-semibold text-gray-500 uppercase mb-1">Datos</p>
        <div class="flex justify-between text-sm">
          <span class="text-gray-500">Cliente</span>
          <span class="font-medium text-gray-800">{{ cotizacion.contacto_display }}</span>
        </div>
        <div v-if="cotizacion.contacto_telefono || cotizacion.cliente?.telefono" class="flex justify-between text-sm">
          <span class="text-gray-500">Teléfono</span>
          <span class="text-gray-800">{{ cotizacion.cliente?.telefono ?? cotizacion.contacto_telefono }}</span>
        </div>
        <div v-if="cotizacion.contacto_email || cotizacion.cliente?.email" class="flex justify-between text-sm">
          <span class="text-gray-500">Correo</span>
          <span class="text-gray-800 truncate ml-2">{{ cotizacion.cliente?.email ?? cotizacion.contacto_email }}</span>
        </div>
        <div class="flex justify-between text-sm">
          <span class="text-gray-500">Tienda</span>
          <span class="text-gray-800">{{ cotizacion.tienda?.nombre }}</span>
        </div>
        <div class="flex justify-between text-sm">
          <span class="text-gray-500">Asesor</span>
          <span class="text-gray-800">{{ cotizacion.vendedor?.nombre }}</span>
        </div>
      </div>
      </div>

      <div class="columna">
      <!-- Consulta de costo: lo que va sin precio -->
      <div
        v-if="itemsSinPrecio.length || consulta"
        class="bg-violet-50 border border-violet-200 rounded-2xl p-3 space-y-2"
      >
        <div class="flex items-center gap-2">
          <CurrencyDollarIcon class="w-4 h-4 text-violet-600" />
          <p class="text-sm font-semibold text-violet-800">Costo de lo personalizado</p>
        </div>

        <!-- Ya se preguntó y falta la respuesta -->
        <template v-if="consulta?.estado === 'pendiente'">
          <p class="text-xs text-violet-700">
            Se le preguntó a <strong>{{ consulta.asignado_a?.nombre ?? 'el cotizador' }}</strong>.
            Cuando responda, el precio queda aquí y en el PDF.
          </p>
          <div class="flex flex-wrap gap-1.5">
            <span
              v-for="i in itemsSinPrecio" :key="i.id"
              class="text-xs bg-white text-violet-700 px-2 py-0.5 rounded-full border border-violet-200 font-medium"
            >{{ i.producto?.nombre ?? i.nombre_custom }}</span>
          </div>
        </template>

        <!-- Ya respondió -->
        <template v-else-if="consulta?.estado === 'respondida' && !itemsSinPrecio.length">
          <p class="text-xs text-green-700">
            <strong>{{ consulta.asignado_a?.nombre ?? 'El cotizador' }}</strong> ya respondió: los precios
            están puestos en la cotización y salen en el PDF.
          </p>
        </template>

        <!-- Falta preguntar -->
        <template v-else-if="itemsSinPrecio.length">
          <p class="text-xs text-violet-700">
            {{ itemsSinPrecio.length }} ítem(s) van sin precio. Pregúntale el costo a quien lo sepa
            y el valor entra solo en la cotización.
          </p>
          <div class="flex flex-wrap gap-1.5">
            <span
              v-for="i in itemsSinPrecio" :key="i.id"
              class="text-xs bg-white text-violet-700 px-2 py-0.5 rounded-full border border-violet-200 font-medium"
            >{{ i.producto?.nombre ?? i.nombre_custom }}</span>
          </div>
          <button
            @click="abrirPedirCosto"
            class="w-full py-2 bg-violet-600 hover:bg-violet-700 text-white rounded-xl font-semibold text-sm transition-colors"
          >
            Preguntar el costo
          </button>
        </template>
      </div>

      <!-- Enviársela al cliente — por donde la haya dejado -->
      <div class="bg-white rounded-2xl border border-gray-200 p-3 space-y-2">
        <p class="text-xs font-semibold text-gray-500 uppercase">Enviar al cliente</p>

        <div class="grid grid-cols-2 gap-2">
          <button
            @click="abrirWhatsapp"
            :disabled="!puedeWhatsapp"
            :title="puedeWhatsapp ? 'Abre WhatsApp con el mensaje escrito' : 'No hay un teléfono al que escribirle'"
            class="py-2.5 bg-green-600 hover:bg-green-700 text-white rounded-xl font-semibold text-sm flex items-center justify-center gap-1.5 disabled:opacity-40 disabled:cursor-not-allowed transition-colors"
          >
            <ChatBubbleLeftRightIcon class="w-4 h-4" />
            WhatsApp
          </button>
          <button
            @click="enviarPorEmail"
            :disabled="enviandoEmail"
            class="py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-semibold text-sm flex items-center justify-center gap-1.5 disabled:opacity-50 transition-colors"
          >
            <EnvelopeIcon class="w-4 h-4" />
            {{ enviandoEmail ? 'Enviando...' : 'Correo' }}
          </button>
        </div>

        <p v-if="puedeWhatsapp || emailDestino" class="text-[11px] text-gray-500">
          <template v-if="puedeWhatsapp">WhatsApp a {{ telefonoDestino }}</template>
          <template v-if="puedeWhatsapp && emailDestino"> · </template>
          <template v-if="emailDestino">Correo a {{ emailDestino }}</template>
        </p>
        <p v-else class="text-[11px] text-amber-600">
          El cliente no dejó teléfono ni correo. Escribe uno abajo o descarga el PDF y mándalo tú.
        </p>

        <!-- Correo a mano: cuando no hay uno guardado o el vendedor quiere otro -->
        <div v-if="mostrarEmailManual || !emailDestino" class="flex gap-2">
          <input
            v-model="emailManual"
            type="email"
            placeholder="correo@ejemplo.com"
            class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            @keyup.enter="enviarPorEmail"
          />
          <button
            @click="enviarPorEmail"
            :disabled="enviandoEmail || !emailManual.trim()"
            class="flex-shrink-0 px-3 py-2 bg-blue-600 text-white rounded-lg text-sm font-semibold disabled:opacity-40"
          >
            Enviar
          </button>
        </div>
        <button
          v-else-if="emailDestino"
          @click="mostrarEmailManual = true"
          class="text-[11px] text-blue-600 font-medium"
        >
          Enviar a otro correo
        </button>
      </div>

      <!-- Acciones -->
      <div class="space-y-2">
        <button
          @click="descargarPdf"
          :disabled="descargandoPdf"
          class="w-full py-2.5 bg-violet-600 hover:bg-violet-700 disabled:opacity-60 text-white rounded-xl font-semibold text-sm flex items-center justify-center gap-1.5 transition-colors"
        >
          <IconoS v-if="descargandoPdf" class="w-4 h-4" />
          <DocumentArrowDownIcon v-else class="w-4 h-4" />
          {{ descargandoPdf ? 'Generando PDF...' : 'Descargar PDF para el cliente' }}
        </button>

        <template v-if="esActiva">
          <button
            v-if="cotizacion.cotizacion_estado === 'abierta'"
            @click="marcar('enviada')"
            :disabled="guardando"
            class="w-full py-2.5 bg-white border border-blue-300 text-blue-700 rounded-xl font-semibold text-sm flex items-center justify-center gap-1.5 disabled:opacity-50"
          >
            <PaperAirplaneIcon class="w-4 h-4" />
            Marcar como enviada
          </button>

          <button
            @click="showPerdida = true"
            class="w-full py-2 text-gray-500 text-sm font-medium flex items-center justify-center gap-1.5"
          >
            <XCircleIcon class="w-4 h-4" />
            Marcar como perdida
          </button>
        </template>

        <button
          v-if="cotizacion.cotizacion_estado !== 'convertida'"
          @click="borrar"
          :disabled="borrando"
          class="w-full py-2 text-red-500 text-sm font-medium flex items-center justify-center gap-1.5 disabled:opacity-50"
        >
          <IconoS v-if="borrando" class="w-4 h-4" />
          <TrashIcon v-else class="w-4 h-4" />
          {{ borrando ? 'Eliminando...' : 'Eliminar' }}
        </button>
      </div>
      </div>
      </div>
    </template>

    <!-- Modal marcar perdida -->
    <Transition name="fade">
      <div v-if="showPerdida" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="showPerdida = false">
        <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md shadow-2xl max-h-[92dvh] flex flex-col">
          <!-- Encabezado -->
          <div class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="w-10 h-10 rounded-xl bg-gray-100 flex items-center justify-center shrink-0">
              <XCircleIcon class="w-5 h-5 text-gray-600" />
            </div>
            <div class="min-w-0 flex-1">
              <p class="font-semibold text-gray-800 truncate">¿Por qué se perdió?</p>
              <p class="text-[11px] text-gray-400 truncate">{{ cotizacion?.cotizacion_ref ?? 'Cotización' }}</p>
            </div>
            <button @click="showPerdida = false" aria-label="Cerrar" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors shrink-0">
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>

          <div class="p-5 space-y-3 overflow-y-auto">
            <p class="text-xs text-gray-500 bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 leading-snug">
              Escoge el motivo: Reportes → Tablero junta todos para saber qué mejorar.
            </p>
            <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Motivo">
              <button
                v-for="m in motivosPerdida" :key="m" type="button"
                role="radio" :aria-checked="motivoLista === m"
                @click="motivoLista = m"
                :class="[
                  'rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors',
                  motivoLista === m ? 'border-gray-700 bg-gray-700 text-white' : 'border-gray-300 text-gray-600 hover:bg-gray-50',
                ]"
              >{{ m }}</button>
            </div>
            <div>
              <label for="motivo-perdida" class="block text-xs font-semibold text-gray-500 mb-1.5">Detalle (opcional)</label>
              <textarea
                id="motivo-perdida"
                v-model="motivoPerdida"
                rows="3"
                placeholder="Ej. precio muy alto, compró en otro lado, ya no lo necesita..."
                class="w-full border border-gray-200 rounded-xl px-3 py-2.5 text-sm text-gray-800 resize-none focus:outline-none focus:ring-2 focus:ring-gray-500 focus:border-transparent"
              />
            </div>
          </div>

          <div class="flex gap-2.5 p-5 pt-3 border-t border-gray-100">
            <button @click="showPerdida = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
            <button
              @click="marcar('perdida', motivoPerdida.trim() || null)"
              :disabled="guardando || !motivoLista"
              class="flex-1 bg-gray-700 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-800 transition-colors disabled:opacity-50"
            >{{ guardando ? 'Guardando...' : 'Marcar perdida' }}</button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- ¿A quién le preguntamos el costo? -->
    <Transition name="fade">
      <div v-if="showPedirCosto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="showPedirCosto = false">
        <div class="absolute inset-0 bg-black/40" @click="showPedirCosto = false" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-3 max-h-[85vh] overflow-y-auto">
          <p class="text-base font-bold text-gray-800">¿A quién le preguntas el costo?</p>
          <p class="text-xs text-gray-500">
            Le llega la lista de lo personalizado con sus especificaciones. Cuando responda, el precio
            queda en la cotización y sale en el PDF.
          </p>

          <div class="space-y-2">
            <label
              v-for="r in receptores"
              :key="r.id"
              :class="[
                'flex items-center gap-3 rounded-xl border p-3 cursor-pointer transition-colors',
                receptorId === r.id ? 'border-violet-500 bg-violet-50' : 'border-gray-200 hover:border-violet-300'
              ]"
            >
              <input type="radio" :value="r.id" v-model="receptorId" class="accent-violet-600" />
              <div>
                <p class="text-sm font-semibold text-gray-800">{{ r.nombre }}</p>
                <p :class="['text-xs text-gray-400', r.rol_nombre ? '' : 'capitalize']">{{ r.rol_nombre ?? r.rol }}</p>
              </div>
            </label>
            <p v-if="!receptores.length" class="text-xs text-gray-400">No hay supervisores ni ebanistas activos.</p>
          </div>

          <textarea
            v-model="notasCosto"
            rows="2"
            placeholder="Notas para el cotizador (opcional)"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm resize-none focus:outline-none focus:ring-2 focus:ring-violet-400"
          />

          <div class="flex gap-3">
            <button @click="showPedirCosto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              Cancelar
            </button>
            <button
              @click="pedirCosto"
              :disabled="!receptorId || pidiendoCosto"
              class="flex-1 bg-violet-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-violet-700 disabled:opacity-40 transition-colors"
            >
              {{ pidiendoCosto ? 'Enviando...' : 'Preguntar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>
