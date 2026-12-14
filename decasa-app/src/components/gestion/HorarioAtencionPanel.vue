<script setup>
/**
 * Gestión → Ajustes → Horario de atención y días especiales.
 *
 * Es la única fuente del horario (usuario, 2026-12-09): lo copia el asesor en
 * Herramientas y lo leen los agentes de chat (Elena) para saber si hay alguien
 * atendiendo y qué horas ofrecer para una cita. Antes estaba escrito a mano en
 * Herramientas y aparte en el negocio.json de los agentes, y ya no coincidían.
 */
import { ref, computed, onMounted } from 'vue'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import {
  guardarAjustesSistema, getDiasEspeciales, crearDiaEspecial, actualizarDiaEspecial, eliminarDiaEspecial,
} from '@/api/ajustes'
import { getTiendas, actualizarTienda } from '@/api/tiendas'
import EditorHorario from './EditorHorario.vue'
import IconoS from '@/components/common/IconoS.vue'
import { copiaHorario, horarioParaGuardar, horarioValido, horaLegible, resumenHorario } from '@/utils/horario'
import { hoyBogota } from '@/utils/fechas'
import { olvidarCalendario } from '@/utils/calendario'
import { ClockIcon, CalendarDaysIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ horario: { type: Object, default: null } })
const emit  = defineEmits(['guardado'])
const toast = useToast()

// ── Horario: el general y el de cada tienda, en un solo lugar ───────────
// (usuario, 2026-12-12: "en vez de 2 apartados para lo mismo, 1 solo"). Cada
// tienda usa el general o el suyo (`tiendas.horario`, null = el general).
const general   = ref(props.horario)          // el general como está guardado
const tiendas   = ref([])                     // todas menos la de independientes
const seleccion = ref('general')              // 'general' o el id de una tienda
const propio    = ref(false)                  // la tienda escogida tiene horario propio
const editable  = ref(copiaHorario(props.horario))
const guardando = ref(false)

const tienda = computed(() => tiendas.value.find(t => t.id === seleccion.value) ?? null)

/** Lo que hay guardado para lo escogido, en la forma de comparar. */
function guardadoDe(sel) {
  if (sel === 'general') return JSON.stringify(horarioParaGuardar(copiaHorario(general.value)))
  const t = tiendas.value.find(x => x.id === sel)
  return t?.horario ? JSON.stringify(horarioParaGuardar(copiaHorario(t.horario))) : null
}
const actual = () => seleccion.value !== 'general' && !propio.value ? null : JSON.stringify(horarioParaGuardar(editable.value))
const cambio = computed(() => actual() !== guardadoDe(seleccion.value))

function cargarSeleccion(sel) {
  seleccion.value = sel
  if (sel === 'general') {
    propio.value   = true
    editable.value = copiaHorario(general.value)
    return
  }
  const t = tiendas.value.find(x => x.id === sel)
  propio.value   = !!t?.horario
  // Al pasar a horario propio se arranca del general: casi siempre cambia poco.
  editable.value = copiaHorario(t?.horario ?? general.value)
}

async function escoger(sel) {
  if (sel === seleccion.value) return
  if (cambio.value && !await confirmar('¿Dejar los cambios sin guardar? Lo que cambiaste en este horario se pierde.', { boton: 'Dejarlos', tono: 'aviso' })) return
  cargarSeleccion(sel)
}

async function guardarHorario() {
  if ((seleccion.value === 'general' || propio.value) && !horarioValido(editable.value)) {
    toast.error('Revisa las horas marcadas en rojo.')
    return
  }
  guardando.value = true
  try {
    if (seleccion.value === 'general') {
      const { data } = await guardarAjustesSistema({ horario_atencion: horarioParaGuardar(editable.value) })
      general.value = data.horario_atencion
      emit('guardado', data)
      toast.success('Horario general guardado.')
    } else {
      const t = tienda.value
      const horario = propio.value ? horarioParaGuardar(editable.value) : null
      const { data } = await actualizarTienda(t.id, { horario })
      t.horario = data?.horario !== undefined ? data.horario : horario
      olvidarCalendario()
      toast.success(t.horario ? `${nombreSede(t)} quedó con su propio horario.` : `${nombreSede(t)} usa el horario general.`)
    }
    cargarSeleccion(seleccion.value)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar el horario.')
  } finally {
    guardando.value = false
  }
}

