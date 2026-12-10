<script setup>
/**
 * Quitar un tipo de variante (Medida, Alerones…) de UN producto, desde la
 * papelera de Gestionar. Antes era el aviso del navegador y se borraba todo:
 * stock por medida, promociones y el enlace de las recetas (usuario,
 * 2026-12-09: "prefiero un propio para reemplazar y todo eso").
 *
 * Dice qué tiene el producto de ese tipo y pregunta si lo pasa a otro tipo
 * (cada opción a la que se llama igual; si no existe, se crea) o si se quita.
 * Si el otro tipo cambia el precio, se escribe el de cada versión o queda
 * pendiente (se vende al precio general del producto).
 */
import { ref, computed, onMounted } from 'vue'
import { XMarkIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import IconoS from '@/components/common/IconoS.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { pesos } from '@/utils/pesos'

const props = defineProps({
  productoId: { type: Number, required: true },
  tipoId:     { type: Number, required: true },
})
const emit = defineEmits(['cerrar', 'quitado'])
const toast = useToast()

const cargando    = ref(true)
const datos       = ref(null)
const modo        = ref('reemplazar')    // 'reemplazar' | 'quitar'
const reemplazoId = ref('')
const precios     = ref({})              // config_id → precio ('' = pendiente)
const seguro      = ref(false)
const quitando    = ref(false)

const base = computed(() => `/productos/${props.productoId}/variante-configs/tipo/${props.tipoId}`)

onMounted(async () => {
  try {
    const { data } = await api.get(`${base.value}/usos`)
    datos.value = data
    if (!data.otros_tipos?.length) modo.value = 'quitar'
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo ver qué tiene el producto.')
    emit('cerrar')
  } finally {
    cargando.value = false
  }
})

const versiones = computed(() => datos.value?.versiones ?? [])
const otros     = computed(() => datos.value?.otros_tipos ?? [])
// Para la lista con buscador: sus opciones, cuántas de las de este producto
// ya tiene (las demás se le crean) y si cambia el precio.
const opcionesReemplazo = computed(() => otros.value.map(t => {
  const suyas = new Set((t.opciones ?? []).map(o => clave(o.nombre)))
  const iguales = versiones.value.filter(v => suyas.has(clave(v.opcion_nombre))).length
  const ops = (t.opciones ?? []).map(o => o.nombre)
  return {
    id: t.id, nombre: t.nombre,
    detalle: versiones.value.length
      ? `${iguales} de ${versiones.value.length} se llaman igual · ${ops.length ? ops.join(', ') : 'sin opciones todavía'}`
      : (ops.join(', ') || 'Sin opciones todavía'),
    buscar: ops.join(' '),
    chip: t.afecta_precio ? 'Cambia el precio' : null, chipTono: 'ambar',
  }
}))

const reemplazo = computed(() => otros.value.find(t => t.id === Number(reemplazoId.value)) ?? null)
const reemplaza = computed(() => modo.value === 'reemplazar' && !!reemplazo.value)

const totalStock   = computed(() => versiones.value.reduce((s, v) => s + (v.stock || 0), 0))
const totalOrdenes = computed(() => versiones.value.reduce((s, v) => s + (v.ordenes || 0), 0))
const conRecetas   = computed(() => versiones.value.filter(v => v.recetas).length)

const clave = (n) => String(n ?? '').trim().toLowerCase()

// Qué le pasa a cada versión con el tipo escogido.
const destinoDe = (v) => {
  if (!reemplazo.value) return null
  const op = reemplazo.value.opciones.find(o => clave(o.nombre) === clave(v.opcion_nombre))
  if (!op) return { nombre: v.opcion_nombre, nueva: true, seQueda: false }
  return { nombre: op.nombre, nueva: false, seQueda: (reemplazo.value.opciones_del_producto ?? []).includes(op.id) }
}
const seQuedan = computed(() => versiones.value.filter(v => destinoDe(v)?.seQueda))
const nuevas   = computed(() => versiones.value.filter(v => destinoDe(v)?.nueva))

const pidePrecios = computed(() => reemplaza.value && reemplazo.value.afecta_precio)
const filasPrecio = computed(() => pidePrecios.value ? versiones.value.filter(v => !destinoDe(v)?.seQueda) : [])
const esPendiente = (v) => !(Number(precios.value[v.config_id]) > 0)
const pendientes  = computed(() => filasPrecio.value.filter(esPendiente).length)
const general     = computed(() => Number(datos.value?.producto?.precio_base) || 0)

function usarLosDeAntes() {
  const n = {}
  for (const v of filasPrecio.value) n[v.config_id] = v.precio_adicional > 0 ? v.precio_adicional : ''
  precios.value = n
}

// Sin reemplazo no se deja con órdenes por entregar: lo apartado quedaría sin medida.
const bloqueaQuitar = computed(() => modo.value === 'quitar' && totalOrdenes.value > 0)
const puede = computed(() => !cargando.value && !quitando.value && seguro.value && !bloqueaQuitar.value
  && (modo.value === 'quitar' || reemplazo.value))

async function confirmar() {
  if (!puede.value) return
  quitando.value = true
  const quedaron = pendientes.value
  try {
    const cuerpo = { reemplazar_con_id: reemplaza.value ? reemplazo.value.id : null }
    if (pidePrecios.value) {
      cuerpo.precios = Object.fromEntries(filasPrecio.value.map(v =>
        [v.config_id, esPendiente(v) ? null : Number(precios.value[v.config_id])]))
    }
    const { data } = await api.delete(base.value, { data: cuerpo })
    if (reemplaza.value) {
      toast.success(`${datos.value.tipo.nombre} → ${reemplazo.value.nombre}: ${data.pasados} ${data.pasados === 1 ? 'opción pasó' : 'opciones pasaron'}`)
      if (data.se_quedan?.length) toast.info(`Se quedaron en "${datos.value.tipo.nombre}" porque ya estaban en "${reemplazo.value.nombre}": ${data.se_quedan.join(', ')}`, 8000)
      if (pidePrecios.value && quedaron && data.pasados) toast.info(`${quedaron === 1 ? '1 precio quedó pendiente' : `${quedaron} precios quedaron pendientes`}: se vende al precio general hasta que lo pongas.`, 8000)
    } else {
      toast.success(`"${datos.value.tipo.nombre}" quitado del producto`)
    }
    emit('quitado')
  } catch (e) {
    toast.error(e.response?.data?.errors?.reemplazar_con_id?.[0] ?? e.response?.data?.message ?? 'No se pudo quitar.')
  } finally {
    quitando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center bg-black/40" @click.self="emit('cerrar')">
      <div role="dialog" aria-modal="true" class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200 shrink-0">
          <div class="min-w-0">
            <h3 class="text-base font-bold text-gray-800">Quitar tipo de variante</h3>
            <p class="text-xs text-gray-500 truncate">
              <template v-if="datos">{{ datos.producto.nombre }} · {{ datos.tipo.nombre }}</template>
              <template v-else>Buscando…</template>
            </p>
          </div>
          <button @click="emit('cerrar')" class="text-gray-400 hover:text-gray-600 p-1" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">
          <div v-if="cargando" class="flex items-center gap-2 text-sm text-gray-500">
            <IconoS class="w-4 h-4 text-blue-500" /> Buscando qué tiene…
          </div>

          <template v-else-if="datos">
            <!-- Lo que tiene el producto de este tipo -->
            <div>
              <p class="text-sm text-gray-700 mb-1.5">
                Este producto tiene <b>{{ versiones.length }}</b> {{ versiones.length === 1 ? 'opción' : 'opciones' }} de "{{ datos.tipo.nombre }}"<template v-if="totalStock">, con <b>{{ totalStock }}</b> en inventario</template><template v-if="totalOrdenes"> y <b>{{ totalOrdenes }}</b> {{ totalOrdenes === 1 ? 'orden' : 'órdenes' }} por entregar</template>:
              </p>
              <ul class="rounded-xl border border-gray-200 divide-y divide-gray-100 max-h-48 overflow-y-auto">
                <li v-for="v in versiones" :key="v.config_id" class="flex items-center gap-2 px-3 py-2">
                  <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-gray-800 truncate">{{ v.opcion_nombre }}</p>
                    <p class="text-xs text-gray-500">
                      <template v-if="datos.tipo.afecta_precio">{{ v.precio_adicional > 0 ? pesos(v.precio_adicional) : 'precio general' }}</template>
                      <template v-else>Sin precio propio</template>
                      <template v-if="v.stock"> · {{ v.stock }} en inventario</template>
                      <template v-if="v.ordenes"> · {{ v.ordenes }} por entregar</template>
                      <template v-if="v.recetas"> · receta de costo</template>
                    </p>
                  </div>
                  <span v-if="reemplaza" :class="['text-xs font-semibold rounded-full px-2 py-0.5 shrink-0',
                    destinoDe(v).seQueda ? 'bg-amber-100 text-amber-700' : destinoDe(v).nueva ? 'bg-blue-100 text-blue-700' : 'bg-emerald-100 text-emerald-700']">
                    {{ destinoDe(v).seQueda ? 'Ya la tiene' : destinoDe(v).nueva ? 'Se crea' : `→ ${destinoDe(v).nombre}` }}
                  </span>
                </li>
              </ul>
            </div>

            <fieldset class="space-y-2 min-w-0">
              <legend class="text-sm font-semibold text-gray-700 mb-1.5">¿Lo reemplazas por otro tipo?</legend>

              <div :class="['rounded-xl border-2 transition-colors', modo === 'reemplazar' ? 'border-blue-500 bg-blue-50' : 'border-gray-200', otros.length ? '' : 'opacity-50']">
              <label :class="['flex gap-3 px-3 py-2.5', otros.length ? 'cursor-pointer' : '']">
                <input v-model="modo" type="radio" value="reemplazar" :disabled="!otros.length" class="mt-0.5 accent-blue-600" />
                <span class="flex-1 min-w-0">
                  <span class="block text-sm font-medium text-gray-800">Reemplazarlo por otro tipo</span>
                  <span class="block text-xs text-gray-500">
                    <template v-if="!otros.length">No hay otro tipo de variante. Créalo primero en Variantes si lo quieres usar.</template>
                    <template v-else>Solo en este producto. Cada opción pasa a la del otro tipo que se llama igual y conserva su stock, lo apartado, sus recetas y sus órdenes.</template>
                  </span>
                </span>
              </label>
              <div v-if="modo === 'reemplazar' && otros.length" class="px-3 pb-3 space-y-2">
                <ListaEscoger v-model="reemplazoId" :opciones="opcionesReemplazo"
                  placeholder="Buscar tipo u opción…" etiqueta="Tipo que lo reemplaza" />
                  <span v-if="reemplaza && nuevas.length" class="block text-xs text-gray-500">
                    "{{ reemplazo.nombre }}" no tiene {{ nuevas.map(v => v.opcion_nombre).join(', ') }}: {{ nuevas.length === 1 ? 'se le crea' : 'se le crean' }}.
                  </span>
                  <span v-if="reemplaza && seQuedan.length" class="flex gap-1.5 text-xs text-amber-700">
                    <ExclamationTriangleIcon class="w-4 h-4 shrink-0" />
                    <span>El producto ya tiene {{ seQuedan.map(v => v.opcion_nombre).join(', ') }} en "{{ reemplazo.nombre }}": no se juntan, {{ seQuedan.length === 1 ? 'esa se queda' : 'esas se quedan' }} en "{{ datos.tipo.nombre }}".</span>
                  </span>
              </div>
              </div>

              <label :class="['flex gap-3 rounded-xl border-2 px-3 py-2.5 cursor-pointer transition-colors', modo === 'quitar' ? 'border-blue-500 bg-blue-50' : 'border-gray-200']">
                <input v-model="modo" type="radio" value="quitar" class="mt-0.5 accent-blue-600" />
                <span class="flex-1 min-w-0">
                  <span class="block text-sm font-medium text-gray-800">Quitarlo sin reemplazar</span>
                  <span class="block text-xs text-gray-500">
                    El producto se queda sin "{{ datos.tipo.nombre }}"<template v-if="totalStock">: se pierde el stock repartido por {{ datos.tipo.nombre.toLowerCase() }} ({{ totalStock }})</template><template v-if="conRecetas">, las recetas de cada opción quedan sueltas</template> y sus promociones se borran. Las órdenes ya hechas conservan lo que dicen.
                  </span>
                  <span v-if="bloqueaQuitar" class="mt-2 flex gap-1.5 text-xs text-red-600">
                    <ExclamationTriangleIcon class="w-4 h-4 shrink-0" />
                    <span>Hay {{ totalOrdenes }} {{ totalOrdenes === 1 ? 'orden' : 'órdenes' }} por entregar con estas opciones. Reemplázalo por otro tipo para que no queden sin medida.</span>
                  </span>
                </span>
              </label>
            </fieldset>

            <!-- Precio de cada versión con el tipo nuevo -->
            <section v-if="filasPrecio.length" class="space-y-2">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <h4 class="text-sm font-semibold text-gray-700">Precio con "{{ reemplazo.nombre }}"</h4>
                  <p class="text-xs text-gray-500">"{{ reemplazo.nombre }}" cambia el precio. Escribe el de cada opción o déjalo pendiente: se vende al precio general hasta que lo pongas.</p>
                </div>
                <span :class="['text-xs font-semibold rounded-full px-2 py-0.5 shrink-0',
                  pendientes ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700']">
                  {{ pendientes ? `${pendientes} pendiente${pendientes === 1 ? '' : 's'}` : 'Todos con precio' }}
                </span>
              </div>
              <div class="flex gap-2">
                <button type="button" @click="usarLosDeAntes"
                  class="text-xs font-semibold rounded-full px-3 py-1 bg-gray-100 text-gray-700 hover:bg-gray-200">Usar los de antes</button>
                <button type="button" @click="precios = {}"
                  class="text-xs font-semibold rounded-full px-3 py-1 bg-gray-100 text-gray-700 hover:bg-gray-200">Dejar todos pendientes</button>
              </div>
              <ul class="rounded-xl border border-gray-200 divide-y divide-gray-100">
                <li v-for="v in filasPrecio" :key="v.config_id" class="px-3 py-2.5">
                  <div class="flex items-center justify-between gap-2">
                    <p class="text-sm font-medium text-gray-800 truncate">{{ destinoDe(v).nombre }}</p>
                    <p class="text-xs text-gray-500 shrink-0">antes {{ v.precio_adicional > 0 ? pesos(v.precio_adicional) : 'precio general' }}</p>
                  </div>
                  <div class="mt-1.5 flex items-center gap-2">
                    <div class="relative flex-1">
                      <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-gray-400 pointer-events-none">$</span>
                      <InputPesos v-model="precios[v.config_id]" permite-vacio placeholder="Pendiente"
                        :aria-label="`Precio de ${destinoDe(v).nombre}`"
                        :class="['w-full border rounded-lg pl-7 pr-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500',
                          esPendiente(v) ? 'border-amber-300' : 'border-gray-300']" />
                    </div>
                    <button v-if="v.precio_adicional > 0 && Number(precios[v.config_id]) !== v.precio_adicional" type="button"
                      @click="precios[v.config_id] = v.precio_adicional"
                      class="text-xs font-semibold text-blue-600 hover:text-blue-700 whitespace-nowrap">Usar {{ pesos(v.precio_adicional) }}</button>
                  </div>
                  <p v-if="esPendiente(v)" class="mt-1 text-xs text-amber-700">
                    Pendiente: se vende a {{ general > 0 ? pesos(general) : 'el precio general' }} mientras tanto.
                  </p>
                </li>
              </ul>
            </section>

            <label class="flex items-start gap-2.5 text-sm text-gray-700 cursor-pointer select-none">
              <input v-model="seguro" type="checkbox" class="mt-0.5 accent-red-600" />
              <span>Sí, estoy seguro de quitar "{{ datos.tipo.nombre }}" de {{ datos.producto.nombre }}.</span>
            </label>
          </template>
        </div>

        <div class="flex gap-2 px-5 py-4 border-t border-gray-200 shrink-0">
          <button @click="emit('cerrar')" class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm text-gray-600 hover:bg-gray-50">Cancelar</button>
          <button @click="confirmar" :disabled="!puede"
            class="flex-1 py-2.5 rounded-xl bg-red-600 text-white text-sm font-semibold hover:bg-red-700 disabled:opacity-40 flex items-center justify-center gap-1.5">
            <IconoS v-if="quitando" class="w-4 h-4" />
            {{ quitando ? 'Quitando…' : (reemplaza ? 'Reemplazar' : 'Quitar') }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
