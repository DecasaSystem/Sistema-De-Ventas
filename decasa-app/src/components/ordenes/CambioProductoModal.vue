<script setup>
/**
 * El cliente ya recibió el mueble y después dice que no le sirvió.
 *
 * No es garantía (no se dañó) ni lo que devuelve el conductor en la puerta: es
 * el respaldo para cuando, días después, lo quiere cambiar. En un solo paso se
 * escoge qué devuelve y qué se lleva. Lo que se lleva se monta con el mismo
 * formulario de "Agregar producto" (FormularioProducto): del catálogo, para
 * fabricar, personalizado, diseño especial o mueble único, con todo lo que pide
 * Nueva orden, y puede ser más de uno. O "lo decide después": la orden se
 * reabre y el producto se agrega en Editar (solo con la orden entregada).
 *
 * Lo ya pagado se queda: si lo nuevo vale más, la venta sube y paga la
 * diferencia; si vale menos, le queda a favor. Lo hace un supervisor.
 */
import { ref, computed, watch, onMounted, nextTick } from 'vue'
import { hoyBogota } from '@/utils/fechas'
import { useToast } from '@/composables/useToast'
import FormularioProducto from '@/components/ordenes/FormularioProducto.vue'
import PagoDiferencia from '@/components/ordenes/PagoDiferencia.vue'
import { itemNuevoParaEnviar } from '@/utils/itemNuevo'
import { cambiarProductoEntregado } from '@/api/ordenes'
import { getDestinosDevolucion } from '@/api/devoluciones'
import { pesos } from '@/components/garantias/garantias'
import { XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ orden: { type: Object, required: true } })
const emit  = defineEmits(['cerrar', 'hecho'])
const toast = useToast()

const nombreItem = (i) => i.producto?.nombre ?? i.nombre_custom ?? 'Producto'

// ── Qué devuelve ────────────────────────────────────────────────────────────
// Solo lo que tiene en la casa. En una orden entregada es todo el renglón.
const enCasa = (i) => props.orden.estado === 'entregado'
  ? Math.max(Number(i.cantidad_entregada) || 0, Number(i.cantidad) || 0)
  : Number(i.cantidad_entregada) || 0

const devolvibles = computed(() =>
  (props.orden.items ?? []).filter(i => !i.devuelto_en && enCasa(i) > 0)
)

const itemId    = ref(devolvibles.value[0]?.id ?? null)
const item      = computed(() => devolvibles.value.find(i => i.id === itemId.value) ?? null)
const maxDev    = computed(() => item.value ? enCasa(item.value) : 0)
const cantidad  = ref(maxDev.value || 1)
const motivo    = ref('')

// ¿Puede volver a la venta? Lo de catálogo (y lo fabricado igual al
// catálogo). Un diseño especial puede llegar a una tienda o a la fábrica,
// pero no entra al inventario. La misma regla que el servidor.
const entraAlInventario = computed(() => !!item.value?.producto_id && !item.value?.producto_unico
  && (!item.value?.es_personalizado || !!item.value?.fabricar_pedido))

watch(itemId, () => {
  cantidad.value = maxDev.value || 1
  ponerDestinoPorDefecto()
})

// ── Qué se lleva ────────────────────────────────────────────────────────────
const permiteDespues = computed(() => props.orden.estado === 'entregado')
const despues  = ref(false)      // "lo decide después"
const nuevos   = ref([])         // los ya agregados (FormularioProducto)
const form     = ref(null)

// Una restauración va en una orden aparte de las ventas.
const ordenDeRestauracion = computed(() => props.orden.serie === 'R'
  || ((props.orden.items ?? []).length > 0 && props.orden.items.every(i => i.es_restauracion)))

// Lo que ya está hecho se lo puede llevar de una; lo del taller queda pendiente.
const hecho = (i) => i.producto_unico
  || (!i.es_personalizado && !i.retapizar && !i.es_restauracion && !i.tela_por_definir)
const hayHecho    = computed(() => !despues.value && (nuevos.value.some(hecho) || !!form.value?.pendienteHecho))
const todoHecho   = computed(() => nuevos.value.every(hecho) && (!form.value?.hayPendiente || form.value.pendienteHecho))
const seLoLleva   = ref(false)
const entregarAhora = computed(() => seLoLleva.value && hayHecho.value)

// ── Lo que devuelve: a dónde va y cuándo se recoge ─────────────────────────
// La orden cambia de una al guardar. Lo que se puede dejar para después es
// traer el mueble: hasta que llegue no entra al inventario.
const destinos   = ref([])
const destinoSel = ref('')          // id de tienda (texto) o 'merma'
const recogida   = ref('ya')        // 'ya' | 'programada' | 'con_entrega'
const hoy = hoyBogota()
const fechaRecogida = ref('')