// ── Días especiales ──────────────────────────────────────────────────────
const dias      = ref([])
const sedes     = ref([])
const cargando  = ref(true)
const vacio     = () => ({ id: null, fecha: '', tienda_id: null, cerrado: true, abre: '08:00', cierra: '12:00', nota: '' })
const form      = ref(vacio())
const enviando  = ref(false)

const nombreSede = (t) => t?.nombre_publico || t?.nombre || ''

async function cargarDias() {
  cargando.value = true
  try {
    const [d, t] = await Promise.all([getDiasEspeciales(), getTiendas()])
    dias.value    = d.data
    tiendas.value = t.data.filter(x => !x.es_independientes)
    sedes.value   = tiendas.value.filter(x => x.visible_publico)
  } catch {
    toast.error('No se pudieron cargar los días especiales.')
  } finally {
    cargando.value = false
  }
}
onMounted(cargarDias)

function editar(d) {
  form.value = {
    id: d.id, fecha: d.fecha, tienda_id: d.tienda_id, cerrado: d.cerrado,
    abre: d.abre ?? '08:00', cierra: d.cierra ?? '12:00', nota: d.nota ?? '',
  }
}

async function guardarDia() {
  if (!form.value.fecha) { toast.error('Escoge el día.'); return }
  if (!form.value.cerrado && (!form.value.abre || !form.value.cierra || form.value.cierra <= form.value.abre)) {
    toast.error('El cierre tiene que ser después de abrir.')
    return
  }
  enviando.value = true
  const { id, ...cuerpo } = form.value
  try {
    if (id) await actualizarDiaEspecial(id, cuerpo)
    else    await crearDiaEspecial(cuerpo)
    toast.success(id ? 'Día especial guardado.' : 'Día especial agregado.')
    form.value = vacio()
    await cargarDias()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    enviando.value = false
  }
}

async function quitar(d) {
  if (!await confirmar(`¿Quitar el día especial del ${fechaCorta(d.fecha)}? Ese día vuelve al horario de siempre.`, { boton: 'Quitar', tono: 'peligro' })) return
  try {
    await eliminarDiaEspecial(d.id)
    if (form.value.id === d.id) form.value = vacio()
    await cargarDias()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo quitar.')
  }
}

const DIAS  = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb']
const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
function fechaCorta(f) {
  const [a, m, d] = f.split('-').map(Number)
  const dia = new Date(Date.UTC(a, m - 1, d)).getUTCDay()
  return `${DIAS[dia]} ${d} ${MESES[m - 1]}`
}

