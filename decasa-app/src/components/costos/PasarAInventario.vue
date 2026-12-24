<script setup>
/**
 * Pasar a Inventario (usuario, 2026-12-04): "si yo creo una ficha, que tenga la opción de
 * exportarla para inventario con su precio de venta, porque el precio de fabricación no es el
 * mismo precio de venta". Es el camino al revés de vincular: la receta se hizo primero en Costos
 * y de ella nace el producto, ya enlazado.
 *
 * El precio de VENTA se pone de dos formas que se siguen una a la otra: la ganancia en % sobre
 * el costo, o el precio directo (y se ve cuánto % subió). De entrada sale con el factor sugerido
 * de Tarifas, redondeado a miles. Con medidas, cada una lleva su precio y su receta: esta, otra
 * receta suelta, una copia de esta con un % (materiales sí, mano de obra no, como "Copiar a otra
 * medida") o ninguna todavía (queda en espera). Todo se crea de una vez en el servidor.
 */
import InputPesos from '@/components/common/InputPesos.vue'
import { ref, computed, onMounted, watch } from 'vue'
import CampoSugerencias from '@/components/common/CampoSugerencias.vue'
import { PhotoIcon, PlusIcon, XMarkIcon, ChatBubbleLeftRightIcon } from '@heroicons/vue/24/outline'
import api from '@/api'
import { getFicha, getRecetasProductos, pasarAInventario } from '@/api/fichas'
import { useToast } from '@/composables/useToast'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { comprimirImagen } from '@/utils/comprimirImagen'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import PanelCostos from './PanelCostos.vue'
import { useCostos } from './useCostos'
import { sugerirPct, ajustada, num, numeros } from './copiaAjustada'

const props = defineProps({
  fichaId: { type: Number, required: true },
  sueltas: { type: Array, default: null },   // las fichas sin producto (si ya están cargadas)
})
const emit = defineEmits(['cerrar', 'hecho'])

const toast = useToast()
const { factorVenta, cargarTarifas, formatPeso, formatFactor, margenDe, COLOR_MARGEN, TEXTO_MARGEN } = useCostos()

const cargando  = ref(true)
const guardando = ref(false)
const ficha     = ref(null)
const categoriasExistentes = ref([])
const tiendas   = ref([])
const tipos     = ref([])
const otrasSueltas = ref([])

// ── Datos del producto ───────────────────────────────────────────────────────
const nombre      = ref('')
const categoria   = ref('')
const descripcion = ref('')
const medidasTxt  = ref('')
const material    = ref('')
const fotoUrl     = ref(null)
const fotoArchivo = ref(null)
const tiendasSel  = ref([])

/** "SOFA BALI" → "Sofa Bali": los productos de Inventario no van en mayúscula sostenida */
const titulo = (t) => String(t ?? '').toLowerCase().replace(/(^|\s)(\p{L})/gu, (m, a, b) => a + b.toUpperCase())
const clave  = (t) => String(t ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '')

/** La categoría como ya existe en Inventario ("SOFAS" → "Sofás"); si no hay, es nueva */
function categoriaParecida(t) {
  const k = clave(t)
  if (!k) return ''
  return categoriasExistentes.value.find(c => clave(c) === k || clave(c).replace(/s$/, '') === k.replace(/s$/, '')) ?? null
}
const categoriaNueva = computed(() => categoria.value.trim() !== '' && !categoriasExistentes.value.some(c => clave(c) === clave(categoria.value)))

onMounted(async () => {
  try {
    const [{ data: f }, cats, ts, tv] = await Promise.all([
      getFicha(props.fichaId),
      api.get('/productos/categorias'),
      api.get('/tiendas'),
      api.get('/tipos-variante'),
      cargarTarifas(),
    ])
    ficha.value = f
    categoriasExistentes.value = cats.data ?? []
    tiendas.value = ts.data ?? []
    // Solo los tipos que cambian el precio: los demás no muestran el precio de cada opción en Inventario
    tipos.value = (tv.data ?? []).filter(t => t.afecta_precio)
    tiendasSel.value = tiendas.value.map(t => t.id)

    nombre.value      = titulo(f.nombre)
    categoria.value   = categoriaParecida(f.categoria) ?? titulo(f.categoria)
    descripcion.value = f.descripcion ?? ''
    fotoUrl.value     = f.foto_url ?? null
    pctTexto.value    = String(Math.round(((Number(factorVenta.value) || 2) - 1) * 100))

    const sueltas = props.sueltas ?? (await getRecetasProductos()).data.sueltas ?? []
    otrasSueltas.value = sueltas.filter(s => s.id !== props.fichaId)

    const medida = tipos.value.find(t => clave(t.nombre) === 'medida')
    if (medida) tipoId.value = medida.id
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo abrir.')
    emit('cerrar')
  } finally {
    cargando.value = false
  }
})

