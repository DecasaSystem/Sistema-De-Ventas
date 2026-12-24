<script setup>
/**
 * "¿Ya existe? Pasarlo" en Prefabricados (usuario, 2026-12-24): a medio hacer,
 * un mueble no se parece al terminado y se crea como nuevo uno que ya estaba.
 * Se busca el producto correcto, su stock pasa allá (con su apartado) y se
 * escoge si el que se creó se elimina o se deja en 0.
 */
import { ref, computed, watch } from 'vue'
import { XMarkIcon, PhotoIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
import { getPrefabricadosPorProducto, pasarAProducto } from '@/api/prefabricados'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useToast } from '@/composables/useToast'

const props = defineProps({
  show: { type: Boolean, default: false },
  // { id, nombre, foto_url, suelto, filas: [{ id, medida, cantidad, etapa }] }
  origen: { type: Object, default: null },
  nombreEtapa: { type: Function, default: (e) => e },
})
const emit = defineEmits(['close', 'pasado'])
const toast = useToast()

const texto      = ref('')
const resultados = ref([])
const buscando   = ref(false)
const destino    = ref(null)
const medidas    = ref({})
const quePasa    = ref('')
const guardando  = ref(false)
const error      = ref('')

const filas = computed(() => (props.origen?.filas ?? []).filter(f => f.cantidad > 0))
const total = computed(() => filas.value.reduce((s, f) => s + f.cantidad, 0))
const plural = (n) => `${n} prefabricado${n === 1 ? '' : 's'}`

let turno = 0
async function buscar() {
  const mio = ++turno
  buscando.value = true
  try {
    const { data } = await getPrefabricadosPorProducto({ search: texto.value.trim() }, { silencioso: true })
    if (mio !== turno) return   // llegó tarde: ya se buscó otra cosa
    resultados.value = data.lista.data.filter(p => props.origen?.suelto || p.id !== props.origen?.id)
  } catch {
    if (mio === turno) error.value = 'No se pudo buscar. Revisa la conexión.'
  } finally {
    if (mio === turno) buscando.value = false
  }
}
let espera = null
watch(texto, () => {
  if (!props.show) return
  error.value = ''
  clearTimeout(espera)
  espera = setTimeout(buscar, 300)
})

watch(() => props.show, (v) => {
  clearTimeout(espera)
  if (!v) { turno++; return }
  texto.value = ''
  resultados.value = []
  destino.value = null
  quePasa.value = ''
  error.value = ''
  medidas.value = Object.fromEntries(filas.value.map(f => [f.id, f.medida ?? '']))
  buscar()
})

// Las medidas que ya tiene el escogido, para tocar una en vez de escribirla.
const medidasDelDestino = computed(() => [...new Set((destino.value?.filas ?? []).map(f => f.medida).filter(Boolean))])
const opciones = computed(() => [
  { id: 'eliminar', nombre: 'Eliminar el que creé', detalle: `"${props.origen?.nombre}" se borra. Si ya se usó en el taller, queda archivado.` },
  { id: 'dejar', nombre: 'Dejarlo', detalle: 'Se queda en la lista, con 0 prefabricados.' },
].filter(o => total.value > 0 || o.id === 'eliminar'))

