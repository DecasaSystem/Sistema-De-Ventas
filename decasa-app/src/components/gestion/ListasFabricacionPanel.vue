<script setup>
/**
 * Gestión → Ajustes → Listas de fabricación.
 *
 * Lo que se escoge en Nueva orden (y Editar orden, Producir) al pedir un mueble
 * personalizado o un diseño nuevo: material, patas, estructura, tamaño…
 * (usuario, 2026-12-12: "un select predeterminado de maderas que ni siquiera
 * manejamos; desde Gestión se pone lo que se puede elegir, cosas que sí usamos").
 *
 * Las listas de fábrica están en `constants/specsConfig.js`; aquí se guardan
 * solo las que se cambian (`opciones_fabricacion`, clave plantilla:campo). Cada
 * cambio se guarda de una vez, como los trabajos de restauración. Lo que ya
 * está escrito en órdenes viejas no cambia.
 *
 * "De Costos" (usuario, 2026-12-14): busca en los materiales de Costos y agrega
 * el nombre tal cual, para que lo que se escoge en la orden se llame igual que
 * el material con el que se arma la receta. Solo quien ve Costos (los
 * materiales son precios de costo).
 */
import { ref, computed } from 'vue'
import { getMateriales } from '@/api/materiales'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { guardarAjustesSistema } from '@/api/ajustes'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { LISTAS_FABRICACION, listaDe } from '@/constants/specsConfig'
import { ListBulletIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'

const props = defineProps({ mapa: { type: Object, default: () => ({}) } })
const emit  = defineEmits(['guardado'])
const toast = useToast()

// Los muebles, en el orden de specsConfig, cada uno con sus listas.
const muebles = computed(() => {
  const out = []
  for (const l of LISTAS_FABRICACION) {
    let m = out.find(x => x.plantilla === l.plantilla)
    if (!m) out.push(m = { plantilla: l.plantilla, titulo: l.mueble, listas: [] })
    m.listas.push(l)
  }
  return out
})

const escogido = ref(muebles.value[0]?.plantilla ?? null)
const mueble   = computed(() => muebles.value.find(m => m.plantilla === escogido.value) ?? null)

const cambiada = (l) => !!listaDe(props.mapa, l)
const opciones = (l) => listaDe(props.mapa, l) ?? l.fabrica
const cuantasCambiadas = (m) => m.listas.filter(cambiada).length

const nuevas    = ref({})        // clave → lo que se está escribiendo
const guardando = ref('')

async function guardar(clave, lista, aviso) {
  if (guardando.value) return false
  guardando.value = clave
  const mapa = { ...(props.mapa ?? {}) }
  if (lista) mapa[clave] = lista
  else delete mapa[clave]
  // Un campo que se partió (material → base y cubierta): la lista vieja ya se
  // copió a las dos nuevas; se quita cuando ninguna la sigue usando.
  for (const l of LISTAS_FABRICACION) {
    if (l.antes && l.antes in mapa && !(l.clave in mapa)) mapa[l.clave] = mapa[l.antes]
  }
  for (const l of LISTAS_FABRICACION) if (l.antes) delete mapa[l.antes]
  if (!lista) delete mapa[clave]
  try {
    const { data } = await guardarAjustesSistema({ opciones_fabricacion: mapa })
    // Las pantallas abiertas en esta sesión (Nueva orden…) lo ven de una vez.
    useAjustesSistema().value = { ...useAjustesSistema().value, opciones_fabricacion: data.opciones_fabricacion }
    emit('guardado', data)
    toast.success(aviso)
    return true
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
    return false
  } finally {
    guardando.value = ''
  }
}

async function agregar(l) {
  const t = (nuevas.value[l.clave] ?? '').trim()
  if (!t) return
  const actuales = opciones(l)
  if (actuales.some(x => x.toLowerCase() === t.toLowerCase())) {
    toast.error('Esa opción ya está en la lista.')
    return
  }
  if (await guardar(l.clave, [...actuales, t], 'Opción agregada.')) nuevas.value[l.clave] = ''
}

function quitar(l, i) {
  const actuales = [...opciones(l)]
  if (actuales.length <= 1) {
    toast.error('Deja al menos una opción: agrega la nueva antes de quitar esta.')
    return
  }
  actuales.splice(i, 1)
  guardar(l.clave, actuales, 'Opción quitada.')
}

async function deFabrica(l) {
  if (!await confirmar(`¿Volver la lista "${l.campo}" de ${l.mueble} a como venía? Queda: ${l.fabrica.join(', ')}.`, { boton: 'Volver a la de fábrica', tono: 'aviso' })) return
  guardar(l.clave, null, 'La lista volvió a la de fábrica.')
}

// ── De Costos ──
const auth = useAuthStore()
const buscandoEn = ref('')       // clave de la lista que está buscando en Costos
const textoCostos = ref('')
const encontrados = ref([])
const buscandoCostos = ref(false)
let espera = null, pedido = 0

function abrirCostos(l) {
  buscandoEn.value = buscandoEn.value === l.clave ? '' : l.clave
  textoCostos.value = ''
  encontrados.value = []
}

function buscarCostos() {
  clearTimeout(espera)
  const t = textoCostos.value.trim()
  if (t.length < 2) { encontrados.value = []; return }
  espera = setTimeout(async () => {
    const yo = ++pedido
    buscandoCostos.value = true
    try {
      const { data } = await getMateriales(t)
      if (yo !== pedido) return
      const vistos = new Set()
      encontrados.value = data.map(m => (m.nombre ?? '').trim())
        .filter(n => n && !vistos.has(n.toLowerCase()) && vistos.add(n.toLowerCase()))
        .slice(0, 12)
    } catch {
      if (yo === pedido) encontrados.value = []
    } finally {
      if (yo === pedido) buscandoCostos.value = false
    }
  }, 300)
}

// Solo en las listas que son de un material (madera, base, cubierta, estructura);
// en "Puestos" o "Brazos" no tiene sentido buscar en Costos.
const esDeMaterial = (l) => /material/.test(l.clave.split(':')[1] ?? '')

const yaEsta = (l, n) => opciones(l).some(o => o.toLowerCase() === n.toLowerCase())

function agregarDeCostos(l, n) {
  if (yaEsta(l, n)) return
  guardar(l.clave, [...opciones(l), n.slice(0, 60)], `${n} agregado.`)
}

const campo = 'flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
        <ListBulletIcon class="w-4 h-4 text-blue-600" />
        Listas de fabricación
      </h3>
      <p class="text-xs text-gray-400 mt-0.5">
        Lo que se escoge en Nueva orden al pedir un mueble personalizado o un diseño nuevo (material, patas,
        estructura, tamaño…). Deja solo lo que de verdad manejan. Las órdenes que ya están hechas no cambian.
      </p>
    </div>

    <div class="flex flex-wrap gap-1.5">
      <button
        v-for="m in muebles" :key="m.plantilla" type="button" @click="escogido = m.plantilla"
        :class="['px-3 py-1.5 rounded-full text-xs font-semibold', escogido === m.plantilla ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
      >{{ m.titulo }}<span v-if="cuantasCambiadas(m)" class="ml-1 opacity-75">· {{ cuantasCambiadas(m) }}</span></button>
    </div>

    <div v-if="mueble" class="divide-y divide-gray-100">
      <div v-for="l in mueble.listas" :key="l.clave" class="py-3 space-y-2">
        <div class="flex items-center justify-between gap-2">
          <p class="text-sm font-semibold text-gray-800">{{ l.campo }}</p>
          <button
            v-if="cambiada(l)" type="button" :disabled="!!guardando" @click="deFabrica(l)"
            class="text-xs font-semibold text-gray-500 hover:text-gray-700 disabled:opacity-50"
          >Volver a la de fábrica</button>
          <span v-else class="text-xs text-gray-400">De fábrica</span>
        </div>

        <div class="flex flex-wrap gap-1.5">
          <span
            v-for="(o, i) in opciones(l)" :key="o"
            class="inline-flex items-center gap-1 pl-2.5 pr-1 py-1 rounded-full bg-gray-100 text-xs font-semibold text-gray-700"
          >
            {{ o }}
            <button
              type="button" :disabled="!!guardando" @click="quitar(l, i)"
              class="w-4 h-4 rounded-full text-gray-400 hover:text-red-500 disabled:opacity-50"
              :aria-label="`Quitar ${o}`"
            >×</button>
          </span>
        </div>

        <form class="flex gap-2" @submit.prevent="agregar(l)">
          <input v-model="nuevas[l.clave]" maxlength="60" :placeholder="`Agregar a ${l.campo.toLowerCase()}`" :class="campo" />
          <button
            type="submit" :disabled="!(nuevas[l.clave] ?? '').trim() || !!guardando"
            class="px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50"
          >Agregar</button>
          <button
            v-if="auth.puedeCostos && esDeMaterial(l)" type="button" @click="abrirCostos(l)"
            :class="['px-3 py-2 rounded-lg text-xs font-semibold border', buscandoEn === l.clave ? 'border-blue-600 text-blue-600' : 'border-gray-300 text-gray-600']"
          >De Costos</button>
        </form>

        <div v-if="buscandoEn === l.clave" class="rounded-lg border border-gray-200 p-2.5 space-y-2">
          <input
            v-model="textoCostos" @input="buscarCostos" placeholder="Buscar un material de Costos…"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <IconoS v-if="buscandoCostos" class="w-4 h-4 text-blue-500" />
          <p v-else-if="textoCostos.trim().length >= 2 && !encontrados.length" class="text-xs text-gray-400">Ningún material con ese nombre.</p>
          <div v-else class="flex flex-wrap gap-1.5">
            <button
              v-for="n in encontrados" :key="n" type="button" :disabled="yaEsta(l, n) || !!guardando" @click="agregarDeCostos(l, n)"
              :class="['px-2.5 py-1 rounded-full text-xs font-semibold', yaEsta(l, n) ? 'bg-gray-100 text-gray-400' : 'bg-blue-50 text-blue-700 hover:bg-blue-100']"
            >{{ yaEsta(l, n) ? '✓ ' : '+ ' }}{{ n }}</button>
          </div>
          <p class="text-[11px] text-gray-400">Se agrega con el mismo nombre del material, así la orden y la receta hablan de lo mismo.</p>
        </div>
      </div>
    </div>
  </div>
</template>
