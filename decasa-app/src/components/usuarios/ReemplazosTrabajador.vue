<script setup>
/**
 * Trabajadores → ficha → "Va a reemplazar a alguien" (usuario, 2026-12-22).
 *
 * Mientras dura, la persona trabaja con la tienda a la que va: sus órdenes (y
 * las suyas de siempre), su inventario, Surtir, Traslado y su caja; acepta lo
 * que le mandaron a quien cubre. Bonificaciones lo cuenta solo: es el mismo
 * renglón de Bonificaciones → Reemplazos. Al día siguiente del regreso todo
 * vuelve solo, sin tocar la tienda de la ficha.
 *
 *   Cubre a alguien → reemplazo (cuenta en la bonificación de esa tienda).
 *   Va a apoyar     → solo cambia la tienda con la que trabaja; la
 *                     bonificación no se toca.
 */
import { ref, computed, onMounted, watch } from 'vue'
import {
  getReemplazosUsuario, getEquipoParaReemplazo, crearReemplazo,
  editarReemplazo, yaVolvioReemplazo, quitarReemplazo,
} from '@/api/usuarios'
import { getTiendas } from '@/api/ordenes'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { hoyBogota } from '@/utils/fechas'
import IconoS from '@/components/common/IconoS.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { ArrowsRightLeftIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ usuario: { type: Object, required: true } })
const toast = useToast()

const vigentes   = ref([])
const terminados = ref([])
const cargando   = ref(true)
const tiendas    = ref([])
const ocupado    = ref(null)   // id del movimiento con una acción en curso

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
function dia(f) {
  if (!f) return ''
  const [, m, d] = f.split('-').map(Number)
  return `${d} ${MESES[m - 1]}`
}
function errorDe(e, porDefecto) {
  const d = e?.response?.data
  return d?.message ?? (d?.errors ? Object.values(d.errors)[0]?.[0] : null) ?? porDefecto
}

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getReemplazosUsuario(props.usuario.id)
    vigentes.value   = data.vigentes ?? []
    terminados.value = data.terminados ?? []
  } catch {
    vigentes.value = []
  } finally {
    cargando.value = false
  }
}

onMounted(async () => {
  cargar()
  try {
    const { data } = await getTiendas()
    tiendas.value = Array.isArray(data) ? data : []
  } catch {}
})

function frase(r) {
  const donde = r.tienda_nombre ?? 'otra tienda'
  if (!r.es_suyo) return `${r.usuario_nombre} cubre a ${props.usuario.nombre} en ${donde}`
  return r.reemplaza_a ? `Cubre a ${r.reemplaza_a} en ${donde}` : `Apoya en ${donde}`
}

// ── Hoja: registrar ─────────────────────────────────────────────────────────
const hoja      = ref(false)
const guardando = ref(false)
const errorHoja = ref('')
const form = ref({ tipo: 'reemplazo', tienda_id: '', reemplaza_a_id: '', desde: '', hasta: '', nota: '' })
const equipo = ref([])
const cargandoEquipo = ref(false)

// A dónde puede ir: tiendas abiertas que no son la suya ni la sede de independientes.
const opcionesTienda = computed(() => tiendas.value
  .filter(t => t.activa !== false && !t.es_independientes && Number(t.id) !== Number(props.usuario.tienda_default_id))
  .map(t => ({ id: t.id, nombre: t.nombre, detalle: t.ciudad ?? '' })))

const opcionesEquipo = computed(() => equipo.value
  .filter(p => Number(p.id) !== Number(props.usuario.id))
  .map(p => ({ id: p.id, nombre: p.nombre })))

function abrirHoja() {
  form.value = { tipo: 'reemplazo', tienda_id: '', reemplaza_a_id: '', desde: hoyBogota(), hasta: '', nota: '' }
  equipo.value = []
  errorHoja.value = ''
  hoja.value = true
}

