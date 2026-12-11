<script setup>
/**
 * Eliminar una opción de variante ("1.40" de Medida) o un tipo entero, desde
 * Configuración de variantes. Copia de "Archivar material" de Costos (usuario,
 * 2026-12-07): antes se borraba de una, sin preguntar ni decir dónde se usaba.
 *
 * - Opción: dice en qué productos está (precio, stock, órdenes, recetas) y
 *   pregunta si se pasa a otra opción del mismo tipo o si se deja como está.
 * - Tipo: dice en qué productos está y pregunta si sus productos pasan a otro
 *   tipo (las opciones que se llaman igual se juntan) o si se deja como está.
 *
 * En los dos casos, lo que un producto ya tiene no se borra: sigue con su
 * precio y su stock. Solo deja de ofrecerse para agregarlo a otros productos.
 *
 * Si se reemplaza por una variante que cambia el precio (Medida), el precio de
 * antes ya no sirve y no es el mismo en todos los productos: se escribe el de
 * cada uno o se deja pendiente (usuario, 2026-12-09). Pendiente = se vende al
 * precio general del producto (0, como cualquier versión sin precio).
 */
import { ref, computed, onMounted } from 'vue'
import { XMarkIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import IconoS from '@/components/common/IconoS.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { pesos } from '@/utils/pesos'
import { cloudinaryOpt } from '@/utils/cloudinary'

const props = defineProps({
  clase: { type: String, required: true },          // 'opcion' | 'tipo'
  item:  { type: Object, required: true },          // { id, nombre }
  tipo:  { type: Object, default: null },           // el tipo de la opción
})
const emit = defineEmits(['cerrar', 'eliminado'])
const toast = useToast()

const esOpcion   = computed(() => props.clase === 'opcion')
const usos       = ref([])
const otras      = ref([])
const cargando   = ref(true)
const modo       = ref('reemplazar')   // 'reemplazar' | 'dejar'
const reemplazoId = ref('')
const seguro     = ref(false)
const eliminando = ref(false)
const afectaPrecio = ref(false)       // el tipo de la opción cambia el precio
const precios    = ref({})            // config_id → precio nuevo ('' = pendiente)

const base = computed(() => esOpcion.value ? `/tipos-variante/opciones/${props.item.id}` : `/tipos-variante/${props.item.id}`)

onMounted(async () => {
  try {
    const { data } = await api.get(`${base.value}/usos`)
    usos.value  = data.usos ?? []
    // Con qué se reemplaza: otra opción del mismo tipo, o (al eliminar un tipo) otro tipo.
    otras.value = (esOpcion.value ? data.otras_opciones : data.otros_tipos) ?? []
    afectaPrecio.value = !!data.tipo?.afecta_precio
    if (!usos.value.length || !otras.value.length) modo.value = 'dejar'
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo ver dónde se usa.')
    emit('cerrar')
  } finally {
    cargando.value = false
  }
})

// Para la lista con buscador. Opción: cuántos de estos productos ya la tienen
// (esos no se pasan). Tipo: sus opciones y si cambia el precio.
const opcionesReemplazo = computed(() => otras.value.map(o => {
  if (esOpcion.value) {
    const ya = usos.value.filter(u => (u.opciones_del_tipo ?? []).includes(o.id)).length
    return { id: o.id, nombre: o.nombre, chip: ya ? `${ya} ya la ${ya === 1 ? 'tiene' : 'tienen'}` : null, chipTono: 'ambar' }
  }
  const ops = (o.opciones ?? []).map(x => x.nombre)
  return {
    id: o.id, nombre: o.nombre,
    detalle: ops.length ? ops.join(', ') : 'Sin opciones todavía',
    buscar: ops.join(' '),
    chip: o.afecta_precio ? 'Cambia el precio' : null, chipTono: 'ambar',
  }
}))

const reemplazo = computed(() => otras.value.find(o => o.id === Number(reemplazoId.value)) ?? null)
const reemplaza = computed(() => !!usos.value.length && modo.value === 'reemplazar')

// Productos que ya tienen la opción escogida: esos no se pasan (quedarían
// con dos versiones iguales) y siguen con la que se elimina.
const yaLaTienen = computed(() => esOpcion.value && reemplazo.value
  ? usos.value.filter(u => (u.opciones_del_tipo ?? []).includes(reemplazo.value.id))
  : [])

// Al reemplazar un tipo: qué opciones de sus productos ya existen en el otro (se juntan).
const seJuntan = computed(() => {
  if (esOpcion.value || !reemplazo.value) return []
  const delOtro = new Set((reemplazo.value.opciones ?? []).map(o => o.nombre.trim().toLowerCase()))
  const propias = [...new Set(usos.value.flatMap(u => u.opciones ?? []))]
  return propias.filter(n => delOtro.has(n.trim().toLowerCase()))
})

const totalStock   = computed(() => usos.value.reduce((s, u) => s + (u.stock || 0), 0))
const totalOrdenes = computed(() => usos.value.reduce((s, u) => s + (u.ordenes || 0), 0))

const puede = computed(() => !cargando.value && !eliminando.value && seguro.value && (!reemplaza.value || reemplazo.value))

function precio(u) {
  return u.precio_adicional > 0 ? pesos(u.precio_adicional) : 'precio del producto'
}

// ¿Se pide el precio nuevo? Solo si lo que queda cambia el precio: la misma
// opción de Medida, o el tipo escogido si es uno que cambia el precio.
const pidePrecios = computed(() => reemplaza.value && !!reemplazo.value
  && (esOpcion.value ? afectaPrecio.value : !!reemplazo.value.afecta_precio))

// Una fila por versión que se pasa. Los que ya tienen la opción no se pasan.
const filasPrecio = computed(() => {
  if (!pidePrecios.value) return []
  if (esOpcion.value) {
    return usos.value.filter(u => !yaLaTienen.value.includes(u)).map(u => ({
      config_id: u.config_id, producto: u.producto_nombre, foto: u.foto_url,
      version: `${props.item.nombre} → ${reemplazo.value.nombre}`,
      antes: Number(u.precio_adicional) || 0, general: Number(u.precio_base) || 0,
    }))
  }
  return usos.value.flatMap(u => (u.versiones ?? []).map(v => ({
    config_id: v.config_id, producto: u.producto_nombre, foto: u.foto_url,
    version: v.opcion_nombre,
    antes: Number(v.precio_adicional) || 0, general: Number(u.precio_base) || 0,
  })))
})

const esPendiente = (f) => !(Number(precios.value[f.config_id]) > 0)
const pendientes  = computed(() => filasPrecio.value.filter(esPendiente).length)

function usarLosDeAntes() {
  const n = {}
  for (const f of filasPrecio.value) n[f.config_id] = f.antes > 0 ? f.antes : ''
  precios.value = n
}
function dejarTodosPendientes() { precios.value = {} }

async function eliminar() {
  if (!puede.value) return
  eliminando.value = true
  const conPrecios = pidePrecios.value
  const quedaron = pendientes.value
  try {
    const cuerpo = { reemplazar_con_id: reemplaza.value ? reemplazo.value.id : null }
    if (conPrecios) {
      cuerpo.precios = Object.fromEntries(filasPrecio.value.map(f =>
        [f.config_id, esPendiente(f) ? null : Number(precios.value[f.config_id])]))
    }
    const { data } = await api.delete(base.value, { data: cuerpo })
    if (reemplaza.value && data?.pasados) {
      const que = esOpcion.value ? `${data.pasados} producto${data.pasados === 1 ? '' : 's'}` : `${data.pasados} versión${data.pasados === 1 ? '' : 'es'} de productos`
      toast.success(`"${props.item.nombre}" eliminad${esOpcion.value ? 'a' : 'o'}: ${que} pasaron a "${reemplazo.value.nombre}"`)
    } else {
      toast.success(`${esOpcion.value ? 'Opción' : 'Tipo'} "${props.item.nombre}" eliminad${esOpcion.value ? 'a' : 'o'}`)
    }
    if (data?.se_quedan?.length) {
      toast.info(`Se quedaron con "${props.item.nombre}" porque ya tenían "${reemplazo.value.nombre}": ${data.se_quedan.join(', ')}`, 8000)
    }
    if (conPrecios && quedaron && data?.pasados) {
      toast.info(`${quedaron === 1 ? '1 precio quedó pendiente' : `${quedaron} precios quedaron pendientes`}: se ${quedaron === 1 ? 'vende' : 'venden'} al precio general del producto hasta que lo pongas en Gestionar.`, 8000)
    }
    emit('eliminado', { reemplazo: reemplaza.value ? reemplazo.value : null })
  } catch (e) {
    toast.error(e.response?.data?.errors?.reemplazar_con_id?.[0] ?? e.response?.data?.message ?? 'No se pudo eliminar.')
  } finally {
    eliminando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center bg-black/40" @click.self="emit('cerrar')">
      <div role="dialog" aria-modal="true" class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200 shrink-0">
          <div class="min-w-0">
            <h3 class="text-base font-bold text-gray-800">{{ esOpcion ? 'Eliminar opción' : 'Eliminar tipo de variante' }}</h3>
            <p class="text-xs text-gray-400 truncate">
              <template v-if="esOpcion && tipo">{{ tipo.nombre }} · </template>{{ item.nombre }}
            </p>
          </div>
          <button @click="emit('cerrar')" class="text-gray-400 hover:text-gray-600 p-1" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>

        <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">
          <div v-if="cargando" class="flex items-center gap-2 text-sm text-gray-400">
            <IconoS class="w-4 h-4 text-blue-500" /> Buscando dónde se usa…
          </div>

          <p v-else-if="!usos.length" class="text-sm text-gray-600">
            Ningún producto {{ esOpcion ? 'tiene esta opción' : 'usa este tipo' }}. Se puede eliminar sin afectar nada.
          </p>

          <template v-else>
            <div>
              <p class="text-sm text-gray-700 mb-1.5">
                {{ esOpcion ? 'La tienen' : 'Lo usan' }} <b>{{ usos.length }}</b> {{ usos.length === 1 ? 'producto' : 'productos' }}<template v-if="totalStock">, con <b>{{ totalStock }}</b> en inventario</template><template v-if="totalOrdenes"> y <b>{{ totalOrdenes }}</b> {{ totalOrdenes === 1 ? 'orden' : 'órdenes' }}</template>:
              </p>
              <ul class="rounded-xl border border-gray-200 divide-y divide-gray-100 max-h-52 overflow-y-auto">
                <li v-for="u in usos" :key="u.config_id ?? u.producto_id" class="flex items-center gap-2.5 px-3 py-2">
                  <img v-if="u.foto_url" :src="cloudinaryOpt(u.foto_url, 80)" alt="" data-sin-visor class="w-8 h-8 rounded-lg object-cover bg-gray-100 shrink-0" />
                  <div v-else class="w-8 h-8 rounded-lg bg-gray-100 shrink-0"></div>
                  <div class="min-w-0 flex-1">
                    <p class="text-xs font-medium text-gray-800 truncate">{{ u.producto_nombre }}</p>
                    <p class="text-xs text-gray-500">
                      <template v-if="esOpcion">
                        {{ precio(u) }}
                        <template v-if="u.stock"> · {{ u.stock }} en inventario</template>
                        <template v-if="u.ordenes"> · {{ u.ordenes }} {{ u.ordenes === 1 ? 'orden' : 'órdenes' }}</template>
                        <template v-if="u.recetas"> · receta de costo</template>
                      </template>
                      <template v-else>
                        {{ u.opciones.join(', ') }}<template v-if="u.stock"> · {{ u.stock }} en inventario</template>
                      </template>
                    </p>
                  </div>
                  <span v-if="reemplaza && yaLaTienen.includes(u)" class="text-xs font-semibold rounded-full px-2 py-0.5 bg-amber-100 text-amber-700 shrink-0">Ya tiene {{ reemplazo.nombre }}</span>
                </li>
              </ul>
            </div>

            <fieldset class="space-y-2 min-w-0">
              <legend class="text-sm font-semibold text-gray-700 mb-1.5">¿Lo reemplazas por otra variante?</legend>
              <div :class="['rounded-xl border-2 transition-colors', modo === 'reemplazar' ? 'border-blue-500 bg-blue-50' : 'border-gray-200', otras.length ? '' : 'opacity-50']">
              <label :class="['flex gap-3 px-3 py-2.5', otras.length ? 'cursor-pointer' : '']">
                <input v-model="modo" type="radio" value="reemplazar" :disabled="!otras.length" class="mt-0.5 accent-blue-600" />
                <span class="flex-1 min-w-0">
                  <span class="block text-sm font-medium text-gray-800">{{ esOpcion ? 'Reemplazarla por otra opción' : 'Reemplazarlo por otro tipo' }}</span>
                  <span class="block text-xs text-gray-500">
                    <template v-if="!otras.length && esOpcion">"{{ tipo?.nombre }}" no tiene otra opción. Créala primero si la quieres usar.</template>
                    <template v-else-if="!otras.length">No hay otro tipo de variante. Créalo primero si lo quieres usar.</template>
                    <template v-else-if="esOpcion && afectaPrecio">La versión de cada producto pasa a llamarse con la otra y conserva su stock, sus recetas y lo apartado. El precio nuevo de cada producto lo escribes abajo. Las órdenes ya hechas no cambian.</template>
                    <template v-else-if="esOpcion">La versión de cada producto pasa a llamarse con la otra y conserva su precio, su stock, sus recetas y lo apartado. Las órdenes ya hechas no cambian.</template>
                    <template v-else>Sus productos pasan al otro tipo. Cada opción se junta con la del otro que se llama igual; si no existe, se pasa con su nombre. Stock, recetas y lo apartado siguen con cada versión; si el otro tipo cambia el precio, lo escribes abajo.</template>
                  </span>
                </span>
              </label>
              <div v-if="modo === 'reemplazar' && otras.length" class="px-3 pb-3 space-y-2">
                <ListaEscoger v-model="reemplazoId" :opciones="opcionesReemplazo"
                  :placeholder="esOpcion ? 'Buscar opción…' : 'Buscar tipo u opción…'"
                  :etiqueta="esOpcion ? 'Opción que la reemplaza' : 'Tipo que lo reemplaza'" />
                  <span v-if="modo === 'reemplazar' && !esOpcion && reemplazo" class="block text-xs text-gray-500">
                    <template v-if="seJuntan.length">Se juntan con las de "{{ reemplazo.nombre }}": {{ seJuntan.join(', ') }}. Un producto que ya tenga esa misma opción en "{{ reemplazo.nombre }}" se queda como está.</template>
                    <template v-else>Ninguna opción se llama igual: todas pasan a "{{ reemplazo.nombre }}" con su nombre.</template>
                  </span>
                  <span v-if="modo === 'reemplazar' && yaLaTienen.length" class="flex gap-1.5 text-xs text-amber-700">
                    <ExclamationTriangleIcon class="w-4 h-4 shrink-0" />
                    <span>{{ yaLaTienen.length === 1 ? 'Un producto ya tiene' : `${yaLaTienen.length} productos ya tienen` }} "{{ reemplazo.nombre }}": no se juntan, {{ yaLaTienen.length === 1 ? 'se queda' : 'se quedan' }} con las dos. {{ yaLaTienen.length === 1 ? 'Revísalo' : 'Revísalos' }} en Gestionar.</span>
                  </span>
              </div>
              </div>
              <label :class="['flex gap-3 rounded-xl border-2 px-3 py-2.5 cursor-pointer transition-colors', modo === 'dejar' ? 'border-blue-500 bg-blue-50' : 'border-gray-200']">
                <input v-model="modo" type="radio" value="dejar" class="mt-0.5 accent-blue-600" />
                <span>
                  <span class="block text-sm font-medium text-gray-800">No reemplazar</span>
                  <span class="block text-xs text-gray-500">Esos productos {{ esOpcion ? 'la' : 'lo' }} siguen teniendo con su precio y su stock; solo deja de ofrecerse para agregar{{ esOpcion ? 'la' : 'lo' }} a otros.</span>
                </span>
              </label>
            </fieldset>

            <!-- Precio de cada producto con la variante nueva: cada uno vale distinto. -->
            <section v-if="filasPrecio.length" class="space-y-2">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <h4 class="text-sm font-semibold text-gray-700">Precio con "{{ reemplazo.nombre }}"</h4>
                  <p class="text-xs text-gray-500">Escribe el de cada producto o déjalo pendiente: se vende al precio general hasta que lo pongas.</p>
                </div>
                <span :class="['text-xs font-semibold rounded-full px-2 py-0.5 shrink-0',
                  pendientes ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700']">
                  {{ pendientes ? `${pendientes} pendiente${pendientes === 1 ? '' : 's'}` : 'Todos con precio' }}
                </span>
              </div>
              <div class="flex gap-2">
                <button type="button" @click="usarLosDeAntes"
                  class="text-xs font-semibold rounded-full px-3 py-1 bg-gray-100 text-gray-700 hover:bg-gray-200">Usar los de antes</button>
                <button type="button" @click="dejarTodosPendientes"
                  class="text-xs font-semibold rounded-full px-3 py-1 bg-gray-100 text-gray-700 hover:bg-gray-200">Dejar todos pendientes</button>
              </div>
              <ul class="rounded-xl border border-gray-200 divide-y divide-gray-100">
                <li v-for="f in filasPrecio" :key="f.config_id" class="px-3 py-2.5">
                  <div class="flex items-center gap-2.5">
                    <img v-if="f.foto" :src="cloudinaryOpt(f.foto, 80)" alt="" data-sin-visor class="w-8 h-8 rounded-lg object-cover bg-gray-100 shrink-0" />
                    <div v-else class="w-8 h-8 rounded-lg bg-gray-100 shrink-0"></div>
                    <div class="min-w-0 flex-1">
                      <p class="text-xs font-medium text-gray-800 truncate">{{ f.producto }}</p>
                      <p class="text-xs text-gray-500 truncate">{{ f.version }} · antes {{ f.antes > 0 ? pesos(f.antes) : 'precio general' }}</p>
                    </div>
                  </div>
                  <div class="mt-2 flex items-center gap-2">
                    <div class="relative flex-1">
                      <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-gray-400 pointer-events-none">$</span>
                      <InputPesos v-model="precios[f.config_id]" permite-vacio placeholder="Pendiente"
                        :aria-label="`Precio de ${f.producto} con ${reemplazo.nombre}`"
                        :class="['w-full border rounded-lg pl-7 pr-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500',
                          esPendiente(f) ? 'border-amber-300' : 'border-gray-300']" />
                    </div>
                    <button v-if="f.antes > 0 && Number(precios[f.config_id]) !== f.antes" type="button"
                      @click="precios[f.config_id] = f.antes"
                      class="text-xs font-semibold text-blue-600 hover:text-blue-700 whitespace-nowrap">Usar {{ pesos(f.antes) }}</button>
                  </div>
                  <p v-if="esPendiente(f)" class="mt-1 text-xs text-amber-700">
                    Pendiente: se vende a {{ f.general > 0 ? pesos(f.general) : 'el precio general' }} mientras tanto.
                  </p>
                </li>
              </ul>
            </section>
          </template>

          <label v-if="!cargando" class="flex items-start gap-2.5 text-sm text-gray-700 cursor-pointer select-none">
            <input v-model="seguro" type="checkbox" class="mt-0.5 accent-red-600" />
            <span>Sí, estoy seguro de eliminar {{ esOpcion ? 'la opción' : 'el tipo' }} "{{ item.nombre }}".</span>
          </label>
        </div>

        <div class="flex gap-2 px-5 py-4 border-t border-gray-200 shrink-0">
          <button @click="emit('cerrar')" class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm text-gray-600 hover:bg-gray-50">Cancelar</button>
          <button @click="eliminar" :disabled="!puede"
            class="flex-1 py-2.5 rounded-xl bg-red-600 text-white text-sm font-semibold hover:bg-red-700 disabled:opacity-40 flex items-center justify-center gap-1.5">
            <IconoS v-if="eliminando" class="w-4 h-4" />
            {{ eliminando ? 'Eliminando…' : (reemplaza && reemplazo ? 'Reemplazar y eliminar' : 'Eliminar') }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