const yaPaso = (f) => f < hoyBogota()
const campo  = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <div class="space-y-3">
    <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <div>
        <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
          <ClockIcon class="w-4 h-4 text-blue-600" />
          Horario de atención
        </h3>
        <p class="text-xs text-gray-400 mt-0.5">
          El que copia el asesor en Herramientas y el que usan los agentes de chat para saber si hay
          alguien atendiendo y qué horas ofrecer para una cita. Si una tienda abre distinto, escógela
          y ponle su propio horario.
        </p>
      </div>

      <div class="flex flex-wrap gap-1.5">
        <button
          type="button" @click="escoger('general')"
          :class="['px-3 py-1.5 rounded-full text-xs font-semibold', seleccion === 'general' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
        >General</button>
        <button
          v-for="t in tiendas" :key="t.id" type="button" @click="escoger(t.id)"
          :class="['px-3 py-1.5 rounded-full text-xs font-semibold max-w-full truncate', seleccion === t.id ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
        >{{ t.nombre }}<span v-if="t.horario" class="ml-1 opacity-75">· propio</span></button>
      </div>

      <template v-if="tienda">
        <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
          <button type="button" @click="propio = false"
            :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', !propio ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            Igual al general
          </button>
          <button type="button" @click="propio = true"
            :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', propio ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            Su propio horario
          </button>
        </div>
        <p v-if="!propio" class="text-xs text-gray-500">
          {{ resumenHorario(general) || 'Todavía no hay horario general: ponlo en "General".' }}
        </p>
        <p v-if="!tienda.visible_publico" class="text-xs text-gray-400">Esta tienda no se le dice al cliente.</p>
      </template>

      <EditorHorario v-if="!tienda || propio" v-model="editable" />

      <div class="flex justify-end">
        <button
          type="button" :disabled="!cambio || guardando" @click="guardarHorario"
          class="px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50"
        >{{ guardando ? 'Guardando…' : (tienda ? `Guardar horario de ${tienda.nombre}` : 'Guardar horario general') }}</button>
      </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <div>
        <h3 class="text-sm font-bold text-gray-800 flex items-center gap-2">
          <CalendarDaysIcon class="w-4 h-4 text-blue-600" />
          Días especiales
        </h3>
        <p class="text-xs text-gray-400 mt-0.5">
          El 24 y el 31 de diciembre, un inventario, un cierre por obra. Los festivos no hace falta
          ponerlos: se calculan solos. Herramientas los avisa 15 días antes.
        </p>
      </div>

      <div v-if="cargando" class="flex justify-center py-2"><IconoS class="w-5 h-5 text-blue-500" /></div>
      <ul v-else-if="dias.length" class="divide-y divide-gray-100">
        <li v-for="d in dias" :key="d.id" class="py-2 flex items-center gap-2">
          <button type="button" @click="editar(d)" class="flex-1 min-w-0 text-left">
            <p :class="['text-sm font-semibold', yaPaso(d.fecha) ? 'text-gray-400' : 'text-gray-800']">
              {{ fechaCorta(d.fecha) }}
              <span class="ml-1 px-2 py-0.5 rounded-full text-xs font-semibold"
                :class="d.cerrado ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-700'">
                {{ d.cerrado ? 'Cerrado' : `${horaLegible(d.abre)} – ${horaLegible(d.cierra)}` }}
              </span>
            </p>
            <p class="text-xs text-gray-500 truncate">
              {{ d.tienda ? nombreSede(d.tienda) : 'Todas las sedes' }}<template v-if="d.nota"> · {{ d.nota }}</template>
            </p>
          </button>
          <button type="button" @click="quitar(d)" class="p-1.5 text-gray-400 hover:text-red-500" :aria-label="`Quitar ${d.fecha}`">
            <TrashIcon class="w-4 h-4" />
          </button>
        </li>
      </ul>
      <p v-else class="text-xs text-gray-400">No hay días especiales.</p>

      <form class="space-y-2 pt-2 border-t border-gray-100" @submit.prevent="guardarDia">
        <p class="text-xs font-semibold text-gray-500">{{ form.id ? 'Editar día especial' : 'Agregar un día' }}</p>
        <input type="date" v-model="form.fecha" :min="form.id ? undefined : hoyBogota()" :class="campo" />

        <div class="flex flex-wrap gap-1.5">
          <button
            type="button" @click="form.tienda_id = null"
            :class="['px-3 py-1.5 rounded-full text-xs font-semibold', form.tienda_id === null ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
          >Todas las sedes</button>
          <button
            v-for="s in sedes" :key="s.id" type="button" @click="form.tienda_id = s.id"
            :class="['px-3 py-1.5 rounded-full text-xs font-semibold', form.tienda_id === s.id ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']"
          >{{ nombreSede(s) }}</button>
        </div>

        <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
          <button type="button" @click="form.cerrado = true"
            :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', form.cerrado ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            No se abre
          </button>
          <button type="button" @click="form.cerrado = false"
            :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold', !form.cerrado ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            Abre con otro horario
          </button>
        </div>

        <div v-if="!form.cerrado" class="grid grid-cols-2 gap-2">
          <label class="text-xs text-gray-500">Abre <input type="time" v-model="form.abre" :class="campo" /></label>
          <label class="text-xs text-gray-500">Cierra <input type="time" v-model="form.cierra" :class="campo" /></label>
        </div>

        <input v-model="form.nota" maxlength="200" placeholder="Nota (ej: Nochebuena, inventario)" :class="campo" />

        <div class="flex justify-end gap-2">
          <button v-if="form.id" type="button" @click="form = vacio()"
            class="px-3 py-2 bg-gray-100 text-gray-600 rounded-lg text-xs font-semibold">Cancelar</button>
          <button type="submit" :disabled="enviando"
            class="px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50">
            {{ enviando ? 'Guardando…' : (form.id ? 'Guardar' : 'Agregar') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
