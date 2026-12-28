<script setup>
/**
 * "Agregar producto" en el detalle de la orden, para quien vende (usuario,
 * 2026-12-28): el cliente ya compró y después quiere una silla más. Sirve
 * también cuando la orden ya no se puede editar por los días de la garantía.
 *
 * Se arma con el mismo formulario de Nueva orden (FormularioProducto) y no se
 * guarda: sale como solicitud al supervisor que se escoja (SolicitarCambioModal).
 * Al aprobarla, el producto entra a la orden solo.
 */
import { ref, computed, nextTick } from 'vue'
import { revisarCambiosDePlata } from '@/api/ordenes'
import { itemNuevoParaEnviar } from '@/utils/itemNuevo'
import { hoyBogota } from '@/utils/fechas'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import FormularioProducto from '@/components/ordenes/FormularioProducto.vue'
import SolicitarCambioModal from '@/components/ordenes/SolicitarCambioModal.vue'
import { PlusCircleIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ orden: { type: Object, required: true } })
const emit  = defineEmits(['cerrar', 'enviada'])
const toast = useToast()

const nuevos    = ref([])
const form      = ref(null)
const revisando = ref(false)
const solicitud = ref(null)   // { cambios, pedido } → a quién, motivo y soporte

const hayAlgo = computed(() => nuevos.value.length > 0 || !!form.value?.hayPendiente)

// Una restauración va en una orden aparte de las ventas.
const ordenDeRestauracion = computed(() => props.orden.serie === 'R'
  || ((props.orden.items ?? []).length > 0 && props.orden.items.every(i => i.es_restauracion)))

// La prometida de la orden, si no es un día que ya pasó.
const fechaBase = computed(() => {
  const f = String(props.orden.fecha_sugerida_vendedor ?? '').slice(0, 10)
  return f >= hoyBogota() ? f : ''
})

const pesos = (n) => '$' + Math.round(Number(n || 0)).toLocaleString('es-CO')
const total = computed(() => Number(props.orden.valor_total) || 0)
// Cuenta también lo que está escrito y todavía no se ha tocado "Agregar".
const suma  = computed(() => nuevos.value.reduce((s, i) => s + (Number(i.precio_unitario) || 0) * (Number(i.cantidad) || 1), 0)
  + (form.value?.valorPendiente ?? 0))

async function cerrar() {
  if (hayAlgo.value && !await confirmar('¿Salir sin pedirlo? Lo que armaste se pierde.', { boton: 'Salir', tono: 'aviso' })) return
  emit('cerrar')
}

async function continuar() {
  if (revisando.value) return
  revisando.value = true
  try {
    // Lo que quedó escrito sin tocar "Agregar" se suma solo; si le falta algo, ya se avisó.
    if (form.value?.hayPendiente && !(await form.value.agregar())) return
    await nextTick()
    if (!nuevos.value.length) { toast.error('Escoge qué producto se agrega.'); return }

    const pedido = { cambios_orden: { items_nuevos: nuevos.value.map(itemNuevoParaEnviar) } }
    const { data } = await revisarCambiosDePlata(props.orden.id, pedido)
    solicitud.value = { cambios: data.cambios, pedido }
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo revisar lo que se agrega.', 8000)
  } finally {
    revisando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="!solicitud" class="fixed inset-0 bg-black/40 z-[70] flex items-end sm:items-center justify-center" @click.self="cerrar">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg shadow-2xl max-h-[92dvh] flex flex-col">
        <div class="flex items-start gap-3 px-5 py-4 border-b border-gray-100">
          <div class="w-10 h-10 rounded-full bg-blue-100 text-blue-700 flex items-center justify-center flex-shrink-0">
            <PlusCircleIcon class="w-5 h-5" />
          </div>
          <div class="min-w-0 flex-1">
            <p class="font-semibold text-gray-800">Agregar producto</p>
            <p class="text-xs text-gray-500">
              Orden {{ orden.referencia }} · No se agrega de una: lo aprueba el supervisor que escojas.
            </p>
          </div>
          <button @click="cerrar" aria-label="Cerrar" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 shrink-0">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="p-5 overflow-y-auto flex-1 min-h-0">
          <FormularioProducto
            ref="form"
            v-model="nuevos"
            :orden="orden"
            :fecha-base="fechaBase"
            :con-restauracion="ordenDeRestauracion"
            exige-precio
          />
        </div>

        <div class="p-5 pt-3 border-t border-gray-100 space-y-3">
          <div v-if="hayAlgo" class="flex justify-between gap-3 text-sm">
            <span class="text-gray-600">La orden quedaría en</span>
            <span class="font-semibold text-gray-900">{{ pesos(total + suma) }}
              <span class="font-normal text-gray-500">(hoy {{ pesos(total) }})</span></span>
          </div>
          <div class="flex gap-2.5">
            <button @click="cerrar" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5">Cancelar</button>
            <button @click="continuar" :disabled="revisando || !hayAlgo"
              class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 disabled:opacity-50">
              {{ revisando ? 'Revisando…' : 'Continuar' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>

  <!-- A quién se le pide, el motivo y el soporte. "Cancelar" vuelve a lo armado. -->
  <SolicitarCambioModal
    :show="!!solicitud"
    :orden-id="orden.id"
    :cambios="solicitud?.cambios ?? []"
    :pedido="solicitud?.pedido ?? {}"
    productos
    @close="solicitud = null"
    @enviada="emit('enviada')"
  />
</template>
