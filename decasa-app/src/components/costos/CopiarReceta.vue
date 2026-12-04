<script setup>
/**
 * Copiar la receta a otra medida ajustando las cantidades (usuario, 2026-12-04): "se usan los
 * mismos materiales pero más grande o más pequeño, en más o en menos cantidad".
 *
 * Se escoge de qué receta copiar y un % (si los nombres de las medidas traen números, se
 * sugiere solo: 1.40 → 1.60 = +14,3 %). Cada renglón dice si cambia con la medida: los
 * materiales sí, la mano de obra no, y se cambia por renglón (las patas no crecen con la
 * cama). Lo que se cuenta por unidades se redondea hacia arriba (no hay media pata). Cualquier
 * cantidad se puede escribir a mano. Antes de crearla se ve el costo y el margen.
 *
 * La pantalla solo manda las cantidades: el precio sale del catálogo en el servidor, igual
 * que al copiar normal. Con `reemplazar` es "volver a copiar": la receta de esa medida se
 * queda (su historial y lo vendido con ella siguen) y se le cambian los renglones.
 */
import { ref, computed, watch, onMounted } from 'vue'
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { getFicha, duplicarFicha } from '@/api/fichas'
import { useToast } from '@/composables/useToast'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import PanelCostos from './PanelCostos.vue'
import { useCostos } from './useCostos'

const props = defineProps({
  producto:   { type: Object, required: true },
  destino:    { type: Object, required: true },   // la versión (medida) que recibe la receta
  fuentes:    { type: Array, required: true },    // [{ clave, nombre, ficha }] de dónde se puede copiar
  reemplazar: { type: Boolean, default: false },  // "volver a copiar" sobre la receta que ya tiene
})
const emit = defineEmits(['cerrar', 'hecho'])

const toast = useToast()
const { formatPeso, formatFactor, margenDe, COLOR_MARGEN, TEXTO_MARGEN } = useCostos()

// ── De dónde y cuánto ────────────────────────────────────────────────────────
const fichaDestino = computed(() => props.destino.fichas?.[0] ?? null)
const opciones = computed(() => props.fuentes.filter(f => f.ficha.id !== fichaDestino.value?.id))
const fuente = ref(
  (props.reemplazar && opciones.value.find(f => f.ficha.id === fichaDestino.value?.copia_de_id)) || opciones.value[0] || null,
)

/** Los números de un nombre de medida: "1,60 x 1,90" → [1.6, 1.9] */
function numeros(texto) {
  return (String(texto ?? '').match(/\d+(?:[.,]\d+)?/g) ?? []).map(n => parseFloat(n.replace(',', '.'))).filter(n => n > 0)
}
/** % sugerido de una medida a otra: por el área si las dos traen las mismas medidas, si no por la primera */
function sugerirPct(desde, hasta) {
  const a = numeros(desde), b = numeros(hasta)
  if (!a.length || !b.length) return null
  const prod = (xs) => xs.reduce((p, x) => p * x, 1)
  const r = a.length === b.length ? prod(b) / prod(a) : b[0] / a[0]
  return Math.round((r - 1) * 1000) / 10
}

const pctTexto = ref('')
function ponerPctSugerido() {
  const guardado = props.reemplazar && fuente.value?.ficha.id === fichaDestino.value?.copia_de_id ? fichaDestino.value?.copia_pct : null
  const s = guardado ?? sugerirPct(fuente.value?.nombre, props.destino.opcion)
  pctTexto.value = s === null || s === undefined ? '' : String(s).replace('.', ',')
}
const num = (v) => { const x = parseFloat(String(v ?? '').replace(',', '.')); return Number.isFinite(x) ? x : null }
const pct = computed(() => num(pctTexto.value) ?? 0)
const sugerido = computed(() => sugerirPct(fuente.value?.nombre, props.destino.opcion))

// ── Renglones de la receta de origen ─────────────────────────────────────────
const cargando = ref(false)
const origen = ref(null)
const filas = ref([])