function ponerDestinoPorDefecto() {
  // Por defecto, la tienda de donde salió (si sigue abierta).
  const origen = String(item.value?.tienda_origen_id ?? props.orden.tienda_id ?? '')
  destinoSel.value = destinos.value.some(t => String(t.id) === origen)
    ? origen
    : (destinos.value[0] ? String(destinos.value[0].id) : 'merma')
}
onMounted(async () => {
  try { destinos.value = (await getDestinosDevolucion()).data } catch { destinos.value = [] }
  ponerDestinoPorDefecto()
})

const RECOGIDAS = computed(() => [
  { v: 'ya',          t: 'Ya está aquí', d: 'Entra de una' },
  { v: 'programada',  t: 'Programar',    d: 'Se recoge otro día' },
  // Si ya se lleva el nuevo no hay otra entrega con la cual recogerlo.
  ...(!despues.value && !entregarAhora.value ? [{ v: 'con_entrega', t: 'Con el nuevo', d: 'Al llevarle el reemplazo' }] : []),
])

watch(() => despues.value || entregarAhora.value, (d) => {
  if (d && recogida.value === 'con_entrega') recogida.value = 'programada'
})

// ── La cuenta ───────────────────────────────────────────────────────────────
const valorViejo = computed(() => (Number(item.value?.precio_unitario) || 0) * (Number(cantidad.value) || 0))
// Cuenta también lo que está escrito y todavía no se ha tocado "Agregar".
const valorNuevo = computed(() => despues.value ? 0
  : nuevos.value.reduce((s, i) => s + (Number(i.precio_unitario) || 0) * (Number(i.cantidad) || 1), 0)
    + (form.value?.valorPendiente ?? 0))
const descuento = computed(() => despues.value ? 0
  : nuevos.value.reduce((s, i) => s + (Number(i._descuento) || 0) * (Number(i.cantidad) || 1), 0)
    + (form.value?.descuentoPendiente ?? 0))
const diferencia = computed(() => valorNuevo.value - valorViejo.value)
const saldoDespues = computed(() => (Number(props.orden.saldo_pendiente) || 0) + diferencia.value)

// ── Guardar ─────────────────────────────────────────────────────────────────
const guardando = ref(false)
const cobro     = ref(null)   // PagoDiferencia

const falta = computed(() => {
  if (!item.value) return 'Escoge qué devuelve.'
  if (!(cantidad.value >= 1 && cantidad.value <= maxDev.value)) return `Puede devolver de 1 a ${maxDev.value}.`
  if (motivo.value.trim().length < 3) return 'Escribe por qué lo devuelve.'
  if (!destinoSel.value) return 'Escoge a dónde va lo que devuelve.'
  if (recogida.value === 'programada' && !fechaRecogida.value) return 'Escoge qué día se recoge.'
  if (recogida.value === 'programada' && fechaRecogida.value < hoy) return 'La recogida no puede ser un día que ya pasó.'
  if (!despues.value && !nuevos.value.length && !form.value?.hayPendiente) return 'Escoge qué se lleva.'
  return null
})

async function guardar() {
  if (falta.value) { toast.error(falta.value); return }
  if (guardando.value) return
  // Antes de agregar lo escrito: si falta decir cómo paga, el formulario se queda como está.
  const faltaPago = despues.value ? null : cobro.value?.validar()
  if (faltaPago) { toast.error(faltaPago); return }
  guardando.value = true
  // Lo que quedó escrito sin tocar "Agregar" se suma solo; si le falta algo, ya se avisó.
  if (!despues.value && form.value?.hayPendiente && !(await form.value.agregar())) {
    guardando.value = false
    return
  }
  // Con lo agregado ya fijo: la cuenta que se valida es la que se guarda.
  await nextTick()
  const problema = despues.value ? null : cobro.value?.validar()
  if (problema) {
    toast.error(problema)
    guardando.value = false
    return
  }
  try {
    // Los comprobantes primero: si falla la red, no se ha movido nada.
    if (!despues.value) await cobro.value?.subir()
    const cobrar = despues.value ? null : cobro.value?.preparar()
    const payload = {
      orden_item_id: item.value.id,
      cantidad: Number(cantidad.value),
      motivo: motivo.value.trim(),
      devuelto: {
        destino: destinoSel.value === 'merma' ? 'merma' : 'tienda',
        tienda_id: destinoSel.value === 'merma' ? null : Number(destinoSel.value),
        recogida: recogida.value,
        fecha_recogida: recogida.value === 'programada' ? fechaRecogida.value : null,
      },
    }
    if (!despues.value) {
      payload.items_nuevos   = nuevos.value.map(itemNuevoParaEnviar)
      payload.entregar_ahora = entregarAhora.value
    }

    const { data } = await cambiarProductoEntregado(props.orden.id, payload)
    // El cambio ya quedó. El pago entra como cualquier abono; si falla, se dice
    // y se abre "Registrar pago" para no volver a hacer el cambio.
    let pagoFallido = false
    if (cobrar) {
      try {
        await cobro.value.pagar(cobrar)
        toast.success('Cambio y pago registrados.', 9000)
      } catch (e) {
        pagoFallido = true
        toast.error('El cambio quedó guardado, pero el pago no: '
          + (e.response?.data?.message || 'falló la conexión') + ' Regístralo en "Registrar pago".', 12000)
      }
    } else {
      toast.success(data.message, 9000)
    }
    emit('hecho', { ...data, pagoFallido })
  } catch (e) {
    toast.error(e.response?.data?.message || e.message || 'No se pudo registrar el cambio.', 7000)
  } finally {
    guardando.value = false
  }
}

