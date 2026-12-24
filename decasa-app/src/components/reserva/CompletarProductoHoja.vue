<script setup>
/**
 * Completar un producto que creó el sistema desde un prefabricado (usuario,
 * 2026-12-12): "si pasa a producto terminado… se crea automáticamente con el
 * nombre que le hayan puesto; le quedaría añadirle el precio, el material,
 * etc., todo lo que pide el módulo de inventario a la hora de crear un
 * producto nuevo". Mismos campos que "Agregar producto" de Inventario.
 *
 * Hasta completarlo queda apagado: Elena y el catálogo no lo ven (no se
 * ofrece a $0). Al guardar se prende y queda en las tiendas escogidas.
 *
 * Con `editar` cambia uno que ya está a la venta (botón Editar de la Reserva):
 * los mismos datos, sin escoger tiendas.
 */
import { ref, computed, watch } from 'vue'
import { XMarkIcon, PhotoIcon, CameraIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import api from '@/api'
import { getTiendas } from '@/api/tiendas'
import { completarProductoPrefabricado, getDatosProductoPrefabricado } from '@/api/prefabricados'
import { comprimirImagen, comprimirAlTomar } from '@/utils/comprimirImagen'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useToast } from '@/composables/useToast'

const props = defineProps({
  show: { type: Boolean, default: false },
  // { id, nombre, categoria?, foto_url?, medidas? }
  producto: { type: Object, default: null },
  editar: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'completado'])
const toast = useToast()

const form = ref({})
const categorias = ref([])
const categoriaNueva = ref(false)
const tiendas = ref([])
const tiendasSel = ref([])
const fotoFile = ref(null)
const fotoVista = ref('')
const guardando = ref(false)
const error = ref('')
// Al editar no se guarda hasta tener los datos de hoy: si no, se borrarían.
const datosListos = ref(true)

const TAPIZADAS = /sofa|sofá|silla|modular|butaco|poltrona/i

watch(() => props.show, async (v) => {
  if (!v || !props.producto) return
  const p = props.producto
  datosListos.value = !props.editar
  form.value = {
    nombre: p.nombre ?? '', categoria: p.categoria ?? '', precio_base: '',
    medidas: p.medidas ?? '', material: '', descripcion: p.descripcion ?? '',
    personalizable: false, es_tapizado: TAPIZADAS.test(p.nombre ?? ''),
  }
  categoriaNueva.value = false
  fotoFile.value = null
  fotoVista.value = p.foto_url ?? ''
  error.value = ''
  // Lo que ya se escribió al crearlo en Prefabricados (categoría, precio,
  // material, descripción…): que no se pierda al completarlo (2026-12-21).
  getDatosProductoPrefabricado(p.id).then(({ data }) => {
    if (!props.show || props.producto?.id !== p.id) return
    form.value = {
      ...form.value,
      nombre: data.nombre ?? form.value.nombre,
      categoria: data.categoria ?? form.value.categoria,
      precio_base: Number(data.precio_base) > 0 ? Number(data.precio_base) : form.value.precio_base,
      medidas: data.medidas ?? form.value.medidas,
      material: data.material ?? form.value.material,
      descripcion: data.descripcion ?? form.value.descripcion,
      personalizable: !!data.personalizable,
      es_tapizado: !!data.es_tapizado || form.value.es_tapizado,
    }
    if (props.editar) form.value.es_tapizado = !!data.es_tapizado
    datosListos.value = true
    if (!fotoFile.value && data.foto_url) fotoVista.value = data.foto_url
    if (form.value.categoria && categorias.value.length && !categorias.value.includes(form.value.categoria)) categoriaNueva.value = true
  }).catch(() => { if (props.editar) error.value = 'No se pudieron cargar los datos del producto. Cierra y vuelve a abrir.' })
  try {
    const [c, t] = await Promise.all([api.get('/productos/categorias', { silencioso: true }), getTiendas()])
    categorias.value = (c.data ?? []).filter(Boolean)
    tiendas.value = (t.data ?? []).filter(x => !x.es_fabrica && x.activa !== false && x.activa !== 0)
    tiendasSel.value = tiendas.value.map(x => x.id)
    if (form.value.categoria && !categorias.value.includes(form.value.categoria)) categoriaNueva.value = true
  } catch {}
}, { immediate: true })

function escogerCategoria(e) {
  const v = e.target.value
  if (v === '__nueva__') { categoriaNueva.value = true; form.value.categoria = '' }
  else {
    categoriaNueva.value = false
    form.value.categoria = v
    if (TAPIZADAS.test(v)) form.value.es_tapizado = true
  }
}

async function escogerFoto(e) {
  const f = e.target.files?.[0]
  e.target.value = ''
  if (!f) return
  fotoVista.value = URL.createObjectURL(f)
  // Copiada a memoria ya: la de la cámara Android la puede borrar antes de guardar.
  fotoFile.value = await comprimirAlTomar(f)
}

const todasTiendas = computed(() => tiendas.value.length && tiendasSel.value.length === tiendas.value.length)
function alternarTodas() {
  tiendasSel.value = todasTiendas.value ? [] : tiendas.value.map(t => t.id)
}

