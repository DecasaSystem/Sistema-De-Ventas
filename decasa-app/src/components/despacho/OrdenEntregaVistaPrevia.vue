<script setup>
/**
 * Vista previa de la orden de entrega antes de descargarla.
 *
 * Pinta lo MISMO que imprime el PDF (el servidor arma los dos con la misma
 * función): lo que va en esta entrega, lo que queda pendiente y por qué, los
 * totales y lo que se cobra. Así, en una orden de 3 cosas con 1 en el taller,
 * se ve antes de imprimir que la hoja lleva solo las 2 listas.
 *
 * Qué lista:
 *  - `entregaId`: lo cargado en ese viaje (rutas y despachos activos).
 *  - `lineas`: lo marcado en la cola de Despacho, antes de subirla al camión.
 *  - nada: lo que ya está listo para entregar.
 *
 * El PDF se DESCARGA (no se abre en otra pestaña): en el celular instalado,
 * abrir una ventana después de esperar al servidor lo bloquea el navegador.
 */
import { ref, watch } from 'vue'
import { XMarkIcon, ArrowDownTrayIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import { vistaPreviaOrdenEntrega, descargarOrdenEntrega } from '@/api/ordenes'
import { useToast } from '@/composables/useToast'

const props = defineProps({
  ordenId:   { type: Number, required: true },
  entregaId: { type: Number, default: null },
  /** [{ orden_item_id, cantidad }] — lo marcado en la cola. */
  lineas:    { type: Array, default: null },
  /** Texto corto arriba: "Ruta Norte · parada 2". */
  contexto:  { type: String, default: '' },
})
const emit = defineEmits(['cerrar'])
const toast = useToast()

const hoja        = ref(null)
const cargando    = ref(true)
const error       = ref('')
const descargando = ref(false)

async function cargar() {
  cargando.value = true
  error.value = ''
  try {
    const { data } = await vistaPreviaOrdenEntrega(props.ordenId, props.entregaId, props.lineas)
    hoja.value = data
  } catch (e) {
    error.value = e.response?.data?.message || 'No se pudo armar la orden de entrega.'
  } finally {
    cargando.value = false
  }
}
watch(() => [props.ordenId, props.entregaId, JSON.stringify(props.lineas)], cargar, { immediate: true })

/** El mensaje de un error que llegó como Blob (responseType: 'blob'). */
async function mensajeDeBlob(e) {
  try {
    const texto = await e.response?.data?.text?.()
    return JSON.parse(texto)?.message
  } catch { return null }
}

async function descargar() {
  if (descargando.value || !hoja.value) return
  descargando.value = true
  try {
    const res = await descargarOrdenEntrega(props.ordenId, props.entregaId, props.lineas)
    const url = window.URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
    const a   = document.createElement('a')
    a.href     = url
    a.download = hoja.value.archivo || 'orden-entrega.pdf'
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => window.URL.revokeObjectURL(url), 10000)
    toast.success('Orden de entrega descargada')
  } catch (e) {
    toast.error((await mensajeDeBlob(e)) || 'No se pudo descargar la orden de entrega.')
  } finally {
    descargando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="absolute inset-0 bg-black/40" @click="emit('cerrar')" />
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[92vh] flex flex-col">

        <!-- Encabezado -->
        <div class="flex items-start justify-between gap-2 px-5 pt-5 pb-3 border-b border-gray-100">
          <div class="min-w-0">
            <h3 class="text-lg font-bold text-gray-800 leading-tight">Orden de entrega</h3>
            <p class="text-xs text-gray-500 truncate">
              {{ hoja?.referencia ?? '' }}<span v-if="contexto"> · {{ contexto }}</span>
            </p>
          </div>
          <button @click="emit('cerrar')" class="p-1 text-gray-400 hover:text-gray-600 shrink-0" aria-label="Cerrar">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <!-- Cuerpo -->
        <div class="flex-1 overflow-y-auto px-5 py-4 space-y-4">
          <div v-if="cargando" class="flex justify-center py-10"><IconoS class="w-7 h-7 text-blue-500" /></div>

          <div v-else-if="error" class="bg-red-50 border border-red-200 rounded-xl px-4 py-3 text-sm text-red-700 flex gap-2">
            <ExclamationTriangleIcon class="w-5 h-5 shrink-0" />
            <span>{{ error }}</span>
          </div>

          <template v-else-if="hoja">
            <!-- Avisos -->
            <div v-if="hoja.sin_nada_listo" class="bg-red-50 border border-red-200 rounded-xl px-3 py-2 text-xs font-semibold text-red-700">
              Ojo: ninguno de estos productos está listo para entregar todavía. La hoja sale con lo que falta.
            </div>
            <div v-else-if="hoja.parcial" class="bg-teal-50 border border-teal-200 rounded-xl px-3 py-2 text-xs text-teal-800">
              <span class="font-semibold">Entrega parcial:</span> la hoja lleva solo lo que va en este viaje.
              Lo demás sale abajo como pendiente y el saldo se cobra en la última entrega.
            </div>

            <!-- Datos del cliente -->
            <div class="rounded-xl border border-gray-200 divide-y divide-gray-100 text-sm">
              <div v-for="[k, v] in [
                ['Fecha', hoja.fecha],
                ['Cliente', hoja.cliente?.nombre],
                ['Cédula', hoja.cliente?.cedula],
                ['Dirección', hoja.cliente?.direccion],
                ['Teléfono', hoja.cliente?.telefono],
                ['Ciudad', hoja.cliente?.ciudad],
                ['Asesor', hoja.asesor],
              ]" :key="k" class="flex gap-3 px-3 py-1.5">
                <span class="w-20 shrink-0 text-xs font-semibold text-gray-500 uppercase pt-0.5">{{ k }}</span>
                <span class="text-gray-800 min-w-0 break-words">{{ v || '—' }}</span>
              </div>
            </div>

            <!-- Lo que va -->
            <div>
              <p class="text-xs font-semibold text-gray-500 uppercase mb-1.5">
                {{ hoja.parcial ? 'Va en esta entrega' : 'Productos' }}
              </p>
              <div class="rounded-xl border border-gray-200 divide-y divide-gray-100">
                <div v-for="l in hoja.lineas" :key="l.id" class="flex items-start gap-3 px-3 py-2 text-sm">
                  <span class="w-8 shrink-0 text-center font-bold text-gray-700">×{{ l.cantidad }}</span>
                  <div class="flex-1 min-w-0">
                    <p class="font-medium text-gray-800 break-words">{{ l.nombre }}</p>
                    <p v-if="l.variante" class="text-xs font-semibold text-red-700">{{ l.variante }}</p>
                  </div>
                  <MoneyDisplay :amount="l.valor" class="shrink-0 text-gray-700" />
                </div>
              </div>
            </div>

            <!-- Totales -->
            <div class="rounded-xl bg-gray-50 px-3 py-2 space-y-1 text-sm">
              <div v-if="hoja.parcial" class="flex justify-between font-semibold text-gray-800">
                <span>Valor de esta entrega</span><MoneyDisplay :amount="hoja.valor_entrega" />
              </div>
              <div v-if="hoja.descuento_pedido > 0" class="flex justify-between text-gray-600">
                <span>Descuento del pedido</span><span>−<MoneyDisplay :amount="hoja.descuento_pedido" /></span>
              </div>
              <div v-if="hoja.flete > 0" class="flex justify-between text-gray-600">
                <span>Flete</span><MoneyDisplay :amount="hoja.flete" />
              </div>
              <div class="flex justify-between text-gray-700">
                <span>Total pedido</span><MoneyDisplay :amount="hoja.total_pedido" />
              </div>
              <div class="flex justify-between text-gray-700">
                <span>Abonos</span><MoneyDisplay :amount="hoja.abonos" />
              </div>
              <div class="flex justify-between items-baseline pt-1 border-t border-gray-200 font-bold"
                   :class="hoja.saldo > 0 ? 'text-orange-700' : 'text-green-700'">
                <span class="text-xs uppercase">{{ hoja.parcial ? 'Saldo (se cobra en la última entrega)' : hoja.etiqueta_saldo }}</span>
                <MoneyDisplay :amount="hoja.saldo" bold />
              </div>
            </div>

            <!-- Lo que no va -->
            <div v-if="hoja.pendientes?.length" class="rounded-xl border border-dashed border-amber-300 bg-amber-50 px-3 py-2">
              <p class="text-xs font-semibold text-amber-800 uppercase mb-1">Queda pendiente para otra entrega</p>
              <p v-for="(p, i) in hoja.pendientes" :key="i" class="text-xs text-amber-900">
                {{ p.nombre }}<span v-if="p.variante" class="text-red-700"> · {{ p.variante }}</span>
                ×{{ p.cantidad }} <span class="text-amber-700">— {{ p.motivo }}</span>
              </p>
            </div>

            <p v-if="hoja.ya_entregado?.length" class="text-xs text-gray-500">
              Ya entregado antes:
              {{ hoja.ya_entregado.map(e => `${e.nombre} ×${e.cantidad}`).join(', ') }}.
            </p>
            <p v-if="hoja.notas" class="text-xs text-gray-700"><span class="font-semibold">Notas:</span> {{ hoja.notas }}</p>
            <p v-if="hoja.entregador" class="text-xs text-gray-500">Entrega: {{ hoja.entregador }}</p>
          </template>
        </div>

        <!-- Acciones -->
        <div class="px-5 py-3 border-t border-gray-100 flex gap-2">
          <button @click="emit('cerrar')" class="flex-1 border border-gray-300 text-gray-700 rounded-lg py-2.5 text-sm font-semibold hover:bg-gray-50">
            Cerrar
          </button>
          <button
            @click="descargar"
            :disabled="!hoja || cargando || !!error || descargando"
            class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-1.5"
          >
            <IconoS v-if="descargando" class="w-4 h-4" />
            <ArrowDownTrayIcon v-else class="w-4 h-4" />
            {{ descargando ? 'Descargando…' : 'Descargar PDF' }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
