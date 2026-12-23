<script setup>
/**
 * Programación del taller (usuario, 2026-12-22): lo que se va a fabricar cada
 * día o cada semana, cuántos, qué día arranca y quién hace cada paso.
 *
 * Se programa desde Producir ("Programar"). Aquí se ve la semana, se arranca
 * antes, se cambia el día o a quién se le asigna, se quita y se saca la hoja
 * para pegar en el taller. Lo programado arranca solo el día que le toca.
 * La regla vive en el servidor (ProgramacionDelTaller).
 */
import { ref, computed, watch } from 'vue'
import { XMarkIcon, ChevronLeftIcon, ChevronRightIcon, PrinterIcon, PlayIcon, PencilSquareIcon, TrashIcon, PlusIcon, EllipsisHorizontalIcon } from '@heroicons/vue/24/outline'
import {
  getProgramaciones, getProgramacion, cambiarProgramacion, quitarProgramacion, arrancarProgramacion,
  pdfProgramacion, arrancarPiezaProgramada, cambiarPiezaProgramada, updateProduccion,
} from '@/api/produccion'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { hoyBogota } from '@/utils/fechas'
import AppSpinner from '@/components/common/AppSpinner.vue'
import AsignarPorPaso from '@/components/produccion/AsignarPorPaso.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'

const props = defineProps({
  abierta: { type: Boolean, default: false },
  // Abrir en la semana de esta programación (id) o en la de hoy ('hoy' / null).
  enfocar: { type: [Number, String], default: null },
  puedeCambiar: { type: Boolean, default: false },
  // Sube cada vez que algo se programa desde Producir: se vuelve a pedir.
  recargar: { type: Number, default: 0 },
})
const emit = defineEmits(['cerrar', 'agregar', 'cambio'])

const toast = useToast()
const { nombre: nombreProceso, cargar: cargarTipos } = useTiposProceso()
cargarTipos()
const nombrePaso = (c) => nombreProceso(String(c)) ?? c

// ── Fechas en texto 'YYYY-MM-DD' (día del negocio) ──────────────────────────
const aFecha = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d) }
const aTexto = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const sumar = (s, n) => { const d = aFecha(s); d.setDate(d.getDate() + n); return aTexto(d) }
const DIAS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb']
const DIAS_LARGOS = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']
const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
const corto = (s) => { const d = aFecha(s); return `${DIAS[d.getDay()]} ${d.getDate()} ${MESES[d.getMonth()]}` }
const largo = (s) => { const d = aFecha(s); return `${DIAS_LARGOS[d.getDay()]} ${d.getDate()} de ${MESES[d.getMonth()]}` }
const lunesDe = (s) => { const d = aFecha(s); return sumar(s, d.getDay() === 0 ? -6 : 1 - d.getDay()) }

const hoy = hoyBogota()
const semana = ref(lunesDe(hoy))      // lunes de la semana que se mira
const finSemana = computed(() => sumar(semana.value, 6))
const tituloSemana = computed(() => {
  if (semana.value === lunesDe(hoy)) return 'Esta semana'
  if (semana.value === sumar(lunesDe(hoy), 7)) return 'La otra semana'
  if (semana.value === sumar(lunesDe(hoy), -7)) return 'La semana pasada'
  return `Semana del ${corto(semana.value)}`
})

const cargando = ref(false)
const lista = ref([])
const diasCerrados = ref({})
let pedido = 0

async function cargar() {
  const n = ++pedido
  cargando.value = !lista.value.length
  try {
    const { data } = await getProgramaciones({ desde: semana.value, hasta: finSemana.value })
    if (n !== pedido) return
    lista.value = data.programaciones ?? []
    diasCerrados.value = data.dias_cerrados ?? {}
  } catch (e) {
    if (n === pedido) toast.error(e.response?.data?.message ?? 'No se pudo cargar la programación.')
  } finally {
    if (n === pedido) cargando.value = false
  }
}

function moverSemana(n) { semana.value = sumar(semana.value, 7 * n); lista.value = []; cargar() }
function irAHoy() { semana.value = lunesDe(hoy); lista.value = []; cargar() }

watch(() => props.abierta, async (v) => {
  if (!v) return
  if (props.enfocar && props.enfocar !== 'hoy') {
    try {
      const { data } = await getProgramacion(props.enfocar)
      semana.value = lunesDe(data.desde)
    } catch { semana.value = lunesDe(hoy) }
  } else {
    semana.value = lunesDe(hoy)
  }
  lista.value = []
  cargar()
}, { immediate: true })
watch(() => props.recargar, () => { if (props.abierta) cargar() })