function onFoto(e) {
  const file = e.target.files?.[0]
  if (!file) return
  fotoArchivo.value = file
  fotoUrl.value = URL.createObjectURL(file)
}

// ── Precio de venta: % sobre el costo ↔ precio ───────────────────────────────
const costo = computed(() => Number(ficha.value?.costo_total) || 0)
const pctTexto = ref('100')
const pct = computed(() => num(pctTexto.value) ?? 0)

/** Precio con la ganancia, redondeado hacia arriba a miles */
const conGanancia = (c) => c > 0 ? Math.ceil(c * (1 + pct.value / 100) / 1000) * 1000 : 0
const pctDe = (precio, c) => c > 0 ? Math.round((precio / c - 1) * 1000) / 10 : null
/** '1.200.000' o '$ 1,200,000' → 1200000 (los pesos no llevan decimales) */
const pesos = (t) => num(String(t ?? '').replace(/[^0-9]/g, '') || null)
const fmtPct = (p) => String(p).replace('.', ',')
const miles = (n) => Number(n).toLocaleString('es-CO', { maximumFractionDigits: 0 })

const precioTexto = ref('')   // vacío = sale del %
const precio = computed(() => pesos(precioTexto.value) ?? conGanancia(costo.value))
function escribirPrecio(v) { precioTexto.value = v }
function escribirPct(v) { pctTexto.value = v; precioTexto.value = '' }
const margen = computed(() => margenDe(costo.value, precio.value))

// ── Medidas (opcional) ───────────────────────────────────────────────────────
const conMedidas = ref(false)
const tipoId = ref(null)         // uno que ya existe, o null con tipoNuevo
const tipoNuevo = ref('')
const tipo = computed(() => tipos.value.find(t => t.id === tipoId.value) ?? null)
const opcionesDelTipo = computed(() => (tipo.value?.opciones ?? []).filter(o => o.activo !== false && o.activo !== 0))
const medidas = ref([])          // [{ key, opcion_id, nombre, receta, ficha_id, pctTexto, precioTexto }]
const nuevaMedida = ref('')
let llave = 0

const yaTieneEsta = computed(() => medidas.value.some(m => m.receta === 'esta'))
const medidaDeLaFicha = computed(() => numeros(ficha.value?.nombre).length ? ficha.value.nombre : null)

/** La que se parece al nombre de la ficha ("SOFA 1.40" → 1.40) lleva esta receta; las otras, una copia con el % sugerido */
function agregarMedida(nombreOp, opcionId = null) {
  const n = String(nombreOp ?? '').trim()
  if (!n || medidas.value.some(m => clave(m.nombre) === clave(n))) return
  const deLaFicha = medidaDeLaFicha.value && sugerirPct(medidaDeLaFicha.value, n) === 0
  const sug = medidaDeLaFicha.value ? sugerirPct(medidaDeLaFicha.value, n) : null
  const receta = !yaTieneEsta.value && (deLaFicha || !medidaDeLaFicha.value) ? 'esta' : sug !== null ? 'copia' : 'espera'
  medidas.value.push({ key: ++llave, opcion_id: opcionId, nombre: n, receta, ficha_id: null,
    pctTexto: sug === null ? '' : fmtPct(sug), precioTexto: '' })
}
function quitarMedida(m) { medidas.value = medidas.value.filter(x => x.key !== m.key) }
function alternarOpcion(o) {
  const ya = medidas.value.find(m => m.opcion_id === o.id)
  ya ? quitarMedida(ya) : agregarMedida(o.nombre, o.id)
}
function agregarNueva() {
  const n = nuevaMedida.value.trim()
  if (!n) return
  const existe = opcionesDelTipo.value.find(o => clave(o.nombre) === clave(n))
  agregarMedida(existe?.nombre ?? n, existe?.id ?? null)
  nuevaMedida.value = ''
}
// Con medidas, el producto no lleva la medida en el nombre ("Sofa Nova 1.40" → "Sofa Nova"),
// salvo que ya lo hayan cambiado a mano
watch(conMedidas, (si) => {
  if (!si || nombre.value !== titulo(ficha.value?.nombre)) return
  nombre.value = nombre.value.replace(/\s*\d+(?:[.,]\d+)?(?:\s*x\s*\d+(?:[.,]\d+)?)*\s*(?:mts?|cm)?\s*$/i, '').trim() || nombre.value
})
// Cambiar de tipo: las opciones de antes no son de este
watch([tipoId, tipoNuevo], () => { medidas.value = medidas.value.filter(m => !m.opcion_id) })

