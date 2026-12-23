<script setup>
/**
 * Nota crédito desde el sistema (usuario, 2026-12-22: "el facturador, desde
 * Diferencias"). La orden bajó de valor o se canceló después de facturar: el
 * servidor propone la nota (anular o devolución por lo que bajó), el facturador
 * la revisa y la hace. Va a Alegra con el mismo modo de las facturas.
 */
import { ref, computed, watch } from 'vue'
import InputPesos from '@/components/common/InputPesos.vue'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { pesos } from '@/utils/pesos'
import { notaCreditoFE, hacerNotaCreditoFE } from '@/api/facturacionElectronica'
import { DocumentMinusIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  factura: { type: Object, required: true },
  // Solo se ofrece hacerla si la orden bajó (diferencia < 0) o se canceló.
  bajo: { type: Boolean, default: false },
})
const emit = defineEmits(['hecha'])
const toast = useToast()

const propuesta = ref(null)
const notas = ref([])
const abierta = ref(false)
const enviando = ref(false)
const form = ref({ tipo: '', monto: 0, motivo: '' })

const ESTADOS = {
  emitida: ['Emitida', 'bg-green-100 text-green-700'],
  pendiente_dian: ['Esperando a la DIAN', 'bg-amber-100 text-amber-800'],
  borrador_alegra: ['Borrador (prueba)', 'bg-gray-100 text-gray-600'],
  enviando: ['Enviando', 'bg-gray-100 text-gray-600'],
  incierta: ['Sin respuesta', 'bg-amber-100 text-amber-800'],
  rechazada: ['Rechazada', 'bg-red-100 text-red-700'],
  error: ['Error', 'bg-red-100 text-red-700'],
}

async function cargar() {
  if (!props.factura?.id) return
  try {
    const { data } = await notaCreditoFE(props.factura.id)
    propuesta.value = data.propuesta
    notas.value = data.notas ?? []
  } catch {
    propuesta.value = null
  }
}
watch(() => [props.factura?.id, props.factura?.diferencia, props.factura?.valor_sistema], cargar, { immediate: true })

const tipos = computed(() => Object.entries(propuesta.value?.tipos ?? {})
  .filter(([k]) => k !== 'VOID_ELECTRONIC_INVOICE' || (propuesta.value?.en_notas ?? 0) < 1))
const anula = computed(() => form.value.tipo === 'VOID_ELECTRONIC_INVOICE')
const valido = computed(() => form.value.tipo && form.value.motivo.trim().length >= 5
  && form.value.monto >= 1 && form.value.monto <= (propuesta.value?.maximo ?? 0) + 0.01)

function abrir() {
  const p = propuesta.value
  form.value = { tipo: p.tipo, monto: p.monto || p.maximo, motivo: p.motivo }
  abierta.value = true
}

watch(() => form.value.tipo, (t) => {
  if (t === 'VOID_ELECTRONIC_INVOICE' && propuesta.value) form.value.monto = propuesta.value.maximo
})

async function hacer() {
  if (!valido.value || enviando.value) return
  const p = propuesta.value
  const ok = await confirmar(
    `¿Hacer la nota crédito por ${pesos(form.value.monto)}? `
    + (p.emite ? 'Sale firmada a la DIAN y no se deshace: si queda mal, toca otra factura.' : 'Queda en Alegra como borrador (modo de prueba).'),
    { boton: 'Hacer nota crédito', tono: 'aviso' })
  if (!ok) return
  enviando.value = true
  try {
    const { data } = await hacerNotaCreditoFE(props.factura.id, form.value)
    toast.success(data.message)
    abierta.value = false
    await cargar()
    emit('hecha')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo hacer la nota crédito')
    await cargar()
  } finally {
    enviando.value = false
  }
}
</script>

<template>
  <div v-if="notas.length || (bajo && propuesta)" class="space-y-2">
    <div v-for="n in notas" :key="n.id" class="flex items-start gap-2 text-xs">
      <DocumentMinusIcon class="w-4 h-4 text-gray-400 shrink-0 mt-0.5" />
      <div class="flex-1 min-w-0">
        <p class="text-gray-700">
          <b>{{ n.numero || `Nota #${n.id}` }}</b> · {{ n.tipo_nombre }} · {{ pesos(n.total) }}
        </p>
        <p class="text-gray-500 line-clamp-2">{{ n.motivo }}<span v-if="n.usuario"> · {{ n.usuario }}</span></p>
        <p v-if="n.error" class="text-red-600 line-clamp-3">{{ n.error }}</p>
      </div>
      <span :class="['px-2 py-0.5 rounded-full text-xs font-semibold shrink-0', (ESTADOS[n.estado] ?? ESTADOS.error)[1]]">
        {{ (ESTADOS[n.estado] ?? [n.estado])[0] }}
      </span>
    </div>

    <template v-if="bajo && propuesta">
      <button v-if="propuesta.se_puede" @click="abrir"
              class="w-full py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold flex items-center justify-center gap-1.5">
        <DocumentMinusIcon class="w-4 h-4" /> Hacer nota crédito
      </button>
      <p v-else-if="propuesta.por_que_no" class="text-xs text-gray-500">{{ propuesta.por_que_no }}</p>
    </template>

    <Teleport to="body">
      <div v-if="abierta" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="abierta = false">
        <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[90vh] overflow-y-auto">
          <div class="sticky top-0 bg-white px-4 pt-4 pb-2 flex items-start gap-2 border-b border-gray-100">
            <div class="flex-1 min-w-0">
              <h3 class="text-base font-bold text-gray-800">Nota crédito</h3>
              <p class="text-xs text-gray-500">
                Factura {{ factura.numero || factura.alegra_id }} · {{ pesos(factura.total) }}
                <template v-if="propuesta.en_notas > 0"> · ya van {{ pesos(propuesta.en_notas) }} en notas</template>
              </p>
            </div>
            <button @click="abierta = false" class="p-1 text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
          </div>

          <div class="p-4 space-y-4">
            <div>
              <p class="text-xs font-semibold text-gray-600 mb-1.5">Qué es</p>
              <div class="flex flex-wrap gap-1.5">
                <button v-for="[k, nombre] in tipos" :key="k" type="button" @click="form.tipo = k"
                        :class="['px-3 py-1.5 rounded-full text-xs font-semibold border',
                                 form.tipo === k ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-200']">
                  {{ nombre }}
                </button>
              </div>
              <p v-if="anula" class="text-xs text-gray-500 mt-1.5">Va por toda la factura, con las mismas líneas.</p>
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 mb-1">Valor (con IVA)</label>
              <InputPesos v-model="form.monto" :disabled="anula" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm disabled:opacity-60" />
              <p class="text-xs text-gray-500 mt-1">Máximo {{ pesos(propuesta.maximo) }}. Se propone lo que bajó la orden.</p>
            </div>

            <div>
              <label for="nc-motivo" class="block text-xs font-semibold text-gray-600">Motivo (sale en la nota)</label>
              <textarea id="nc-motivo" v-model="form.motivo" rows="2" maxlength="480"
                        class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500" />
            </div>

            <p v-if="!propuesta.emite" class="text-xs text-gray-500">Modo de prueba: queda en Alegra como borrador, sin ir a la DIAN.</p>

            <button @click="hacer" :disabled="!valido || enviando"
                    class="w-full py-2.5 bg-blue-600 text-white rounded-lg text-sm font-semibold disabled:opacity-50 flex items-center justify-center gap-2">
              <IconoS v-if="enviando" class="w-4 h-4" />
              {{ enviando ? 'Enviando a Alegra…' : `Hacer nota crédito por ${pesos(form.monto)}` }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