async function guardar() {
  if (!quePasa.value) { error.value = 'Escoge qué hacer con el que creaste.'; return }
  guardando.value = true
  error.value = ''
  try {
    const { data } = await pasarAProducto(props.origen, {
      destino_id: destino.value.id,
      que_pasa: quePasa.value,
      medidas: Object.fromEntries(filas.value.map(f => [f.id, String(medidas.value[f.id] ?? '').trim() || null])),
    })
    toast.success(data.message)
    emit('pasado')
    emit('close')
  } catch (e) {
    error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'No se pudo pasar. Revisa la conexión.'
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="show" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="emit('close')">
        <div class="absolute inset-0 bg-black/40" @click="emit('close')" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto p-5 space-y-4">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <h3 class="text-base font-bold text-gray-800">Pasar a otro producto</h3>
              <p class="text-xs text-gray-500 mt-0.5">
                "{{ origen?.nombre }}"{{ total ? ` tiene ${plural(total)}` : '' }}. Escoge cuál es de verdad.
              </p>
            </div>
            <button type="button" @click="emit('close')" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
          </div>

          <!-- 1. Cuál es -->
          <template v-if="!destino">
            <div class="relative">
              <MagnifyingGlassIcon class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
              <input v-model="texto" type="text" placeholder="Buscar el producto…" aria-label="Buscar el producto"
                class="w-full rounded-lg border border-gray-300 pl-9 pr-9 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              <IconoS v-if="buscando" class="w-4 h-4 text-purple-500 absolute right-3 top-1/2 -translate-y-1/2" />
            </div>
            <ul v-if="resultados.length" class="divide-y divide-gray-100 max-h-[55vh] overflow-y-auto">
              <li v-for="p in resultados" :key="p.id">
                <button type="button" @click="destino = p" class="w-full flex items-center gap-3 py-2 text-left hover:bg-gray-50 rounded-lg">
                  <span class="flex-shrink-0 w-14 h-14 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center">
                    <img v-if="p.foto_url" :src="cloudinaryOpt(p.foto_url, 200)" alt="" class="w-full h-full object-cover" />
                    <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
                  </span>
                  <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium text-gray-800 line-clamp-2">{{ p.nombre }}</span>
                    <span class="block text-xs text-gray-500">{{ p.categoria || 'Sin categoría' }}<template v-if="p.prefabricados"> · ya tiene {{ p.prefabricados }}</template></span>
                    <span v-if="p.por_completar" class="block text-xs text-amber-700">También creado en Prefabricados</span>
                  </span>
                </button>
              </li>
            </ul>
            <template v-else-if="!buscando">
              <QuisisteDecir :texto="texto" fuente="productos" @usar="texto = $event" />
              <p class="text-sm text-gray-500 text-center py-4">Ningún producto con ese nombre.</p>
            </template>
            <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
          </template>

          <!-- 2. Confirmar -->
          <template v-else>
            <div class="flex items-center gap-3 rounded-xl bg-purple-50 p-3">
              <div class="flex-shrink-0 w-14 h-14 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center">
                <img v-if="destino.foto_url" :src="cloudinaryOpt(destino.foto_url, 200)" :alt="destino.nombre" class="w-full h-full object-cover" />
                <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
              </div>
              <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-gray-800 line-clamp-2">{{ destino.nombre }}</p>
                <p class="text-xs text-gray-600">
                  <template v-if="destino.prefabricados">Tiene {{ destino.prefabricados }}<template v-if="total">, quedará con {{ destino.prefabricados + total }}</template></template>
                  <template v-else>{{ total ? `Quedará con ${plural(total)}` : 'No tiene prefabricados' }}</template>
                </p>
              </div>
              <button type="button" @click="destino = null; error = ''" class="text-xs font-semibold text-purple-700 flex-shrink-0 py-1">Cambiar</button>
            </div>

            <div v-for="f in filas" :key="f.id">
              <label class="block text-sm font-medium text-gray-700 mb-1" :for="'pasar-med-' + f.id">
                Medida de {{ filas.length > 1 ? `las ${f.cantidad} (${f.medida || 'sin medida'})` : (f.cantidad === 1 ? 'la que pasa' : `las ${f.cantidad} que pasan`) }}
                <span class="font-normal text-gray-400">(opcional)</span>
              </label>
              <input :id="'pasar-med-' + f.id" v-model="medidas[f.id]" type="text" maxlength="50" placeholder="Sin medida"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              <div v-if="medidasDelDestino.length" class="flex flex-wrap gap-1.5 mt-1.5">
                <button v-for="m in medidasDelDestino" :key="m" type="button" @click="medidas[f.id] = m"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', medidas[f.id] === m ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">{{ m }}</button>
              </div>
              <p v-if="f.etapa" class="text-xs text-gray-500 mt-1">Llegan hasta {{ nombreEtapa(f.etapa) }}. Si allá ya hay de esa medida, vale el paso que tenga ese producto.</p>
            </div>

            <fieldset class="min-w-0">
              <legend class="text-sm font-medium text-gray-700 mb-1.5">¿Qué hacemos con el que creaste?</legend>
              <div class="space-y-2">
                <label v-for="o in opciones" :key="o.id"
                  :class="['flex items-start gap-3 rounded-xl border p-3 cursor-pointer', quePasa === o.id ? 'border-purple-600 bg-purple-50' : 'border-gray-200']">
                  <input v-model="quePasa" type="radio" name="pasar-que" :value="o.id" class="mt-0.5" />
                  <span class="min-w-0">
                    <span class="block text-sm font-semibold text-gray-800">{{ o.nombre }}</span>
                    <span class="block text-xs text-gray-500">{{ o.detalle }}</span>
                  </span>
                </label>
              </div>
            </fieldset>

            <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
            <div class="flex gap-3">
              <button type="button" @click="emit('close')" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardar" :disabled="guardando"
                class="flex-1 bg-purple-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-purple-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="guardando" class="w-4 h-4" />
                {{ guardando ? 'Pasando…' : (total ? `Pasar ${total}` : 'Eliminar') }}<template v-if="!guardando && total && quePasa === 'eliminar'"> y eliminar</template>
              </button>
            </div>
          </template>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