// Copia ajustada: los materiales cambian con el %, la mano de obra no (como "Copiar a otra medida")
const filas = computed(() => (ficha.value?.items ?? []).map(i => ({
  id: i.id, cantidad: Number(i.cantidad) || 0, unidad: i.unidad, precio: Number(i.precio_unitario) || 0, ajusta: !i.es_mano_obra,
})))
function costoCopia(p) {
  const o = ficha.value ?? {}
  let mat = 0, mo = 0
  for (const f of filas.value) (f.ajusta ? (mat += ajustada(f, p) * f.precio) : (mo += f.cantidad * f.precio))
  const propio = o.pct_desperdicio
  const pd = propio === null || propio === undefined || propio === '' ? (Number(o.pct_desperdicio_general) || 0) : Number(propio) || 0
  const desp = mat * pd / 100
  return mat + desp + mo + (mat + desp + mo) * (Number(o.pct_indirectos) || 0) / 100
}
function costoMedida(m) {
  if (m.receta === 'esta')  return costo.value
  if (m.receta === 'copia') return costoCopia(num(m.pctTexto) ?? 0)
  if (m.receta === 'ficha') return Number(otrasSueltas.value.find(s => s.id === m.ficha_id)?.costo_total) || 0
  return 0
}
const precioMedida = (m) => pesos(m.precioTexto) ?? conGanancia(costoMedida(m))
const margenMedida = (m) => margenDe(costoMedida(m), precioMedida(m))
const usadas = computed(() => new Set(medidas.value.filter(m => m.receta === 'ficha').map(m => m.ficha_id)))

// ── Crear ────────────────────────────────────────────────────────────────────
const faltaAlgo = computed(() => {
  if (!nombre.value.trim()) return 'Falta el nombre.'
  if (!categoria.value.trim()) return 'Falta la categoría.'
  if (!tiendasSel.value.length) return 'Escoge al menos una tienda.'
  if (conMedidas.value) {
    if (!tipoId.value && !tipoNuevo.value.trim()) return 'Escoge el tipo de las medidas.'
    if (!medidas.value.length) return 'Agrega al menos una medida.'
    const sin = medidas.value.find(m => !(precioMedida(m) > 0))
    if (sin) return `Falta el precio de ${sin.nombre}.`
    const sinFicha = medidas.value.find(m => m.receta === 'ficha' && !m.ficha_id)
    if (sinFicha) return `Escoge la receta de ${sinFicha.nombre}.`
  } else if (!(precio.value > 0)) return 'Falta el precio de venta.'
  return null
})

async function crear() {
  if (faltaAlgo.value) { toast.error(faltaAlgo.value); return }
  guardando.value = true
  try {
    let foto = fotoUrl.value
    if (fotoArchivo.value) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(fotoArchivo.value), 'foto.jpg')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      foto = up.url
    }

    const opciones = conMedidas.value ? medidas.value.map(m => {
      const p = num(m.pctTexto) ?? 0
      return {
        ...(m.opcion_id ? { opcion_id: m.opcion_id } : { nombre: m.nombre }),
        precio: precioMedida(m),
        receta: m.receta,
        ...(m.receta === 'ficha' ? { ficha_id: m.ficha_id } : {}),
        ...(m.receta === 'copia' ? {
          pct: p,
          cantidades: Object.fromEntries(filas.value.filter(f => ajustada(f, p) !== f.cantidad).map(f => [f.id, ajustada(f, p)])),
        } : {}),
      }
    }) : []

    const { data } = await pasarAInventario(props.fichaId, {
      nombre: nombre.value.trim(),
      categoria: categoria.value.trim(),
      // Con medidas, el precio del producto es el de la más barata ("desde")
      precio_base: conMedidas.value ? Math.min(...opciones.map(o => o.precio)) : precio.value,
      foto_url: foto || null,
      descripcion: descripcion.value.trim() || null,
      medidas: medidasTxt.value.trim() || null,
      material: material.value.trim() || null,
      tiendas: tiendasSel.value,
      ...(conMedidas.value ? { variantes: { ...(tipoId.value ? { tipo_variante_id: tipoId.value } : { tipo_nuevo: tipoNuevo.value.trim() }), opciones } } : {}),
    })
    toast.success(`${data.producto?.nombre ?? nombre.value} ya está en Inventario`)
    emit('hecho', data)
  } catch (e) {
    const errores = e.response?.data?.errors
    toast.error(errores ? Object.values(errores).flat()[0] : (e.response?.data?.message ?? 'No se pudo crear el producto.'))
  } finally {
    guardando.value = false
  }
}