// Lo que se cuenta por unidades: se redondea hacia arriba (no hay media pata)
const POR_UNIDAD = new Set(['u', 'un', 'und', 'unid', 'unidad', 'unidades', 'pieza', 'piezas', 'pza', 'pz', 'par', 'pares', 'juego', 'juegos', 'kit',
  'lamina', 'laminas', 'lámina', 'láminas', 'hoja', 'hojas', 'plancha', 'planchas'])
const porUnidad = (unidad) => POR_UNIDAD.has(String(unidad ?? '').toLowerCase().replace(/[.\s]/g, ''))

function ajustada(f, p) {
  if (!f.ajusta) return f.cantidad
  const x = f.cantidad * (1 + p / 100)
  if (x <= 0) return 0
  return porUnidad(f.unidad) ? Math.ceil(x - 1e-9) : Math.round(x * 1000) / 1000
}
function cantidadDe(f) {
  const m = num(f.manual)
  return f.manual !== '' && m !== null ? m : ajustada(f, pct.value)
}

async function cargar() {
  if (!fuente.value) return
  cargando.value = true
  try {
    const { data } = await getFicha(fuente.value.ficha.id)
    origen.value = data
    filas.value = (data.items ?? []).map(i => ({
      id: i.id,
      descripcion: i.descripcion,
      seccion: i.seccion,
      unidad: i.unidad,
      cantidad: Number(i.cantidad) || 0,
      precio: Number(i.precio_unitario) || 0,
      es_mano_obra: !!i.es_mano_obra,
      ajusta: !i.es_mano_obra,   // los materiales cambian con la medida; la mano de obra no
      manual: '',
    }))

    // Volver a copiar de la misma receta: se marca lo que la vez pasada cambió. Un renglón que
    // en la medida quedó con la misma cantidad que en la principal no se ajustó (las patas).
    if (props.reemplazar && fichaDestino.value && fuente.value.ficha.id === fichaDestino.value.copia_de_id) {
      const { data: dest } = await getFicha(fichaDestino.value.id)
      const clave = (i) => i.material_id ? `m${i.material_id}` : `d${String(i.descripcion).trim().toLowerCase()}`
      const suyas = new Map((dest.items ?? []).map(i => [clave(i), Number(i.cantidad) || 0]))
      const deOrigen = new Map((data.items ?? []).map(i => [i.id, clave(i)]))
      for (const f of filas.value) {
        const c = suyas.get(deOrigen.get(f.id))
        if (c !== undefined) f.ajusta = c !== f.cantidad
      }
    }
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cargar la receta.')
  } finally {
    cargando.value = false
  }
}
onMounted(() => { ponerPctSugerido(); cargar() })
watch(fuente, () => { ponerPctSugerido(); cargar() })

const materiales = computed(() => filas.value.filter(f => !f.es_mano_obra))
const manoObra   = computed(() => filas.value.filter(f => f.es_mano_obra))
const todosMat   = computed({
  get: () => materiales.value.length > 0 && materiales.value.every(f => f.ajusta),
  set: (v) => materiales.value.forEach(f => { f.ajusta = v }),
})

// ── Costo resultante (lo mismo que hace la receta al guardar) ────────────────
function costoCon(cant) {
  const o = origen.value ?? {}
  let mat = 0, mo = 0
  for (const f of filas.value) (f.es_mano_obra ? (mo += cant(f) * f.precio) : (mat += cant(f) * f.precio))
  const propio = o.pct_desperdicio
  const pd = propio === null || propio === undefined || propio === '' ? (Number(o.pct_desperdicio_general) || 0) : Number(propio) || 0
  const pi = Number(o.pct_indirectos) || 0
  const desp = mat * pd / 100
  const ind  = (mat + desp + mo) * pi / 100
  return { mat, mo, extras: desp + ind, total: mat + desp + mo + ind }
}
const costo   = computed(() => costoCon(cantidadDe))
const antes   = computed(() => costoCon(f => f.cantidad).total)
const margen  = computed(() => margenDe(costo.value.total, props.destino.precio))