// ── Cómo se pinta cada pieza ────────────────────────────────────────────────
const ETAPAS = {
  programada: { label: 'Programada',  clase: 'bg-indigo-50 text-indigo-700' },
  en_taller:  { label: 'En el taller', clase: 'bg-blue-50 text-blue-700' },
  sin_pasos:  { label: 'Sin pasos',   clase: 'bg-amber-50 text-amber-700' },
  terminada:  { label: 'Terminada',   clase: 'bg-green-50 text-green-700' },
  cancelada:  { label: 'Quitada',     clase: 'bg-gray-100 text-gray-500' },
}

function porDia(prog) {
  const grupos = {}
  for (const p of prog.piezas) {
    const k = p.arranca_el ?? ''
    ;(grupos[k] ??= []).push(p)
  }
  return Object.entries(grupos).sort(([a], [b]) => a.localeCompare(b)).map(([fecha, piezas]) => ({ fecha, piezas }))
}

const rangoTexto = (prog) => prog.desde === prog.hasta ? largo(prog.desde) : `${corto(prog.desde)} al ${corto(prog.hasta)}`

// ── Acciones ────────────────────────────────────────────────────────────────
const trabajando = ref(null)   // id de lo que se está guardando
const menuAbierto = ref(null)  // id de la programación con el menú ⋯ abierto

async function hecho(promesa, id, exito) {
  trabajando.value = id
  try {
    const { data } = await promesa()
    toast.success(data?.message ?? exito)
    emit('cambio')
    await cargar()
  } catch (e) {
    if (!e.diaCerradoCancelado) toast.error(e.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    trabajando.value = null
  }
}

async function arrancarPieza(p) {
  if (!await confirmar(`¿Arrancar ya ${p.producto} x${p.cantidad}? Entra hoy al taller con sus pasos y su gente, sin esperar al ${corto(p.arranca_el)}.`, { boton: 'Arrancar ya' })) return
  hecho(() => arrancarPiezaProgramada(p.id), p.id, 'Arrancó en el taller.')
}

async function quitarPieza(p) {
  if (!await confirmar(`¿Quitar ${p.producto} x${p.cantidad} de la programación? Se cancela y la tela y los materiales apartados vuelven a quedar libres.`, { boton: 'Quitar', tono: 'peligro' })) return
  hecho(() => updateProduccion(p.id, { estado: 'cancelado' }), p.id, 'Se quitó de la programación.')
}

async function arrancarTodo(prog) {
  menuAbierto.value = null
  if (!await confirmar(`¿Arrancar ya todo lo que espera en "${prog.titulo}"? Son ${prog.esperando}. Entran hoy al taller.`, { boton: 'Arrancar todo' })) return
  hecho(() => arrancarProgramacion(prog.id), prog.id, 'Arrancó lo programado.')
}

async function quitarTodo(prog) {
  menuAbierto.value = null
  const texto = prog.en_taller || prog.terminadas
    ? `¿Quitar lo que no ha arrancado de "${prog.titulo}"? Son ${prog.esperando}. Lo que ya está en el taller sigue.`
    : `¿Borrar la programación "${prog.titulo}"? Se cancelan sus ${prog.esperando} productos y la tela apartada vuelve a quedar libre.`
  if (!await confirmar(texto, { boton: 'Quitar', tono: 'peligro' })) return
  hecho(() => quitarProgramacion(prog.id), prog.id, 'Listo.')
}

const imprimiendo = ref(null)
async function imprimir(prog) {
  menuAbierto.value = null
  imprimiendo.value = prog.id
  try {
    const res = await pdfProgramacion(prog.id)
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
    const a = document.createElement('a')
    a.href = url
    a.download = `Programacion ${prog.desde}.pdf`
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 30000)
  } catch {
    toast.error('No se pudo bajar la hoja.')
  } finally {
    imprimiendo.value = null
  }
}