const inputCls = 'w-full rounded-xl border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg shadow-2xl max-h-[92vh] flex flex-col">
        <div class="flex items-start gap-3 px-5 py-4 border-b border-gray-100">
          <div class="min-w-0 flex-1">
            <p class="font-semibold text-gray-800">Cambio de producto</p>
            <p class="text-[11px] text-gray-400 truncate">
              {{ orden.referencia }} · {{ orden.cliente?.nombre }} · no le sirvió (no es garantía)
            </p>
          </div>
          <button @click="emit('cerrar')" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 shrink-0">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="p-5 space-y-4 overflow-y-auto">
          <!-- 1. Lo que devuelve -->
          <section class="space-y-2">
            <p class="text-xs font-semibold text-gray-500 uppercase">1 · Qué devuelve</p>
            <select v-model="itemId" :class="inputCls">
              <option v-for="i in devolvibles" :key="i.id" :value="i.id">
                {{ enCasa(i) }} × {{ nombreItem(i) }}{{ i.variante_texto ? ` (${i.variante_texto})` : '' }} — {{ pesos(i.precio_unitario) }} c/u
              </option>
            </select>
            <div v-if="maxDev > 1" class="flex items-center gap-2">
              <label class="text-xs text-gray-600">¿Cuántas devuelve?</label>
              <input v-numero="'entero'" v-model.number="cantidad" type="number" min="1" :max="maxDev"
                class="w-20 rounded-xl border border-gray-200 px-3 py-1.5 text-sm" />
              <span class="text-[11px] text-gray-400">de {{ maxDev }}</span>
            </div>
            <textarea v-model="motivo" rows="2" :class="inputCls + ' resize-none'"
              placeholder="Por qué no le sirvió. Ej: no le cupo en la sala, no le gustó el color" />
          </section>

          <!-- 2. Lo que se lleva -->
          <section class="space-y-2">
            <p class="text-xs font-semibold text-gray-500 uppercase">2 · Qué se lleva</p>
            <label v-if="permiteDespues" class="flex items-center gap-2 text-xs text-gray-600 cursor-pointer">
              <input v-model="despues" type="checkbox" class="rounded" />
              Todavía no sabe: lo decide después
            </label>
            <FormularioProducto
              v-show="!despues"
              ref="form"
              v-model="nuevos"
              :orden="orden"
              :cantidad-inicial="Number(cantidad) || 1"
              :con-restauracion="ordenDeRestauracion"
              exige-precio
            />

            <label v-if="hayHecho" class="flex items-start gap-2 text-xs text-gray-700 cursor-pointer">
              <input v-model="seLoLleva" type="checkbox" class="rounded mt-0.5" />
              <span>
                Ya se lo lleva (o ya se lo entregaron)
                <span class="block text-[11px] text-gray-500">
                  {{ todoHecho ? 'Sale del inventario y queda entregado.' : 'Solo lo que ya está hecho; lo del taller queda por entregar.' }}
                  Si no lo marcas, queda pendiente por entregar.
                </span>
              </span>
            </label>

            <p v-if="despues" class="text-[11px] text-gray-600 bg-gray-100 rounded-lg px-2.5 py-2">
              Lo devuelto deja de cobrarse y la orden vuelve a estar abierta. El producto nuevo se agrega desde
              <strong>Editar orden</strong>. Mientras tanto, lo que pagó queda a su favor.
            </p>

          </section>

          <!-- 3. Lo que devuelve: a dónde va y cuándo -->
          <section v-if="item" class="space-y-2">
            <p class="text-xs font-semibold text-gray-500 uppercase">3 · Qué pasa con lo que devuelve</p>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿A dónde va?</label>
              <select v-model="destinoSel" :class="inputCls">
                <option v-for="t in destinos" :key="t.id" :value="String(t.id)">
                  {{ t.es_fabrica ? t.nombre + ' (fábrica / bodega)' : t.nombre }}
                </option>
                <option value="merma">Merma: llegó dañado, no vuelve a la venta</option>
              </select>
              <p v-if="destinoSel !== 'merma' && !entraAlInventario" class="text-[11px] text-gray-400 mt-1">
                No es de catálogo: queda anotado dónde está, pero no entra al inventario.
              </p>
              <p v-else-if="destinoSel !== 'merma' && item.retapizar" class="text-[11px] text-orange-700 mt-1">
                Se le cambió la tela: entra al producto sin tela asignada. Asígnasela en Inventario.
              </p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuándo llega?</label>
              <div class="grid gap-2" :class="RECOGIDAS.length === 3 ? 'grid-cols-3' : 'grid-cols-2'">
                <button
                  v-for="r in RECOGIDAS" :key="r.v" type="button" @click="recogida = r.v"
                  :class="['text-left rounded-xl px-3 py-2 border-2 transition-colors',
                    recogida === r.v ? 'border-blue-500' : 'border-gray-200 hover:border-gray-300']"
                >
                  <span :class="['block text-xs font-semibold', recogida === r.v ? 'text-blue-800' : 'text-gray-700']">{{ r.t }}</span>
                  <span class="block text-[10px] text-gray-400 leading-tight">{{ r.d }}</span>
                </button>
              </div>
              <input v-if="recogida === 'programada'" v-model="fechaRecogida" type="date" :min="hoy" :class="inputCls + ' mt-2'" />
              <p class="text-[11px] text-gray-500 mt-1.5">
                <template v-if="recogida === 'ya'">
                  {{ destinoSel === 'merma' ? 'Queda como merma.' : (entraAlInventario ? 'Entra al inventario de una.' : 'Queda anotado que ya está allá.') }}
                </template>
                <template v-else>
                  La orden cambia ya; el mueble queda en Despacho → <strong>Por recoger</strong>
                  y {{ entraAlInventario && destinoSel !== 'merma' ? 'entra al inventario' : 'se cierra' }} cuando lo marquen como llegado.
                </template>
              </p>
            </div>
          </section>

          <!-- 4. La cuenta -->
          <p v-if="item && (despues || nuevos.length || form?.hayPendiente)" class="text-xs font-semibold text-gray-500 uppercase">4 · La cuenta</p>
          <section v-if="item && (despues || nuevos.length || form?.hayPendiente)" class="!mt-2 rounded-xl border border-gray-200 p-3 space-y-1 text-xs">
            <div class="flex justify-between text-gray-600">
              <span>Lo que devuelve</span><span>− {{ pesos(valorViejo) }}</span>
            </div>
            <div v-if="!despues" class="flex justify-between text-gray-600">
              <span>Lo que se lleva</span><span>+ {{ pesos(valorNuevo + descuento) }}</span>
            </div>
            <div v-if="descuento > 0.5" class="flex justify-between text-green-700">
              <span>Descuento</span><span>− {{ pesos(descuento) }}</span>
            </div>
            <div class="flex justify-between font-semibold pt-1 border-t border-gray-100"
              :class="diferencia > 0.5 ? 'text-amber-700' : diferencia < -0.5 ? 'text-green-700' : 'text-gray-700'">
              <span>{{ diferencia > 0.5 ? 'La venta sube' : diferencia < -0.5 ? 'La venta baja' : 'Sin diferencia' }}</span>
              <span>{{ pesos(Math.abs(diferencia)) }}</span>
            </div>
            <p class="text-[11px] text-gray-500 pt-1">
              Lo que ya pagó se queda en la orden.
              <template v-if="saldoDespues > 0.5">Queda debiendo <strong>{{ pesos(saldoDespues) }}</strong>.</template>
              <template v-else-if="saldoDespues < -0.5">Le quedan <strong>{{ pesos(-saldoDespues) }}</strong> a favor.</template>
              <template v-else>Queda a paz y salvo.</template>
            </p>
            <p v-if="diferencia > 0.5 && !descuento" class="text-[11px] text-gray-500">
              ¿Le vas a hacer descuento? Se pone arriba, en "Descuento c/u" del producto que se lleva.
            </p>
          </section>

          <!-- 5. Cómo paga lo que queda debiendo -->
          <div v-if="item && !despues && saldoDespues > 0.5 && (nuevos.length || form?.hayPendiente)" class="space-y-2">
            <p class="text-xs font-semibold text-gray-500 uppercase">5 · Cómo paga {{ pesos(saldoDespues) }}</p>
            <PagoDiferencia ref="cobro" :orden="orden" :saldo="saldoDespues" />
          </div>
        </div>

        <div class="flex gap-2.5 p-5 pt-3 border-t border-gray-100">
          <button @click="emit('cerrar')" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5">Cancelar</button>
          <button @click="guardar" :disabled="guardando"
            class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 disabled:opacity-50">
            {{ guardando ? 'Guardando...' : 'Registrar cambio' }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