// ── Otras medidas en espera, cada una con su % ───────────────────────────────
const otras = ref(
  props.reemplazar ? [] : props.producto.versiones
    .filter(v => v.config_id !== props.destino.config_id && !v.fichas.length && v.requerida)
    .map(v => ({ version: v, marcada: false, pctTexto: '' })),
)
watch(fuente, () => otras.value.forEach(o => {
  const s = sugerirPct(fuente.value?.nombre, o.version.opcion)
  o.pctTexto = s === null ? '' : String(s).replace('.', ',')
}), { immediate: true })

// ── Crear ────────────────────────────────────────────────────────────────────
const guardando = ref(false)

function cantidadesPara(cant) {
  const r = {}
  for (const f of filas.value) {
    const c = cant(f)
    if (c !== f.cantidad) r[f.id] = c
  }
  return r
}

async function crear() {
  guardando.value = true
  const hechas = []
  try {
    const { data } = await duplicarFicha(fuente.value.ficha.id, null, {
      producto_id: props.producto.id,
      variante_config_id: props.destino.config_id,
      pct: pct.value,
      cantidades: cantidadesPara(cantidadDe),
      ...(props.reemplazar ? { reemplazar: true } : {}),
    })
    hechas.push(props.destino.opcion)

    // Las demás medidas marcadas: mismos renglones con su %, sin lo escrito a mano
    const fallaron = []
    for (const o of otras.value.filter(x => x.marcada)) {
      const p = num(o.pctTexto) ?? 0
      try {
        await duplicarFicha(fuente.value.ficha.id, null, {
          producto_id: props.producto.id, variante_config_id: o.version.config_id,
          pct: p, cantidades: cantidadesPara(f => ajustada(f, p)),
        })
        hechas.push(o.version.opcion)
      } catch (e) {
        fallaron.push(`${o.version.opcion}: ${e.response?.data?.message ?? 'no se pudo'}`)
      }
    }

    toast.success(props.reemplazar
      ? `Receta de ${props.destino.opcion} copiada otra vez de ${fuente.value.nombre}`
      : `Receta${hechas.length > 1 ? 's' : ''} de ${hechas.join(', ')} copiada${hechas.length > 1 ? 's' : ''} de ${fuente.value.nombre}`)
    if (fallaron.length) toast.error(fallaron.join(' · '))
    emit('hecho', data.id)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo copiar la receta.')
  } finally {
    guardando.value = false
  }
}

const fmtCant = (c) => (Math.round(c * 1000) / 1000).toLocaleString('es-CO', { maximumFractionDigits: 3 })
const signo = (v) => (v > 0 ? '+' : '') + String(v).replace('.', ',')
</script>