// Cambiar una pieza que espera: el día y quién hace cada paso.
const editPieza = ref(null)   // { pieza, prog, arranca_el, asignados }
function abrirPieza(p, prog) {
  editPieza.value = {
    pieza: p, prog,
    arranca_el: p.arranca_el,
    asignados: JSON.parse(JSON.stringify(Array.isArray(p.asignados) ? {} : (p.asignados ?? {}))),
  }
}
const diasPieza = computed(() => {
  const e = editPieza.value
  if (!e) return []
  const out = []
  for (let s = e.prog.desde; s <= e.prog.hasta && out.length < 32; s = sumar(s, 1)) {
    if (s >= hoy) out.push({ fecha: s, label: corto(s), cerrado: !!diasCerrados.value[s] })
  }
  return out
})
async function guardarPieza() {
  const e = editPieza.value
  trabajando.value = e.pieza.id
  try {
    await cambiarPiezaProgramada(e.pieza.id, { arranca_el: e.arranca_el, asignados: e.asignados })
    toast.success(e.arranca_el === hoy ? 'Guardado: arrancó hoy en el taller.' : 'Guardado.')
    editPieza.value = null
    emit('cambio')
    await cargar()
  } catch (err) {
    if (!err.diaCerradoCancelado) toast.error(err.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    trabajando.value = null
  }
}

// Cambiar el nombre, las notas o las fechas de la programación.
const editProg = ref(null)
function abrirProg(prog) {
  menuAbierto.value = null
  editProg.value = { id: prog.id, nombre: prog.nombre ?? '', notas: prog.notas ?? '', desde: prog.desde, hasta: prog.hasta, desdeAntes: prog.desde }
}
const corre = computed(() => {
  const e = editProg.value
  if (!e || e.desde === e.desdeAntes) return 0
  return Math.round((aFecha(e.desde) - aFecha(e.desdeAntes)) / 86400000)
})
async function guardarProg() {
  const e = editProg.value
  if (e.hasta < e.desde) { toast.error('El final va después del principio.'); return }
  trabajando.value = e.id
  try {
    await cambiarProgramacion(e.id, { nombre: e.nombre, notas: e.notas, desde: e.desde, hasta: e.hasta })
    toast.success('Programación guardada.')
    editProg.value = null
    if (lunesDe(e.desde) !== semana.value) semana.value = lunesDe(e.desde)
    emit('cambio')
    await cargar()
  } catch (err) {
    if (!err.diaCerradoCancelado) toast.error(err.response?.data?.message ?? 'No se pudo guardar.')
  } finally {
    trabajando.value = null
  }
}

function programar() {
  // De entrada, la semana que se mira (o desde hoy si ya empezó).
  const fecha = semana.value < hoy ? hoy : semana.value
  emit('agregar', { tipo: 'semana', fecha })
}

const totales = computed(() => ({
  productos: lista.value.reduce((s, p) => s + p.productos, 0),
  unidades:  lista.value.reduce((s, p) => s + p.unidades, 0),
}))
</script>

<template>
  <!-- Sin Teleport: Producir ("Agregar producto") se abre encima, y va después en la pantalla. -->
    <Transition name="fade">
      <div v-if="abierta" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="emit('cerrar')">
        <div class="absolute inset-0 bg-black/40" @click="emit('cerrar')" />
        <div class="relative bg-gray-50 rounded-t-2xl sm:rounded-2xl w-full sm:max-w-2xl max-h-[92vh] flex flex-col">
          <!-- Encabezado -->
          <div class="bg-white rounded-t-2xl px-4 pt-4 pb-3 border-b border-gray-100 space-y-3">
            <div class="flex items-start gap-2">
              <div class="flex-1 min-w-0">
                <h3 class="text-lg font-bold text-gray-800">Programación del taller</h3>
                <p class="text-xs text-gray-500">Lo programado arranca solo el día que le toca, con sus pasos y su gente.</p>
              </div>
              <button @click="emit('cerrar')" class="text-gray-400 hover:text-gray-600" aria-label="Cerrar">
                <XMarkIcon class="w-6 h-6" />
              </button>
            </div>
            <div class="flex items-center gap-2">
              <button @click="moverSemana(-1)" class="p-1.5 rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50" aria-label="Semana anterior">
                <ChevronLeftIcon class="w-4 h-4" />
              </button>
              <div class="flex-1 text-center min-w-0">
                <p class="text-sm font-semibold text-gray-800">{{ tituloSemana }}</p>
                <p class="text-xs text-gray-500">{{ corto(semana) }} al {{ corto(finSemana) }}</p>
              </div>
              <button @click="moverSemana(1)" class="p-1.5 rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50" aria-label="Semana siguiente">
                <ChevronRightIcon class="w-4 h-4" />
              </button>
            </div>
            <div class="flex items-center gap-2">
              <button v-if="semana !== lunesDe(hoy)" @click="irAHoy" class="text-xs font-semibold text-blue-600">Ir a esta semana</button>
              <p v-if="lista.length" class="text-xs text-gray-500 flex-1">
                {{ totales.productos }} producto{{ totales.productos === 1 ? '' : 's' }} · {{ totales.unidades }} unidad{{ totales.unidades === 1 ? '' : 'es' }}
              </p>
              <span v-else class="flex-1" />
              <button v-if="puedeCambiar && finSemana >= hoy" @click="programar"
                class="bg-indigo-600 text-white rounded-lg px-3 py-1.5 text-xs font-semibold hover:bg-indigo-700 flex items-center gap-1">
                <PlusIcon class="w-4 h-4" /> Programar
              </button>
            </div>
          </div>

          <!-- Contenido -->
          <div class="flex-1 overflow-y-auto p-4 space-y-3">
            <AppSpinner v-if="cargando" />
            <div v-else-if="!lista.length" class="text-center py-10 space-y-2">
              <p class="text-sm text-gray-500">No hay nada programado esta semana.</p>
              <p v-if="puedeCambiar && finSemana >= hoy" class="text-xs text-gray-400">
                Toca "Programar" y escoge qué se fabrica, cuántos, qué día y quién lo hace.
              </p>
            </div>

            <div v-for="prog in lista" :key="prog.id" class="bg-white rounded-xl shadow-sm p-3 space-y-3">
              <!-- Cabeza de la programación -->
              <div class="flex items-start gap-2">
                <div class="flex-1 min-w-0">
                  <p class="text-sm font-bold text-gray-800">{{ prog.titulo }}</p>
                  <p v-if="prog.nombre" class="text-xs text-gray-500">{{ rangoTexto(prog) }}</p>
                  <div class="flex flex-wrap gap-1.5 mt-1.5">
                    <span class="rounded-full text-xs font-semibold px-2 py-0.5 bg-gray-100 text-gray-700">
                      {{ prog.productos }} prod. · {{ prog.unidades }} und.
                    </span>
                    <span v-if="prog.esperando" class="rounded-full text-xs font-semibold px-2 py-0.5 bg-indigo-50 text-indigo-700">{{ prog.esperando }} esperando</span>
                    <span v-if="prog.en_taller" class="rounded-full text-xs font-semibold px-2 py-0.5 bg-blue-50 text-blue-700">{{ prog.en_taller }} en el taller</span>
                    <span v-if="prog.terminadas" class="rounded-full text-xs font-semibold px-2 py-0.5 bg-green-50 text-green-700">{{ prog.terminadas }} terminada{{ prog.terminadas === 1 ? '' : 's' }}</span>
                  </div>
                </div>
                <div class="relative shrink-0">
                  <button @click="menuAbierto = menuAbierto === prog.id ? null : prog.id"
                    class="p-1.5 rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50" aria-label="Más opciones">
                    <EllipsisHorizontalIcon class="w-5 h-5" />
                  </button>
                </div>
              </div>

              <!-- Menú de la programación (dentro de la tarjeta, no flotando) -->
              <div v-if="menuAbierto === prog.id" class="grid grid-cols-2 gap-1.5">
                <button @click="imprimir(prog)" :disabled="imprimiendo === prog.id"
                  class="flex items-center justify-center gap-1 rounded-lg border border-gray-200 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                  <PrinterIcon class="w-4 h-4" /> {{ imprimiendo === prog.id ? 'Bajando…' : 'Imprimir hoja' }}
                </button>
                <template v-if="puedeCambiar">
                  <button v-if="prog.hasta >= hoy" @click="menuAbierto = null; emit('agregar', { programacionId: prog.id })"
                    class="flex items-center justify-center gap-1 rounded-lg border border-gray-200 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    <PlusIcon class="w-4 h-4" /> Agregar producto
                  </button>
                  <button v-if="prog.esperando" @click="arrancarTodo(prog)"
                    class="flex items-center justify-center gap-1 rounded-lg border border-gray-200 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    <PlayIcon class="w-4 h-4" /> Arrancar todo ya
                  </button>
                  <button @click="abrirProg(prog)"
                    class="flex items-center justify-center gap-1 rounded-lg border border-gray-200 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    <PencilSquareIcon class="w-4 h-4" /> Nombre y fechas
                  </button>
                  <button v-if="prog.esperando" @click="quitarTodo(prog)"
                    class="flex items-center justify-center gap-1 rounded-lg border border-red-200 py-2 text-xs font-semibold text-red-600 hover:bg-red-50">
                    <TrashIcon class="w-4 h-4" /> Quitar lo que espera
                  </button>
                </template>
              </div>

              <p v-if="prog.notas" class="text-xs text-gray-600 bg-gray-50 rounded-lg px-2.5 py-1.5 whitespace-pre-line">{{ prog.notas }}</p>

              <!-- Más de lo que el taller saca en esos días: solo avisa -->
              <div v-if="prog.capacidad.length" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1.5 space-y-0.5">
                <p class="font-semibold">Puede que no alcance el taller</p>
                <p v-for="c in prog.capacidad" :key="c.clave">
                  {{ c.nombre }}: {{ c.programadas }} programadas y saca unas {{ String(c.alcanza).replace('.', ',') }} en esos días.
                </p>
              </div>

              <!-- Las piezas, por el día en que arrancan -->
              <div v-for="g in porDia(prog)" :key="g.fecha" class="space-y-1.5">
                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">
                  {{ g.fecha ? largo(g.fecha) : 'Sin día' }}
                  <span v-if="g.fecha === hoy" class="normal-case text-indigo-600"> · hoy</span>
                  <span v-if="diasCerrados[g.fecha]" class="normal-case text-amber-600"> · no se abre</span>
                </p>
                <div v-for="p in g.piezas" :key="p.id"
                  :class="['rounded-xl border p-2.5 space-y-2', p.etapa === 'cancelada' ? 'border-gray-100 opacity-60' : 'border-gray-200']">
                  <div class="flex items-start gap-2.5">
                    <img v-if="p.foto_url" :src="p.foto_url" alt="" class="w-11 h-11 rounded-lg object-cover bg-gray-100 shrink-0" />
                    <div v-else class="w-11 h-11 rounded-lg bg-gray-100 shrink-0" />
                    <div class="flex-1 min-w-0">
                      <p :class="['text-sm font-semibold text-gray-800', p.etapa === 'cancelada' ? 'line-through' : '']">
                        {{ p.producto }} <span class="text-gray-500 font-normal">x{{ p.cantidad }}</span>
                      </p>
                      <p v-if="p.detalle" class="text-xs text-gray-500 truncate">{{ p.detalle }}</p>
                      <p v-if="p.fecha_compromiso" class="text-xs text-gray-500">Para el {{ corto(p.fecha_compromiso) }}</p>
                    </div>
                    <span :class="['rounded-full text-xs font-semibold px-2 py-0.5 shrink-0', ETAPAS[p.etapa]?.clase]">
                      {{ p.etapa === 'en_taller' && p.paso_actual ? p.paso_actual : ETAPAS[p.etapa]?.label }}
                    </span>
                  </div>

                  <!-- Pasos y quién los hace -->
                  <div v-if="p.pasos.length" class="flex flex-wrap gap-x-3 gap-y-1 text-xs">
                    <span v-for="(paso, i) in p.pasos" :key="i"
                      :class="paso.estado === 'completado' ? 'text-green-700' : paso.estado === 'en_proceso' ? 'text-blue-700 font-semibold' : 'text-gray-600'">
                      {{ i + 1 }}. {{ paso.nombre }}:
                      <span :class="paso.quienes.length ? 'font-semibold' : 'text-gray-400'">{{ paso.quienes.length ? paso.quienes.join(', ') : 'sin asignar' }}</span>
                      <span v-if="paso.estado === 'completado'"> ✓</span>
                    </span>
                  </div>
                  <p v-else-if="p.etapa !== 'cancelada'" class="text-xs text-amber-700">Sin pasos: el día que le toca queda pendiente para armárselos.</p>

                  <!-- Lo que se puede hacer mientras espera -->
                  <div v-if="puedeCambiar && p.etapa === 'programada'" class="flex gap-1.5">
                    <button @click="arrancarPieza(p)" :disabled="trabajando === p.id"
                      class="flex-1 flex items-center justify-center gap-1 rounded-lg bg-blue-600 text-white py-1.5 text-xs font-semibold hover:bg-blue-700 disabled:opacity-50">
                      <PlayIcon class="w-4 h-4" /> Arrancar ya
                    </button>
                    <button @click="abrirPieza(p, prog)" :disabled="trabajando === p.id"
                      class="flex-1 rounded-lg border border-gray-200 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                      Día y personas
                    </button>
                    <button @click="quitarPieza(p)" :disabled="trabajando === p.id"
                      class="rounded-lg border border-red-200 px-2.5 py-1.5 text-xs font-semibold text-red-600 hover:bg-red-50 disabled:opacity-50"
                      aria-label="Quitar de la programación">
                      <TrashIcon class="w-4 h-4" />
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Cambiar día y personas de una pieza -->
        <div v-if="editPieza" class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center" @click.self="editPieza = null">
          <div class="absolute inset-0 bg-black/40" @click="editPieza = null" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg p-5 space-y-4 max-h-[88vh] overflow-y-auto">
            <div class="flex items-start gap-2">
              <div class="flex-1 min-w-0">
                <h3 class="text-base font-bold text-gray-800">{{ editPieza.pieza.producto }} x{{ editPieza.pieza.cantidad }}</h3>
                <p class="text-xs text-gray-500">{{ editPieza.prog.titulo }}</p>
              </div>
              <button @click="editPieza = null" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <div>
              <p class="text-sm font-semibold text-gray-800 mb-1.5">¿Qué día arranca?</p>
              <div class="flex flex-wrap gap-1.5">
                <button v-for="d in diasPieza" :key="d.fecha" type="button" @click="editPieza.arranca_el = d.fecha"
                  :class="['px-2.5 py-1 rounded-full text-xs font-semibold border',
                    editPieza.arranca_el === d.fecha ? 'bg-indigo-600 text-white border-indigo-600'
                      : d.cerrado ? 'bg-white border-gray-200 text-gray-400' : 'bg-white border-gray-300 text-gray-700']">
                  {{ d.label }}
                </button>
              </div>
              <AvisoDiaCerrado :fecha="editPieza.arranca_el" que="Ese día" @usar="f => editPieza.arranca_el = f" />
              <p v-if="editPieza.arranca_el === hoy" class="text-xs text-indigo-700 mt-1">Hoy: al guardar entra al taller.</p>
            </div>
            <AsignarPorPaso v-if="editPieza.pieza.plan_pasos.length" v-model="editPieza.asignados" :pasos="editPieza.pieza.plan_pasos" :nombre-paso="nombrePaso" />
            <p v-else class="text-xs text-amber-700">No tiene pasos: se le arman desde el tablero cuando arranque.</p>
            <div class="flex gap-3">
              <button @click="editPieza = null" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="guardarPieza" :disabled="trabajando === editPieza.pieza.id"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
                {{ trabajando === editPieza.pieza.id ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>

        <!-- Nombre, notas y fechas de la programación -->
        <div v-if="editProg" class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center" @click.self="editProg = null">
          <div class="absolute inset-0 bg-black/40" @click="editProg = null" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg p-5 space-y-3 max-h-[88vh] overflow-y-auto">
            <div class="flex items-start gap-2">
              <h3 class="flex-1 text-base font-bold text-gray-800">Programación</h3>
              <button @click="editProg = null" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <div>
              <label class="block text-xs font-medium text-gray-500 mb-1">Nombre (opcional)</label>
              <input v-model="editProg.nombre" maxlength="120" placeholder="Si no, se llama por sus fechas"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">Desde</label>
                <input v-model="editProg.desde" type="date"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div>
                <label class="block text-xs font-medium text-gray-500 mb-1">Hasta</label>
                <input v-model="editProg.hasta" type="date" :min="editProg.desde"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>
            <p v-if="corre" class="text-xs text-indigo-700 bg-indigo-50 rounded-lg px-2.5 py-1.5">
              Lo que todavía espera se corre {{ Math.abs(corre) }} día{{ Math.abs(corre) === 1 ? '' : 's' }} {{ corre > 0 ? 'después' : 'antes' }}. Lo que ya arrancó no se mueve.
            </p>
            <div>
              <label class="block text-xs font-medium text-gray-500 mb-1">Notas para el taller</label>
              <textarea v-model="editProg.notas" rows="3" maxlength="1000"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm resize-none focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div class="flex gap-3">
              <button @click="editProg = null" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button @click="guardarProg" :disabled="trabajando === editProg.id"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
                {{ trabajando === editProg.id ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </Transition>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