// El equipo de bonificaciones de esa tienda el mes en que empieza: a esos se
// puede cubrir (la misma lista que exige Bonificaciones).
watch(() => [form.value.tienda_id, form.value.desde?.slice(0, 7), form.value.tipo], async () => {
  form.value.reemplaza_a_id = ''
  equipo.value = []
  if (!hoja.value || form.value.tipo !== 'reemplazo' || !form.value.tienda_id) return
  cargandoEquipo.value = true
  try {
    const { data } = await getEquipoParaReemplazo(form.value.tienda_id, form.value.desde || hoyBogota())
    equipo.value = Array.isArray(data) ? data : []
  } catch {
    equipo.value = []
  } finally {
    cargandoEquipo.value = false
  }
})

const listo = computed(() => form.value.tienda_id && form.value.desde && form.value.hasta
  && form.value.hasta >= form.value.desde
  && (form.value.tipo === 'apoyo' || form.value.reemplaza_a_id))

async function guardar() {
  if (!listo.value || guardando.value) return
  guardando.value = true
  errorHoja.value = ''
  try {
    await crearReemplazo(props.usuario.id, {
      tipo: form.value.tipo,
      tienda_id: form.value.tienda_id,
      reemplaza_a_id: form.value.tipo === 'reemplazo' ? form.value.reemplaza_a_id : null,
      desde: form.value.desde,
      hasta: form.value.hasta,
      nota: form.value.nota?.trim() || null,
    })
    hoja.value = false
    toast.success(form.value.tipo === 'apoyo' ? 'Apoyo registrado' : 'Reemplazo registrado')
    cargar()
  } catch (e) {
    errorHoja.value = errorDe(e, 'No se pudo guardar.')
  } finally {
    guardando.value = false
  }
}

// ── Hoja: cambiar fechas ────────────────────────────────────────────────────
const editando = ref(null)
const editForm = ref({ desde: '', hasta: '' })
const errorEdit = ref('')

function abrirEditar(r) {
  editando.value = r
  editForm.value = { desde: r.desde, hasta: r.hasta ?? '' }
  errorEdit.value = ''
}

async function guardarFechas() {
  const r = editando.value
  if (!r || !editForm.value.hasta || editForm.value.hasta < editForm.value.desde) return
  ocupado.value = r.id
  errorEdit.value = ''
  try {
    await editarReemplazo(props.usuario.id, r.id, { desde: editForm.value.desde, hasta: editForm.value.hasta })
    editando.value = null
    toast.success('Fechas cambiadas')
    cargar()
  } catch (e) {
    errorEdit.value = errorDe(e, 'No se pudieron cambiar las fechas.')
  } finally {
    ocupado.value = null
  }
}

async function yaVolvio(r) {
  const ok = await confirmar(
    `¿${props.usuario.nombre} ya volvió? Desde hoy trabaja otra vez con su tienda. Termina ayer en ${r.tienda_nombre}.`,
    { boton: 'Ya volvió', tono: 'normal' })
  if (!ok) return
  ocupado.value = r.id
  try {
    await yaVolvioReemplazo(props.usuario.id, r.id)
    toast.success('Listo: volvió a su tienda')
    cargar()
  } catch (e) {
    toast.error(errorDe(e, 'No se pudo cerrar.'))
  } finally {
    ocupado.value = null
  }
}

