<script setup>
/**
 * Certificado laboral en PDF (usuario, 2026-12-22: nómina profesional). Se
 * escoge si lleva el salario y a quién va dirigido; se descarga o se comparte.
 */
import { ref } from 'vue'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { pdfCertificadoLaboral } from '@/api/nomina'
import { compartirOBajarPdf } from '@/utils/compartirPdf'
import { DocumentCheckIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ empleado: { type: Object, required: true } })
const toast = useToast()
const abierta = ref(false)
const conSalario = ref(true)
const dirigidoA = ref('')
const generando = ref(false)

async function generar() {
  generando.value = true
  try {
    const { data } = await pdfCertificadoLaboral(props.empleado.id, { salario: conSalario.value ? 1 : 0, dirigido_a: dirigidoA.value || undefined })
    await compartirOBajarPdf(data, `Certificado laboral ${props.empleado.nombre}.pdf`)
    abierta.value = false
  } catch (e) {
    let msg = 'No se pudo hacer el certificado'
    try { msg = JSON.parse(await e.response?.data?.text?.())?.message || msg } catch { /* sin texto */ }
    toast.error(msg)
  } finally {
    generando.value = false
  }
}
</script>

<template>
  <button @click="abierta = true" class="flex items-center gap-1 text-xs font-semibold text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors">
    <DocumentCheckIcon class="w-3.5 h-3.5" /> Certificado
  </button>

  <Teleport to="body">
    <div v-if="abierta" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="abierta = false">
      <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-4 space-y-4">
        <div class="flex items-start gap-2">
          <div class="flex-1 min-w-0">
            <h3 class="text-base font-bold text-gray-800">Certificado laboral</h3>
            <p class="text-xs text-gray-500 truncate">{{ empleado.nombre }}<span v-if="empleado.cargo"> · {{ empleado.cargo }}</span></p>
          </div>
          <button @click="abierta = false" class="p-1 text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
          <button v-for="op in [[true, 'Con salario'], [false, 'Sin salario']]" :key="String(op[0])" type="button" @click="conSalario = op[0]"
                  :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', conSalario === op[0] ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            {{ op[1] }}
          </button>
        </div>

        <div>
          <label for="cert-dirigido" class="block text-xs font-semibold text-gray-600 mb-1">Dirigido a (opcional)</label>
          <input id="cert-dirigido" v-model="dirigidoA" maxlength="120" placeholder="A quien interese"
                 class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500" />
        </div>

        <p v-if="!empleado.nomina_desde" class="text-xs text-amber-700">No tiene fecha de ingreso en nómina: el certificado sale sin "desde".</p>

        <button @click="generar" :disabled="generando"
                class="w-full py-2.5 bg-blue-600 text-white rounded-lg text-sm font-semibold disabled:opacity-50 flex items-center justify-center gap-2">
          <IconoS v-if="generando" class="w-4 h-4" />
          {{ generando ? 'Haciendo el PDF…' : 'Descargar o compartir' }}
        </button>
      </div>
    </div>
  </Teleport>
</template>