async function guardar() {
  error.value = ''
  if (!form.value.nombre.trim()) { error.value = 'Escribe el nombre.'; return }
  if (!Number(form.value.precio_base) || Number(form.value.precio_base) < 1) { error.value = 'Escribe el precio de venta.'; return }
  if (!props.editar && !tiendasSel.value.length) { error.value = 'Escoge al menos una tienda.'; return }
  guardando.value = true
  try {
    let foto_url
    if (fotoFile.value) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(fotoFile.value), 'producto.jpg')
      const { data } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      foto_url = data.url
    }
    const datos = {
      ...form.value,
      nombre: form.value.nombre.trim(),
      categoria: form.value.categoria.trim() || null,
      precio_base: Number(form.value.precio_base),
      ...(foto_url ? { foto_url } : {}),
    }
    const { data } = props.editar
      ? await api.patch(`/productos/${props.producto.id}`, datos)
      : await completarProductoPrefabricado(props.producto.id, { ...datos, tiendas: tiendasSel.value })
    toast.success(props.editar ? `"${data.nombre}" quedó actualizado.` : `"${data.nombre}" ya está en el inventario y se puede vender.`)
    emit('completado', data)
    emit('close')
  } catch (e) {
    error.value = e.response?.data?.message || Object.values(e.response?.data?.errors || {})[0]?.[0] || 'No se pudo guardar.'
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
              <h3 class="text-base font-bold text-gray-800">{{ editar ? 'Editar producto' : 'Completar producto' }}</h3>
              <p class="text-xs text-gray-500 mt-0.5">{{ editar ? 'Es el mismo producto de Inventario: el cambio se ve en todas las tiendas.' : 'Salió de Prefabricados y no estaba en el inventario. Con esto queda a la venta.' }}</p>
            </div>
            <button type="button" @click="emit('close')" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
          </div>

          <!-- Foto -->
          <div class="flex items-center gap-3">
            <div class="w-16 h-16 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center flex-shrink-0">
              <img v-if="fotoVista" :src="fotoFile ? fotoVista : cloudinaryOpt(fotoVista, 200)" alt="" class="w-full h-full object-cover" data-sin-visor />
              <PhotoIcon v-else class="w-7 h-7 text-gray-300" />
            </div>
            <!-- Con la cámara ahí mismo o de la galería (usuario, 2026-12-21). -->
            <div class="min-w-0 space-y-1.5">
              <p class="text-xs text-gray-500">{{ fotoVista ? 'Cambiar la foto' : 'Foto del producto' }}</p>
              <div class="flex flex-wrap gap-2">
                <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-blue-600 text-white text-xs font-semibold cursor-pointer">
                  <CameraIcon class="w-4 h-4" /> Tomar foto
                  <input type="file" accept="image/*" capture="environment" class="hidden" @change="escogerFoto" />
                </label>
                <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-gray-300 text-gray-700 text-xs font-semibold cursor-pointer">
                  <PhotoIcon class="w-4 h-4" /> Galería
                  <input type="file" accept="image/*" class="hidden" @change="escogerFoto" />
                </label>
              </div>
            </div>
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1" for="cp-nombre">Nombre</label>
            <input id="cp-nombre" v-model="form.nombre" type="text" maxlength="150"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1" for="cp-cat">Categoría</label>
            <select id="cp-cat" :value="categoriaNueva ? '__nueva__' : form.categoria" @change="escogerCategoria"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500">
              <option value="">Sin categoría</option>
              <option v-for="c in categorias" :key="c" :value="c">{{ c }}</option>
              <option value="__nueva__">+ Categoría nueva</option>
            </select>
            <input v-if="categoriaNueva" v-model="form.categoria" type="text" maxlength="80" placeholder="Nombre de la categoría"
              class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Precio de venta</label>
            <InputPesos v-model="form.precio_base" permite-vacio placeholder="0" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div class="min-w-0">
              <label class="block text-sm font-medium text-gray-700 mb-1" for="cp-med">Medidas</label>
              <input id="cp-med" v-model="form.medidas" type="text" maxlength="200" placeholder="Ej: 45x50x90"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div class="min-w-0">
              <label class="block text-sm font-medium text-gray-700 mb-1" for="cp-mat">Material</label>
              <input id="cp-mat" v-model="form.material" type="text" maxlength="200" placeholder="Ej: Roble"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1" for="cp-desc">Descripción <span class="font-normal text-gray-400">(opcional)</span></label>
            <textarea id="cp-desc" v-model="form.descripcion" rows="2"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>

          <label class="flex items-start gap-2">
            <input v-model="form.es_tapizado" type="checkbox" class="mt-0.5" />
            <span class="text-sm text-gray-700">Lleva tapizado <span class="text-gray-400">(se escoge tela/color en inventario y surtir)</span></span>
          </label>
          <label class="flex items-start gap-2">
            <input v-model="form.personalizable" type="checkbox" class="mt-0.5" />
            <span class="text-sm text-gray-700">Personalizable</span>
          </label>

          <fieldset v-if="!editar" class="min-w-0">
            <div class="flex items-center justify-between mb-1">
              <legend class="text-sm font-medium text-gray-700">Tiendas donde se vende</legend>
              <button type="button" @click="alternarTodas" class="text-xs font-semibold text-blue-600">{{ todasTiendas ? 'Ninguna' : 'Todas' }}</button>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <label v-for="t in tiendas" :key="t.id"
                :class="['px-3 py-1 rounded-full text-xs font-semibold border cursor-pointer', tiendasSel.includes(t.id) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300']">
                <input v-model="tiendasSel" type="checkbox" :value="t.id" class="hidden" />
                {{ t.nombre }}
              </label>
            </div>
            <p class="text-xs text-gray-400 mt-1">Las unidades ya están en Terminados de la Reserva; desde ahí se surten.</p>
          </fieldset>

          <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
          <div class="flex gap-3">
            <button type="button" @click="emit('close')" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button type="button" @click="guardar" :disabled="guardando || !datosListos"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
              <IconoS v-if="guardando" class="w-4 h-4" />
              {{ guardando ? 'Guardando…' : editar ? 'Guardar' : 'Guardar y poner a la venta' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