async function quitar(r) {
  const ok = await confirmar(
    `¿Quitar este ${r.tipo === 'apoyo' ? 'apoyo' : 'reemplazo'}? Es como si no hubiera pasado: también se quita de Bonificaciones y se rehace lo que no se ha pagado.`,
    { boton: 'Quitar', tono: 'peligro' })
  if (!ok) return
  ocupado.value = r.id
  try {
    await quitarReemplazo(props.usuario.id, r.id)
    toast.success('Quitado')
    cargar()
  } catch (e) {
    toast.error(errorDe(e, 'No se pudo quitar.'))
  } finally {
    ocupado.value = null
  }
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div class="flex items-center gap-2">
      <ArrowsRightLeftIcon class="w-5 h-5 text-gray-400" />
      <p class="text-xs font-semibold text-gray-500 uppercase flex-1">Reemplazos y apoyos</p>
      <button
        @click="abrirHoja"
        class="bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-1.5 hover:bg-blue-700"
      >
        Va a otra tienda
      </button>
    </div>
    <p class="text-xs text-gray-500 leading-snug">
      Mientras dura, trabaja con esa tienda: sus órdenes, su inventario, Surtir, Traslado y su caja.
      Sus ventas las sigue viendo. Al volver, todo regresa solo.
    </p>

    <div v-if="cargando" class="flex justify-center py-2"><IconoS class="w-5 h-5 text-blue-500" /></div>

    <template v-else>
      <p v-if="!vigentes.length" class="text-xs text-gray-400">No tiene ninguno ahora ni programado.</p>

      <div
        v-for="r in vigentes"
        :key="r.id"
        class="rounded-xl border px-3 py-2.5 space-y-2"
        :class="r.en_curso ? 'border-amber-200 bg-amber-50' : 'border-gray-200'"
      >
        <div class="flex items-start gap-2">
          <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-gray-800">{{ frase(r) }}</p>
            <p class="text-xs text-gray-500">
              Del {{ dia(r.desde) }} al {{ r.hasta ? dia(r.hasta) : 'sin fecha' }}
              <span v-if="r.nota"> · {{ r.nota }}</span>
            </p>
          </div>
          <span
            class="rounded-full text-xs font-semibold px-2 py-0.5 flex-shrink-0"
            :class="r.en_curso ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-600'"
          >{{ r.en_curso ? 'Ahora' : 'Programado' }}</span>
        </div>
        <div v-if="r.es_suyo" class="flex flex-wrap gap-2">
          <button
            @click="abrirEditar(r)" :disabled="ocupado === r.id"
            class="rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 px-2.5 py-1 hover:bg-gray-50 disabled:opacity-50"
          >Cambiar fechas</button>
          <button
            v-if="r.en_curso" @click="yaVolvio(r)" :disabled="ocupado === r.id"
            class="rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 px-2.5 py-1 hover:bg-gray-50 disabled:opacity-50"
          >Ya volvió</button>
          <button
            @click="quitar(r)" :disabled="ocupado === r.id"
            class="rounded-lg text-xs font-semibold text-red-600 px-2.5 py-1 hover:bg-red-50 disabled:opacity-50"
          >Quitar</button>
        </div>
        <p v-else class="text-xs text-gray-500">Se cambia en la ficha de {{ r.usuario_nombre }}.</p>
      </div>

      <details v-if="terminados.length" class="text-xs">
        <summary class="text-gray-500 cursor-pointer">Los últimos que terminaron</summary>
        <ul class="mt-2 space-y-1">
          <li v-for="r in terminados" :key="r.id" class="text-gray-500">
            {{ frase(r) }} · del {{ dia(r.desde) }} al {{ dia(r.hasta) }}
          </li>
        </ul>
      </details>
    </template>
  </div>

  <!-- Hoja: va a otra tienda -->
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="hoja" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="hoja = false">
        <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[92vh] overflow-y-auto">
          <div class="sticky top-0 bg-white px-4 pt-4 pb-3 border-b border-gray-100 flex items-center gap-2">
            <h3 class="text-base font-bold text-gray-800 flex-1">{{ usuario.nombre }} va a otra tienda</h3>
            <button @click="hoja = false" aria-label="Cerrar" class="text-gray-400 hover:text-gray-600"><XMarkIcon class="w-5 h-5" /></button>
          </div>

          <div class="p-4 space-y-4">
            <div class="bg-gray-100 rounded-xl p-1 flex">
              <button
                v-for="op in [{ v: 'reemplazo', t: 'Cubre a alguien' }, { v: 'apoyo', t: 'Va a apoyar' }]"
                :key="op.v"
                @click="form.tipo = op.v"
                class="flex-1 rounded-lg py-1.5 text-xs font-semibold"
                :class="form.tipo === op.v ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500'"
              >{{ op.t }}</button>
            </div>
            <p class="text-xs text-gray-500 leading-snug">
              <template v-if="form.tipo === 'reemplazo'">
                Ocupa el puesto de alguien del equipo: en Bonificaciones se lleva la parte de esos días de quien cubre.
              </template>
              <template v-else>
                Ayuda sin cubrir a nadie. Solo cambia la tienda con la que trabaja; la bonificación no se toca.
              </template>
            </p>

            <fieldset class="min-w-0">
              <legend class="text-xs font-semibold text-gray-600 mb-1.5">¿A qué tienda?</legend>
              <ListaEscoger v-model="form.tienda_id" :opciones="opcionesTienda" etiqueta="Tienda" />
            </fieldset>

            <fieldset v-if="form.tipo === 'reemplazo' && form.tienda_id" class="min-w-0">
              <legend class="text-xs font-semibold text-gray-600 mb-1.5">¿A quién cubre?</legend>
              <div v-if="cargandoEquipo" class="flex justify-center py-2"><IconoS class="w-5 h-5 text-blue-500" /></div>
              <p v-else-if="!opcionesEquipo.length" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                Esa tienda no tiene equipo de bonificaciones ese mes. Si solo va a ayudar, escoge "Va a apoyar".
              </p>
              <ListaEscoger v-else v-model="form.reemplaza_a_id" :opciones="opcionesEquipo" etiqueta="A quién cubre" />
            </fieldset>

            <div class="grid grid-cols-2 gap-3">
              <label class="block">
                <span class="text-xs font-semibold text-gray-600">Desde</span>
                <input v-model="form.desde" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </label>
              <label class="block">
                <span class="text-xs font-semibold text-gray-600">Hasta</span>
                <input v-model="form.hasta" type="date" :min="form.desde" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </label>
            </div>
            <p class="text-xs text-gray-500 -mt-2">El último día que está allá. Si se alarga o vuelve antes, se cambia después.</p>

            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Nota (opcional)</span>
              <input v-model="form.nota" type="text" maxlength="200" placeholder="Ej.: vacaciones de Paola" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </label>

            <p v-if="errorHoja" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ errorHoja }}</p>

            <button
              @click="guardar"
              :disabled="!listo || guardando"
              class="w-full bg-blue-600 text-white rounded-lg text-sm font-semibold py-2.5 disabled:opacity-50 flex items-center justify-center gap-2"
            >
              <IconoS v-if="guardando" class="w-4 h-4" />
              {{ guardando ? 'Guardando…' : 'Guardar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Hoja: cambiar fechas -->
    <Transition name="fade">
      <div v-if="editando" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="editando = null">
        <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-4 space-y-4">
          <div class="flex items-center gap-2">
            <h3 class="text-base font-bold text-gray-800 flex-1">Cambiar fechas</h3>
            <button @click="editando = null" aria-label="Cerrar" class="text-gray-400 hover:text-gray-600"><XMarkIcon class="w-5 h-5" /></button>
          </div>
          <p class="text-sm text-gray-600">{{ frase(editando) }}</p>
          <div class="grid grid-cols-2 gap-3">
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Desde</span>
              <input v-model="editForm.desde" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </label>
            <label class="block">
              <span class="text-xs font-semibold text-gray-600">Hasta</span>
              <input v-model="editForm.hasta" type="date" :min="editForm.desde" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </label>
          </div>
          <p v-if="errorEdit" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ errorEdit }}</p>
          <button
            @click="guardarFechas"
            :disabled="!editForm.hasta || editForm.hasta < editForm.desde || ocupado === editando.id"
            class="w-full bg-blue-600 text-white rounded-lg text-sm font-semibold py-2.5 disabled:opacity-50 flex items-center justify-center gap-2"
          >
            <IconoS v-if="ocupado === editando.id" class="w-4 h-4" />
            {{ ocupado === editando.id ? 'Guardando…' : 'Guardar' }}
          </button>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