<template>
  <PanelCostos encima :titulo="reemplazar ? `Volver a copiar ${destino.opcion}` : `Receta de ${destino.opcion}`"
    :subtitulo="producto.nombre" @cerrar="emit('cerrar')">
    <div class="p-4 space-y-4 pb-8">
      <p v-if="!opciones.length" class="text-sm text-gray-500">No hay otra receta de este producto para copiar.</p>

      <template v-else>
        <div v-if="reemplazar" class="flex gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">
          <ExclamationTriangleIcon class="w-4 h-4 flex-shrink-0 mt-0.5" />
          <span>Los renglones de la receta de {{ destino.opcion }} se cambian por estos. Lo que le hayas corregido a mano se pierde;
            el cambio queda en su historial.</span>
        </div>

        <!-- De cuál y cuánto -->
        <section class="bg-white rounded-xl border border-gray-200 p-3 space-y-3">
          <div v-if="opciones.length > 1" class="space-y-1.5">
            <p class="text-xs font-medium text-gray-600">Copiar de</p>
            <div class="flex flex-wrap gap-1.5">
              <button v-for="f in opciones" :key="f.clave" @click="fuente = f"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold', fuente?.clave === f.clave ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200']">
                {{ f.nombre }} · {{ formatPeso(f.ficha.costo_total) }}
              </button>
            </div>
          </div>
          <p v-else class="text-xs text-gray-600">Copiar de <strong>{{ fuente.nombre }}</strong> · {{ formatPeso(fuente.ficha.costo_total) }}</p>

          <div class="flex items-center gap-3">
            <label for="cr-pct" class="flex-1 text-sm text-gray-700">
              ¿Cuánto más grande o más pequeña?
              <span class="block text-xs text-gray-400">Negativo si la medida es menor (−10).</span>
            </label>
            <div class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
              <input id="cr-pct" v-model="pctTexto" type="text" inputmode="decimal" placeholder="0"
                class="w-16 px-2 py-2 text-sm text-right rounded-lg focus:outline-none tabular-nums" />
              <span class="pr-2 text-sm text-gray-400">%</span>
            </div>
          </div>
          <p v-if="sugerido !== null" class="text-xs text-gray-500">
            De {{ fuente.nombre }} a {{ destino.opcion }} se sugiere {{ signo(sugerido) }} %.
            <button v-if="pct !== sugerido" @click="pctTexto = String(sugerido).replace('.', ',')" class="font-semibold text-blue-600 hover:text-blue-800">Usar</button>
          </p>
        </section>

        <AppSpinner v-if="cargando" />

        <template v-else-if="filas.length">
          <!-- Renglones -->
          <section class="space-y-1.5">
            <div class="flex items-center justify-between px-1">
              <h3 class="text-sm font-semibold text-gray-700">Materiales</h3>
              <label v-if="materiales.length" class="flex items-center gap-1.5 text-xs text-gray-600">
                <input v-model="todosMat" type="checkbox" class="rounded" />Todos cambian
              </label>
            </div>
            <p class="text-xs text-gray-400 px-1">Desmarca lo que no cambia con la medida (patas, herrajes…). Puedes escribir la cantidad a mano.</p>
            <div class="bg-white rounded-xl border border-gray-200 divide-y divide-gray-100 overflow-hidden">
              <div v-for="f in materiales" :key="f.id" class="flex items-center gap-2 px-3 py-2">
                <input v-model="f.ajusta" type="checkbox" class="rounded flex-shrink-0" :aria-label="`${f.descripcion} cambia con la medida`" />
                <div class="flex-1 min-w-0">
                  <p class="text-sm text-gray-800 truncate">{{ f.descripcion }}</p>
                  <p class="text-xs text-gray-400 tabular-nums">
                    {{ fmtCant(f.cantidad) }} {{ f.unidad }}<template v-if="cantidadDe(f) !== f.cantidad"> → <span class="font-semibold text-gray-700">{{ fmtCant(cantidadDe(f)) }}</span></template>
                    · {{ formatPeso(cantidadDe(f) * f.precio) }}
                  </p>
                </div>
                <input v-model="f.manual" type="text" inputmode="decimal" :placeholder="fmtCant(ajustada(f, pct))"
                  :aria-label="`Cantidad de ${f.descripcion} a mano`"
                  :class="['w-20 rounded-lg border px-2 py-1.5 text-sm text-right tabular-nums placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500', f.manual !== '' ? 'border-blue-400' : 'border-gray-300']" />
              </div>
            </div>
          </section>

          <section v-if="manoObra.length" class="space-y-1.5">
            <h3 class="text-sm font-semibold text-gray-700 px-1">Mano de obra</h3>
            <p class="text-xs text-gray-400 px-1">De entrada no cambia. Márcala si a esta medida le toma más (o menos) trabajo.</p>
            <div class="bg-white rounded-xl border border-gray-200 divide-y divide-gray-100 overflow-hidden">
              <div v-for="f in manoObra" :key="f.id" class="flex items-center gap-2 px-3 py-2">
                <input v-model="f.ajusta" type="checkbox" class="rounded flex-shrink-0" :aria-label="`${f.descripcion} cambia con la medida`" />
                <div class="flex-1 min-w-0">
                  <p class="text-sm text-gray-800 truncate">{{ f.descripcion }}</p>
                  <p class="text-xs text-gray-400 tabular-nums">
                    {{ fmtCant(f.cantidad) }} {{ f.unidad }}<template v-if="cantidadDe(f) !== f.cantidad"> → <span class="font-semibold text-gray-700">{{ fmtCant(cantidadDe(f)) }}</span></template>
                    · {{ formatPeso(cantidadDe(f) * f.precio) }}
                  </p>
                </div>
                <input v-model="f.manual" type="text" inputmode="decimal" :placeholder="fmtCant(ajustada(f, pct))"
                  :aria-label="`Cantidad de ${f.descripcion} a mano`"
                  :class="['w-20 rounded-lg border px-2 py-1.5 text-sm text-right tabular-nums placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500', f.manual !== '' ? 'border-blue-400' : 'border-gray-300']" />
              </div>
            </div>
          </section>

          <!-- Otras medidas en espera -->
          <section v-if="otras.length" class="space-y-1.5">
            <h3 class="text-sm font-semibold text-gray-700 px-1">Hacer también</h3>
            <p class="text-xs text-gray-400 px-1">Mismos renglones marcados, cada una con su %. Lo escrito a mano es solo para {{ destino.opcion }}.</p>
            <div class="bg-white rounded-xl border border-gray-200 divide-y divide-gray-100 overflow-hidden">
              <label v-for="o in otras" :key="o.version.config_id" class="flex items-center gap-2 px-3 py-2">
                <input v-model="o.marcada" type="checkbox" class="rounded flex-shrink-0" />
                <span class="flex-1 text-sm text-gray-800">{{ o.version.opcion }}
                  <span class="text-xs text-gray-400">· venta {{ formatPeso(o.version.precio) }}</span></span>
                <span class="flex items-center rounded-lg border border-gray-300 focus-within:ring-2 focus-within:ring-blue-500">
                  <input v-model="o.pctTexto" type="text" inputmode="decimal" placeholder="0" :aria-label="`% para ${o.version.opcion}`"
                    class="w-14 px-2 py-1.5 text-sm text-right rounded-lg focus:outline-none tabular-nums" />
                  <span class="pr-2 text-sm text-gray-400">%</span>
                </span>
              </label>
            </div>
          </section>
        </template>
        <p v-else-if="!cargando" class="text-sm text-gray-400 text-center py-6">Esa receta no tiene renglones.</p>
      </template>
    </div>

    <template v-if="fuente && filas.length" #pie>
      <div class="flex items-center gap-3">
        <div class="flex-1 min-w-0">
          <p class="text-xs text-gray-500 tabular-nums">
            {{ formatPeso(antes) }} → <strong class="text-sm text-gray-900">{{ formatPeso(costo.total) }}</strong>
            <span v-if="costo.extras" class="text-gray-400"> con desperdicio e indirectos</span>
          </p>
          <p class="text-xs text-gray-500">
            Venta {{ formatPeso(destino.precio) }}
            <span v-if="margen" :class="['ml-1 text-[11px] font-semibold rounded-full px-1.5 tabular-nums', COLOR_MARGEN[margen.nivel]]"
              :title="TEXTO_MARGEN[margen.nivel]">{{ formatFactor(margen.factor) }}</span>
          </p>
        </div>
        <button @click="crear" :disabled="guardando"
          class="flex items-center gap-1.5 px-4 py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
          <IconoS v-if="guardando" class="w-4 h-4" />{{ reemplazar ? 'Volver a copiar' : 'Crear receta' }}
        </button>
      </div>
    </template>
  </PanelCostos>
</template>