const RECETAS = [
  { valor: 'esta',   texto: 'Esta receta' },
  { valor: 'copia',  texto: 'Copia de esta con %' },
  { valor: 'ficha',  texto: 'Otra receta' },
  { valor: 'espera', texto: 'Todavía no (en espera)' },
]
const inputCls = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <PanelCostos titulo="Pasar a Inventario" :subtitulo="ficha?.nombre ?? ''" encima @cerrar="emit('cerrar')">
    <AppSpinner v-if="cargando" />

    <div v-else-if="ficha" class="p-4 space-y-4">
      <p class="text-xs text-gray-500">
        Crea el producto en Inventario con su precio de venta. Esta receta queda enlazada y toma su nombre y su foto.
      </p>

      <!-- Producto -->
      <section class="bg-white rounded-xl border border-gray-200 p-3 space-y-3">
        <div class="flex gap-3">
          <div class="flex-shrink-0 space-y-1 text-center">
            <img v-if="fotoUrl" :src="fotoArchivo ? fotoUrl : cloudinaryOpt(fotoUrl, 160)" alt=""
              class="w-20 h-20 rounded-lg object-cover border border-gray-100" />
            <div v-else class="w-20 h-20 rounded-lg bg-gray-100 flex items-center justify-center text-gray-300">
              <PhotoIcon class="w-7 h-7" />
            </div>
            <label class="block text-xs font-semibold text-blue-600 hover:text-blue-800 cursor-pointer">
              {{ fotoUrl ? 'Cambiar' : 'Foto' }}
              <input type="file" accept="image/*" class="hidden" @change="onFoto" />
            </label>
          </div>
          <div class="flex-1 min-w-0 space-y-2">
            <div>
              <label for="pi-nombre" class="text-xs font-medium text-gray-600">Nombre en Inventario</label>
              <input id="pi-nombre" v-model="nombre" maxlength="150" :class="inputCls" />
            </div>
            <div>
              <label for="pi-cat" class="text-xs font-medium text-gray-600">Categoría</label>
              <CampoSugerencias id="pi-cat" v-model="categoria" :options="categoriasExistentes" maxlength="80" :class="inputCls" placeholder="Escoge o escribe una nueva" />
              <p v-if="categoriaNueva" class="text-xs text-blue-700 mt-0.5">Categoría nueva: se crea con el producto.</p>
            </div>
          </div>
        </div>
        <div>
          <label for="pi-desc" class="text-xs font-medium text-gray-600">Descripción</label>
          <textarea id="pi-desc" v-model="descripcion" rows="2" :class="inputCls" placeholder="Lo que ve el cliente en el catálogo"></textarea>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label for="pi-med" class="text-xs font-medium text-gray-600">Medidas</label>
            <input id="pi-med" v-model="medidasTxt" maxlength="200" :class="inputCls" placeholder="200 x 90 cm" />
          </div>
          <div>
            <label for="pi-mat" class="text-xs font-medium text-gray-600">Material</label>
            <input id="pi-mat" v-model="material" maxlength="200" :class="inputCls" placeholder="Pino, tela…" />
          </div>
        </div>
      </section>

      <!-- Precio de venta (sin medidas) -->
      <section v-if="!conMedidas" class="bg-white rounded-xl border border-gray-200 p-3 space-y-2">
        <div class="flex items-baseline justify-between">
          <h3 class="text-sm font-semibold text-gray-700">Precio de venta</h3>
          <span class="text-xs text-gray-500">fabricar {{ formatPeso(costo) }}</span>
        </div>
        <div class="flex items-end gap-2">
          <div class="w-28">
            <label for="pi-pct" class="text-xs text-gray-500">Ganancia</label>
            <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
              <input v-numero.negativo="'decimal'" id="pi-pct" :value="precioTexto === '' ? pctTexto : fmtPct(pctDe(precio, costo) ?? '')" @input="escribirPct($event.target.value)"
                type="text" inputmode="decimal" class="w-full px-2 py-2 text-sm text-right rounded-lg focus:outline-none tabular-nums" />
              <span class="pr-2 text-sm text-gray-400">%</span>
            </div>
          </div>
          <span class="pb-2 text-gray-400">=</span>
          <div class="flex-1">
            <label for="pi-precio" class="text-xs text-gray-500">Precio</label>
            <InputPesos id="pi-precio" :model-value="precioTexto === '' ? precio : precioTexto" @update:model-value="escribirPrecio"
              permite-vacio :class="[inputCls, 'text-right tabular-nums font-semibold']" />
          </div>
        </div>
        <p v-if="margen" class="text-xs text-gray-500 flex items-center gap-1.5">
          <span :class="['text-[11px] font-semibold rounded-full px-1.5 tabular-nums', COLOR_MARGEN[margen.nivel]]">{{ formatFactor(margen.factor, 2) }}</span>
          {{ TEXTO_MARGEN[margen.nivel] }} · ganas {{ formatPeso(margen.ganancia) }}
        </p>
        <p class="text-[11px] text-gray-400">De entrada, {{ formatFactor(factorVenta) }} el costo (Tarifas), redondeado a miles.</p>
      </section>

      <!-- Medidas -->
      <section class="bg-white rounded-xl border border-gray-200 p-3 space-y-3">
        <label class="flex items-center gap-2 cursor-pointer">
          <input v-model="conMedidas" type="checkbox" class="rounded" />
          <span class="flex-1">
            <span class="block text-sm font-semibold text-gray-700">Tiene medidas</span>
            <span class="block text-xs text-gray-500">Cada una con su precio y su receta (1.40, 1.60…)</span>
          </span>
        </label>

        <template v-if="conMedidas">
          <div class="space-y-1.5">
            <p class="text-xs font-medium text-gray-600">Tipo</p>
            <div class="flex flex-wrap gap-1.5">
              <button v-for="t in tipos" :key="t.id" @click="tipoId = t.id; tipoNuevo = ''"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold', tipoId === t.id ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']">
                {{ t.nombre }}
              </button>
              <button @click="tipoId = null"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold', tipoId === null ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']">
                + Nuevo
              </button>
            </div>
            <input v-if="tipoId === null" v-model="tipoNuevo" maxlength="100" :class="inputCls" placeholder="Nombre del tipo (ej: Medida)" />
          </div>

          <div class="space-y-1.5">
            <p class="text-xs font-medium text-gray-600">Medidas</p>
            <div v-if="opcionesDelTipo.length" class="flex flex-wrap gap-1.5">
              <button v-for="o in opcionesDelTipo" :key="o.id" @click="alternarOpcion(o)"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold', medidas.some(m => m.opcion_id === o.id) ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']">
                {{ o.nombre }}
              </button>
            </div>
            <form class="flex gap-2" @submit.prevent="agregarNueva">
              <input v-model="nuevaMedida" maxlength="100" :class="inputCls" placeholder="Otra medida (ej: 1.80)" />
              <button type="submit" :disabled="!nuevaMedida.trim()" aria-label="Agregar medida"
                class="px-3 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 disabled:opacity-50"><PlusIcon class="w-4 h-4" /></button>
            </form>
          </div>

          <div v-if="medidas.length" class="divide-y divide-gray-100 border border-gray-200 rounded-xl overflow-hidden">
            <div v-for="m in medidas" :key="m.key" class="p-3 space-y-2">
              <div class="flex items-center gap-2">
                <p class="flex-1 text-sm font-semibold text-gray-800">{{ m.nombre }}
                  <span v-if="!m.opcion_id" class="text-[11px] font-semibold rounded-full px-1.5 bg-blue-100 text-blue-700">nueva</span>
                </p>
                <button @click="quitarMedida(m)" class="p-1 text-gray-400 hover:text-red-600" :aria-label="`Quitar ${m.nombre}`"><XMarkIcon class="w-4 h-4" /></button>
              </div>
              <div class="flex gap-2">
                <select v-model="m.receta" :aria-label="`Receta de ${m.nombre}`" :class="[inputCls, 'flex-1']">
                  <option v-for="r in RECETAS" :key="r.valor" :value="r.valor" :disabled="r.valor === 'esta' && yaTieneEsta && m.receta !== 'esta'">{{ r.texto }}</option>
                </select>
                <div v-if="m.receta === 'copia'" class="flex items-center w-24 rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
                  <input v-numero.negativo="'decimal'" v-model="m.pctTexto" type="text" inputmode="decimal" placeholder="0" :aria-label="`% de ${m.nombre}`"
                    class="w-full px-2 py-2 text-sm text-right rounded-lg focus:outline-none tabular-nums" />
                  <span class="pr-2 text-sm text-gray-400">%</span>
                </div>
              </div>
              <select v-if="m.receta === 'ficha'" v-model="m.ficha_id" :aria-label="`Otra receta para ${m.nombre}`" :class="inputCls">
                <option :value="null" disabled>Escoge la receta…</option>
                <option v-for="s in otrasSueltas" :key="s.id" :value="s.id" :disabled="usadas.has(s.id) && m.ficha_id !== s.id">
                  {{ s.nombre }} · {{ formatPeso(s.costo_total) }}
                </option>
              </select>
              <div class="flex items-center gap-2">
                <p class="flex-1 text-xs text-gray-500 tabular-nums">
                  <template v-if="m.receta !== 'espera'">fabricar {{ formatPeso(costoMedida(m)) }}</template>
                  <template v-else>Sin receta: queda en espera en Costos</template>
                  <span v-if="margenMedida(m)" :class="['ml-1 text-[11px] font-semibold rounded-full px-1.5', COLOR_MARGEN[margenMedida(m).nivel]]"
                    :title="TEXTO_MARGEN[margenMedida(m).nivel]">{{ formatFactor(margenMedida(m).factor) }}</span>
                </p>
                <InputPesos :model-value="m.precioTexto === '' ? (precioMedida(m) || '') : m.precioTexto" @update:model-value="m.precioTexto = $event"
                  permite-vacio placeholder="Precio" :aria-label="`Precio de venta de ${m.nombre}`"
                  class="w-32 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-right tabular-nums font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>
          </div>

          <div class="flex items-center gap-2">
            <label for="pi-pct-m" class="flex-1 text-xs text-gray-600">Ganancia para los precios que no escribas</label>
            <div class="flex items-center w-24 rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
              <input v-numero.negativo="'decimal'" id="pi-pct-m" v-model="pctTexto" type="text" inputmode="decimal" class="w-full px-2 py-1.5 text-sm text-right rounded-lg focus:outline-none tabular-nums" />
              <span class="pr-2 text-sm text-gray-400">%</span>
            </div>
          </div>
          <p v-if="medidas.length && !yaTieneEsta" class="text-xs text-gray-500">
            Ninguna medida usa esta receta: queda de receta general del producto (plantilla para copiar).
          </p>
        </template>
      </section>

      <!-- Tiendas -->
      <section class="bg-white rounded-xl border border-gray-200 p-3 space-y-2">
        <h3 class="text-sm font-semibold text-gray-700">Tiendas <span class="font-normal text-xs text-gray-400">· con stock en 0</span></h3>
        <div class="flex flex-wrap gap-1.5">
          <label v-for="t in tiendas" :key="t.id"
            :class="['flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold cursor-pointer', tiendasSel.includes(t.id) ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700']">
            <input v-model="tiendasSel" type="checkbox" :value="t.id" class="sr-only" />{{ t.nombre }}
          </label>
        </div>
      </section>

      <div class="flex gap-2 text-xs text-gray-600 bg-gray-50 border border-gray-200 rounded-xl px-3 py-2.5">
        <ChatBubbleLeftRightIcon class="w-4 h-4 flex-shrink-0 mt-0.5" />
        <span>Queda activo: Elena (WhatsApp e Instagram) ya lo puede ofrecer con este precio. El stock se carga después en Inventario.</span>
      </div>
    </div>

    <template v-if="!cargando && ficha" #pie>
      <div class="flex items-center gap-3">
        <p class="flex-1 min-w-0 text-xs text-gray-500 truncate">{{ faltaAlgo ?? (conMedidas ? `${medidas.length} medidas` : `Venta ${formatPeso(precio)}`) }}</p>
        <button @click="crear" :disabled="guardando || !!faltaAlgo"
          class="flex items-center gap-1.5 px-4 py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
          <IconoS v-if="guardando" class="w-4 h-4" />Crear en Inventario
        </button>
      </div>
    </template>
  </PanelCostos>
</template>
