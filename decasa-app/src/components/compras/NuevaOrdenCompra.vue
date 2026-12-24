<script setup>
/**
 * Armar una orden de compra al proveedor (ciclo de compras, 2026-12-22). Puede arrancar con las
 * solicitudes escogidas en "Por comprar"; cada renglón es un material del catálogo de Costos (así
 * entra a las existencias al recibir) o algo escrito a mano. Si el total pasa del tope, la aprueba
 * un supervisor: aquí solo se avisa, el servidor decide.
 */
import { ref, computed, onMounted } from 'vue'
import { XMarkIcon, PlusIcon, TrashIcon, ClipboardDocumentListIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { useToast } from '@/composables/useToast'
import { hoyBogota } from '@/utils/fechas'
import { getProveedores, getMaterialesCompra, crearOrdenCompra, getAjustesCompras } from '@/api/compras'
import { pesos, cantidad, numero, cantidadDeTexto } from './comprasUtil'

const props = defineProps({
  solicitudes: { type: Array, default: () => [] },
  // Lo sugerido para comprar (Fase 2 paso 4): [{ material_id, sugerido, proveedor_id }]
  sugeridos:   { type: Array, default: () => [] },
})
const emit = defineEmits(['cerrar', 'creada'])
const toast = useToast()

const cargando    = ref(true)
const proveedores = ref([])
const materiales  = ref([])
const tope        = ref(2000000)
const puedeAprobar = ref(false)

const proveedorId     = ref('')
const proveedorNombre = ref('')
const escogiendoProv  = ref(true)
const fechaEntrega    = ref('')
const diasCredito     = ref('')
const notas           = ref('')
const renglones       = ref([])
const guardando       = ref(false)

let clave = 0
function renglon(extra = {}) {
  return { clave: ++clave, material_id: null, compra_id: null, descripcion: '', unidad: '', cantidad: '1', precio: 0, ...extra }
}

onMounted(async () => {
  try {
    const [p, m, a] = await Promise.all([getProveedores(), getMaterialesCompra(), getAjustesCompras()])
    proveedores.value = p.data
    materiales.value  = m.data
    tope.value        = a.data.tope_aprobacion
    puedeAprobar.value = a.data.puede_aprobar
  } catch {
    toast.error('No se pudo cargar proveedores y materiales')
  } finally {
    cargando.value = false
  }
  renglones.value = props.solicitudes.length
    ? props.solicitudes.map(s => renglon({ compra_id: s.id, descripcion: s.item, cantidad: String(cantidadDeTexto(s.cantidad)), material_id: s.material_id ?? null }))
    : props.sugeridos.length
      ? props.sugeridos.map(s => renglon({ material_id: s.material_id, cantidad: String(s.sugerido) }))
      : [renglon()]
  // Si todo lo sugerido se le compró la última vez al mismo proveedor, ya viene escogido.
  const provs = [...new Set(props.sugeridos.map(s => s.proveedor_id))]
  if (props.sugeridos.length && provs.length === 1 && provs[0] && proveedores.value.some(p => p.id === provs[0])) alEscogerProveedor(provs[0])
  for (const r of renglones.value) {
    if (r.material_id) ponerMaterial(r, materiales.value.find(x => x.id === r.material_id), false)
  }
})

const opcionesProveedor = computed(() => [
  ...proveedores.value.map(p => ({
    id: p.id, nombre: p.nombre,
    detalle: [p.productos, p.dias_credito ? `${p.dias_credito} días para pagar` : (p.dias_credito === 0 ? 'De contado' : null)].filter(Boolean).join(' · '),
    buscar: p.contacto,
  })),
  { id: 'otro', nombre: 'Otro proveedor…', detalle: 'Uno que no está en la libreta' },
])

const proveedorElegido = computed(() => proveedores.value.find(p => p.id === proveedorId.value))

function alEscogerProveedor(id) {
  proveedorId.value = id
  if (id !== 'otro') {
    proveedorNombre.value = ''
    const p = proveedorElegido.value
    if (p && p.dias_credito !== null && p.dias_credito !== undefined) diasCredito.value = String(p.dias_credito)
  }
  escogiendoProv.value = false
}

// ── Materiales ─────────────────────────────────────────────────────────
const renglonPicker = ref(null)
const opcionesMaterial = computed(() => materiales.value.map(m => ({
  id: m.id, nombre: m.nombre,
  detalle: [`${pesos(m.precio)} por ${m.unidad || 'und'}`, m.lleva_existencias ? `hay ${cantidad(m.libre)}` : null].filter(Boolean).join(' · '),
  chip: m.bajo_minimo ? 'Bajo el mínimo' : (m.lleva_existencias ? 'Existencias' : null),
  chipTono: m.bajo_minimo ? 'ambar' : 'gris',
})))
const bajoMinimo = computed(() => materiales.value.filter(m => m.bajo_minimo && !renglones.value.some(r => r.material_id === m.id)))

function ponerMaterial(r, m, conPrecio = true) {
  if (!m) return
  r.material_id = m.id
  r.descripcion = m.nombre
  r.unidad = m.unidad || ''
  if (conPrecio || !r.precio) r.precio = Math.round(m.precio || 0)
}

function alEscogerMaterial(id) {
  const m = materiales.value.find(x => x.id === id)
  if (renglonPicker.value && m) ponerMaterial(renglonPicker.value, m)
  renglonPicker.value = null
}

function agregarBajoMinimo() {
  for (const m of bajoMinimo.value) {
    const falta = Math.max(1, Math.ceil((m.stock_minimo || 0) * 2 - (m.libre || 0)))
    const r = renglon({ cantidad: String(falta) })
    ponerMaterial(r, m)
    renglones.value.push(r)
  }
  renglones.value = renglones.value.filter(r => r.descripcion.trim() || r.material_id)
}

function quitar(r) {
  renglones.value = renglones.value.filter(x => x.clave !== r.clave)
}

const total = computed(() => renglones.value.reduce((s, r) => s + numero(r.cantidad) * (Number(r.precio) || 0), 0))
const pasaTope = computed(() => total.value > tope.value && !puedeAprobar.value)

async function guardar() {
  if (!proveedorId.value || (proveedorId.value === 'otro' && !proveedorNombre.value.trim())) {
    toast.error('Escoge el proveedor')
    escogiendoProv.value = true
    return
  }
  const items = renglones.value.filter(r => r.descripcion.trim() || r.material_id)
  if (!items.length) { toast.error('Agrega al menos un material o producto'); return }
  const malo = items.find(r => !(numero(r.cantidad) > 0))
  if (malo) { toast.error(`Falta la cantidad de ${malo.descripcion || 'un renglón'}`); return }

  guardando.value = true
  try {
    const { data } = await crearOrdenCompra({
      proveedor_id: proveedorId.value === 'otro' ? null : proveedorId.value,
      proveedor_nombre: proveedorId.value === 'otro' ? proveedorNombre.value.trim() : null,
      fecha_entrega: fechaEntrega.value || null,
      dias_credito: diasCredito.value === '' ? null : Number(diasCredito.value),
      notas: notas.value.trim() || null,
      items: items.map(r => ({
        material_id: r.material_id, compra_id: r.compra_id, descripcion: r.descripcion.trim() || null,
        unidad: r.unidad.trim() || null, cantidad: numero(r.cantidad), precio: Number(r.precio) || 0,
      })),
    })
    toast.success(data.estado === 'por_aprobar' ? `${data.referencia} creada: espera la aprobación del supervisor` : `${data.referencia} creada`)
    emit('creada', data)
  } catch (e) {
    const errores = e.response?.data?.errors
    toast.error((errores && Object.values(errores)[0]?.[0]) || e.response?.data?.message || 'No se pudo crear la orden de compra')
  } finally {
    guardando.value = false
  }
}

const campo = 'w-full rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg max-h-[94vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-100 shrink-0">
          <div class="flex items-center gap-2 min-w-0">
            <ClipboardDocumentListIcon class="w-5 h-5 text-blue-600 shrink-0" />
            <h3 class="font-bold text-gray-900 truncate">Nueva orden de compra</h3>
          </div>
          <button @click="emit('cerrar')" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div v-if="cargando" class="py-16 flex justify-center"><IconoS class="w-8 h-8 text-blue-500" /></div>

        <div v-else class="overflow-y-auto p-4 space-y-4">
          <!-- Proveedor -->
          <fieldset class="min-w-0 space-y-2">
            <legend class="text-xs font-semibold text-gray-500 mb-1">Proveedor</legend>
            <button v-if="!escogiendoProv && proveedorId" type="button" @click="escogiendoProv = true"
              class="w-full flex items-center justify-between gap-2 rounded-xl border border-blue-200 bg-blue-50 px-3 py-2.5 text-left">
              <span class="min-w-0">
                <span class="block text-sm font-semibold text-gray-900 truncate">{{ proveedorId === 'otro' ? (proveedorNombre || 'Otro proveedor') : proveedorElegido?.nombre }}</span>
                <span v-if="proveedorElegido?.telefono" class="block text-xs text-gray-500">{{ proveedorElegido.telefono }}</span>
              </span>
              <span class="text-xs font-semibold text-blue-600 shrink-0">Cambiar</span>
            </button>
            <ListaEscoger v-else :model-value="proveedorId" :opciones="opcionesProveedor" placeholder="Buscar proveedor…"
              etiqueta="Proveedor" @update:model-value="alEscogerProveedor" />
            <input v-if="proveedorId === 'otro'" v-model="proveedorNombre" :class="campo" placeholder="Nombre del proveedor" aria-label="Nombre del proveedor" />
          </fieldset>

          <div class="grid grid-cols-2 gap-3">
            <label class="block">
              <span class="block text-xs font-semibold text-gray-500 mb-1">Entregar a más tardar</span>
              <input v-model="fechaEntrega" type="date" :min="hoyBogota()" :class="campo" />
            </label>
            <label class="block">
              <span class="block text-xs font-semibold text-gray-500 mb-1">Días para pagar</span>
              <input v-numero="'entero'" v-model="diasCredito" type="number" min="0" placeholder="0 = contado" :class="campo" />
            </label>
          </div>

          <!-- Renglones -->
          <div class="space-y-2">
            <div class="flex items-center justify-between gap-2">
              <p class="text-xs font-semibold text-gray-500">Qué se compra</p>
              <button v-if="bajoMinimo.length" type="button" @click="agregarBajoMinimo"
                class="text-xs font-semibold text-amber-700 rounded-full bg-amber-50 px-2.5 py-1">
                + {{ bajoMinimo.length }} bajo el mínimo
              </button>
            </div>

            <div v-for="r in renglones" :key="r.clave" class="rounded-xl border border-gray-200 p-3 space-y-2">
              <div class="flex items-start gap-2">
                <div class="flex-1 min-w-0">
                  <button type="button" @click="renglonPicker = r"
                    :class="['w-full text-left rounded-lg border px-3 py-2 text-sm', r.material_id ? 'border-blue-200 bg-blue-50 text-gray-900 font-medium' : 'border-dashed border-gray-300 text-gray-500']">
                    <span class="block truncate">{{ r.material_id ? r.descripcion : 'Escoger material de Costos' }}</span>
                  </button>
                  <input v-if="!r.material_id" v-model="r.descripcion" :class="[campo, 'mt-2']" placeholder="…o escribe qué es" aria-label="Qué se compra" />
                  <p v-if="r.compra_id" class="text-[11px] text-gray-400 mt-1">De la lista de Por comprar</p>
                </div>
                <button type="button" @click="quitar(r)" class="p-1.5 text-gray-300 hover:text-red-600" aria-label="Quitar renglón"><TrashIcon class="w-4 h-4" /></button>
              </div>
              <div class="grid grid-cols-[1fr_1fr_1.3fr] gap-2">
                <label class="block min-w-0">
                  <span class="block text-[11px] text-gray-500 mb-0.5">Cantidad</span>
                  <input v-numero="'decimal'" v-model="r.cantidad" :class="[campo, 'text-right']" />
                </label>
                <label class="block min-w-0">
                  <span class="block text-[11px] text-gray-500 mb-0.5">Unidad</span>
                  <input v-model="r.unidad" :disabled="!!r.material_id" placeholder="und" :class="[campo, r.material_id ? 'bg-gray-50 text-gray-500' : '']" />
                </label>
                <label class="block min-w-0">
                  <span class="block text-[11px] text-gray-500 mb-0.5">Precio c/u</span>
                  <InputPesos v-model="r.precio" :class="[campo, 'text-right']" />
                </label>
              </div>
              <p class="text-right text-xs text-gray-500 tabular-nums">{{ pesos(numero(r.cantidad) * (Number(r.precio) || 0)) }}</p>
            </div>

            <button type="button" @click="renglones.push(renglon())"
              class="w-full flex items-center justify-center gap-1 rounded-xl border border-dashed border-gray-300 py-2 text-xs font-semibold text-blue-600">
              <PlusIcon class="w-4 h-4" /> Agregar renglón
            </button>
          </div>

          <label class="block">
            <span class="block text-xs font-semibold text-gray-500 mb-1">Notas para el proveedor</span>
            <textarea v-model="notas" rows="2" :class="[campo, 'resize-none']" placeholder="Entregar en la fábrica, horario…" />
          </label>
        </div>

        <div v-if="!cargando" class="border-t border-gray-100 p-4 space-y-2 shrink-0">
          <div class="flex items-center justify-between">
            <span class="text-sm text-gray-500">Total</span>
            <span class="text-lg font-bold text-gray-900 tabular-nums">{{ pesos(total) }}</span>
          </div>
          <p v-if="pasaTope" class="flex items-start gap-1.5 text-xs text-amber-800 bg-amber-50 rounded-lg px-2.5 py-2">
            <ExclamationTriangleIcon class="w-4 h-4 shrink-0" />
            Pasa de {{ pesos(tope) }}: la aprueba un supervisor antes de mandarla.
          </p>
          <button @click="guardar" :disabled="guardando"
            class="w-full bg-blue-600 text-white text-sm font-semibold rounded-lg py-2.5 disabled:opacity-50 flex items-center justify-center gap-1.5">
            <IconoS v-if="guardando" class="w-4 h-4 text-white" />
            {{ guardando ? 'Guardando…' : (pasaTope ? 'Crear y pedir aprobación' : 'Crear orden de compra') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Escoger material -->
    <div v-if="renglonPicker" class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="renglonPicker = null">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[85vh] flex flex-col shadow-xl">
        <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
          <h3 class="font-bold text-gray-900">Material de Costos</h3>
          <button @click="renglonPicker = null" class="p-1.5 rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>
        <div class="overflow-y-auto p-4">
          <ListaEscoger :model-value="renglonPicker.material_id ?? ''" :opciones="opcionesMaterial" placeholder="Buscar material…"
            etiqueta="Material" @update:model-value="alEscogerMaterial" />
        </div>
      </div>
    </div>
  </Teleport>
</template>
