<script setup>
import { coincide } from '@/utils/nombresBuscador'
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
import Buscador from '@/components/common/Buscador.vue'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, onMounted, watch } from 'vue'
import { useToast } from '@/composables/useToast'
import InputPesos from '@/components/common/InputPesos.vue'
import CostoEmpleadorDetalle from '@/components/nomina/CostoEmpleadorDetalle.vue'
import CostoEmpleadorConfig from '@/components/nomina/CostoEmpleadorConfig.vue'
import PrestacionesPanel from '@/components/nomina/PrestacionesPanel.vue'
import TiposHoraExtraConfig from '@/components/nomina/TiposHoraExtraConfig.vue'
import TrabajoTallerPanel from '@/components/nomina/TrabajoTallerPanel.vue'
import { getEmpleados, actualizarEmpleado, eliminarEmpleado, asignarEnLote } from '@/api/empleados'
import { confirmar } from '@/composables/useConfirmar'
import CertificadoLaboral from '@/components/nomina/CertificadoLaboral.vue'
import { compartirOBajarPdf } from '@/utils/compartirPdf'
import { pdfDesprendible } from '@/api/nomina'
import { getPrestamos, crearPrestamo, editarPrestamo, borrarPrestamo, abonarPrestamo, quitarAbonoPrestamo, getAdelantos, darAdelanto, quitarAdelanto } from '@/api/nomina'
import {
  getSueldos, crearSueldo, actualizarSueldo, eliminarSueldo,
  getPagosPendientes, pagar, pagarLote, getHistorialPagos, deshacerPago,
  crearAusencia, crearIncapacidad, getAusencias, eliminarAusencia,
  getAjustes, crearAjuste, eliminarAjuste,
  getProducciones, crearProduccion, eliminarProduccion,
  getHorasExtra, crearHoraExtra, editarHoraExtra, eliminarHoraExtra, getTiposHoraExtra,
  getBonificaciones, actualizarBonificacion, eliminarBonificacion,
  guardarCuadroBono,
} from '@/api/nomina'
import {
  BanknotesIcon, PlusIcon, PencilSquareIcon, TrashIcon, XMarkIcon,
  UsersIcon, CheckCircleIcon, TagIcon, CalendarIcon, MagnifyingGlassIcon,
  ChevronDownIcon, ChevronUpIcon, ClockIcon, ArrowUturnLeftIcon,
  TrophyIcon, WrenchScrewdriverIcon, Cog6ToothIcon, ChevronRightIcon, CreditCardIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'

const toast  = useToast()

const tab = ref('pagos')

// Ajustes de nómina (horas extra, aportes y prestaciones) en una hoja que se
// abre desde el encabezado. Antes estaban al final de la lista de sueldos.
const mostrarAjustesNomina = ref(false)
function abrirAjustesNomina() {
  mostrarAjustesNomina.value = true
}
function irAPrestaciones() {
  mostrarAjustesNomina.value = false
  tab.value = 'prestaciones'
}

function formatoPesos(n) {
  return '$' + Math.round(n ?? 0).toLocaleString('es-CO')
}
function formatoFecha(fecha) {
  if (!fecha) return ''
  return new Date(fecha + 'T00:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'long', year: 'numeric' })
}
function formatoFechaCorta(fecha) {
  if (!fecha) return ''
  return new Date(fecha + 'T00:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })
}
function formatoFechaHora(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString('es-CO', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' })
}
function hoyISO() {
  // Fecha local, no toISOString(): en Colombia (UTC-5) el UTC ya va en el
  // día siguiente desde las 7 de la noche.
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

const PERIODICIDADES = [
  { value: 'diario', label: 'Diario' },
  { value: 'semanal', label: 'Semanal' },
  { value: 'quincenal', label: 'Quincenal' },
  { value: '20_dias', label: 'Cada 20 días' },
  { value: 'mensual', label: 'Mensual' },
]

// ── Pagos pendientes ──────────────────────────────────────────────────────
const pendientes     = ref([])
const totalGeneral   = ref(0)
const sinSueldo      = ref(0)
// Lo que además pone la empresa por esos ciclos (aportes y prestaciones).
const costoEmpleadorTotal = ref(0)
const cargandoPagos  = ref(true)
const pagandoClave   = ref(null)
const pagandoTodos   = ref(false)
// "Pagar todos" va en tandas de 5 (ver pagarTodos); esto pinta "5 de 20".
const PAGOS_POR_TANDA = 5
const progresoPago   = ref(null)
const pagoAbierto    = ref(null)

const clave = (p) => `${p.usuario_id}|${p.fecha_inicio}`

async function cargarPendientes() {
  cargandoPagos.value = true
  try {
    const { data } = await getPagosPendientes()
    pendientes.value   = data.pendientes
    totalGeneral.value = data.total_general
    sinSueldo.value    = data.sin_sueldo
    costoEmpleadorTotal.value = data.costo_empleador_total ?? 0
  } catch {
    toast.error('No se pudo cargar lo que hay por pagar')
  } finally {
    cargandoPagos.value = false
  }
}
onMounted(cargarPendientes)

// Se agrupa por frecuencia para que la quincena no se mezcle con la semana.
const gruposPagos = computed(() => {
  const grupos = new Map()
  for (const p of pendientes.value) {
    if (!grupos.has(p.periodicidad_label)) grupos.set(p.periodicidad_label, [])
    grupos.get(p.periodicidad_label).push(p)
  }
  return [...grupos.entries()].map(([label, items]) => ({
    label,
    items,
    personas: agruparPorPersona(items),
    total: items.reduce((s, i) => s + entregar(i), 0),
  }))
})

// Si a alguien se le acumularon varios ciclos sin pagar, van juntos en una
// sola tarjeta con el total de todo lo que se le debe y un botón para
// pagárselo de una. Del más viejo al más nuevo.
// Lo que se le entrega al pagar: el total del ciclo menos lo que ya se le
// adelantó (NominaAdelanto). El total sigue siendo lo que costó el ciclo.
function entregar(p) {
  return p.a_entregar ?? p.total
}

function agruparPorPersona(items) {
  const personas = new Map()
  for (const p of items) {
    if (!personas.has(p.usuario_id)) personas.set(p.usuario_id, [])
    personas.get(p.usuario_id).push(p)
  }
  return [...personas.values()].map(ciclos => {
    ciclos.sort((a, b) => a.fecha_inicio.localeCompare(b.fecha_inicio))
    return {
      usuario_id: ciclos[0].usuario_id,
      nombre: ciclos[0].empleado_nombre,
      cargo: ciclos[0].empleado_cargo,
      ciclos,
      total: ciclos.reduce((s, c) => s + entregar(c), 0),
    }
  })
}

// Con ciclos acumulados, solo se paga suelto el más viejo: los pendientes
// arrancan después del último pago, así que pagar uno más nuevo escondía
// para siempre los anteriores que seguían sin pagar.
function bloqueadoPorUnoViejo(persona, p) {
  return persona.ciclos.length > 1 && clave(persona.ciclos[0]) !== clave(p)
}

const personaAbierta = ref(null)
const pagandoPersona = ref(null)

async function pagarPersona(persona) {
  const n = persona.ciclos.length
  if (!await confirmar(`¿Marcar como pagados los ${n} ciclos de ${persona.nombre}, por ${formatoPesos(persona.total)}?`, { boton: 'Marcar pagados', tono: 'aviso' })) return
  pagandoPersona.value = persona.usuario_id
  try {
    await pagarFilas(persona.ciclos)
  } finally {
    pagandoPersona.value = null
  }
}

async function pagarUno(p) {
  pagandoClave.value = clave(p)
  try {
    await pagar(p.usuario_id, p.fecha_inicio)
    toast.success(`${p.empleado_nombre}: ${formatoPesos(entregar(p))} pagado`)
    empleadosCargados = false
    await cargarPendientes()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar el pago')
  } finally {
    pagandoClave.value = null
  }
}

async function pagarTodos() {
  const n = pendientes.value.length
  if (!await confirmar(`¿Marcar como pagados los ${n} pagos pendientes, por ${formatoPesos(totalGeneral.value)}?`, { boton: 'Marcar pagados', tono: 'aviso' })) return
  pagandoTodos.value = true
  try {
    // Del más viejo al más nuevo, por lo mismo que bloqueadoPorUnoViejo.
    await pagarFilas([...pendientes.value].sort((a, b) => a.fecha_inicio.localeCompare(b.fecha_inicio)))
  } finally {
    pagandoTodos.value = false
  }
}

/**
 * Paga esos ciclos en tandas y al final recarga la lista, salga bien o mal.
 * Se manda la lista exacta que está en pantalla: nunca se cobra algo que
 * el usuario no llegó a ver.
 */
async function pagarFilas(ciclos) {
  const filas = ciclos.map(p => ({ usuario_id: p.usuario_id, fecha_inicio: p.fecha_inicio }))
  let pagados = 0
  let total = 0
  const omitidos = []
  try {
    // De a pocos: todo en una sola petición pasaba de los 100 s con muchos
    // trabajadores y Render la cortaba (502). Los pagos quedaban hechos,
    // pero la pantalla se quedaba cargando sin avisar ni recargar.
    for (let i = 0; i < filas.length; i += PAGOS_POR_TANDA) {
      progresoPago.value = { hechos: i, de: filas.length }
      const { data } = await pagarLote(filas.slice(i, i + PAGOS_POR_TANDA))
      pagados += data.pagados.length
      total += data.a_entregar ?? data.total
      omitidos.push(...(data.omitidos ?? []))
    }
    if (omitidos.length) {
      toast.error(`${pagados} pagados, ${omitidos.length} omitidos (${omitidos[0].motivo})`)
    } else {
      toast.success(`${pagados} pagos registrados por ${formatoPesos(total)}`)
    }
  } catch (e) {
    // Una tanda que se cortó pudo haber quedado pagada en el servidor: se
    // recarga la lista para que se vea qué quedó, en vez de suponer.
    const hechos = pagados ? `${pagados} quedaron pagados. ` : ''
    toast.error(e.response?.data?.message
      || `${hechos}Se cortó la conexión: revisa la lista, lo que ya no aparece quedó pagado.`)
  } finally {
    progresoPago.value = null
    empleadosCargados = false
    await cargarPendientes()
  }
}

// ── Historial de pagos ────────────────────────────────────────────────────
const mostrarHistorial   = ref(false)
const historial          = ref([])
const cargandoHistorial2 = ref(false)

async function abrirHistorial() {
  mostrarHistorial.value = true
  cargandoHistorial2.value = true
  try {
    const { data } = await getHistorialPagos({ limite: 100 })
    historial.value = data
  } catch {
    toast.error('No se pudo cargar el historial')
  } finally {
    cargandoHistorial2.value = false
  }
}

// Desprendible (colilla) del pago en PDF: se comparte por WhatsApp o se descarga.
const bajandoDesprendible = ref(null)
async function desprendible(p) {
  bajandoDesprendible.value = p.id
  try {
    const { data } = await pdfDesprendible(p.id)
    await compartirOBajarPdf(data, `Desprendible ${p.empleado_nombre} ${p.nombre}.pdf`)
  } catch {
    toast.error('No se pudo hacer el desprendible')
  } finally {
    bajandoDesprendible.value = null
  }
}

async function deshacer(p) {
  if (!await confirmar(`¿Deshacer el pago de ${p.empleado_nombre} (${p.nombre}) por ${formatoPesos(p.total)}?\n\nEl ciclo vuelve a quedar pendiente con sus faltas.`, { boton: 'Deshacer pago', tono: 'aviso' })) return
  try {
    await deshacerPago(p.id)
    toast.success('Pago deshecho')
    empleadosCargados = false
    await Promise.all([abrirHistorial(), cargarPendientes()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo deshacer')
  }
}

// ── Sueldos (catálogo con nombre) ─────────────────────────────────────────
const sueldos           = ref([])
const cargandoSueldos   = ref(true)
const mostrarFormSueldo = ref(false)
const editandoSueldo    = ref(null)
// Auxilio de transporte nacional 2026, AL MES: es como lo publica el decreto
// y como se piensa ("249.095 al mes, 124.548 la quincena"). El sistema lo
// prorratea por los días del ciclo (× días / 30).
const AUXILIO_MES_DEFECTO = 249095
const DIAS_MES = 30
/** Un valor mensual llevado a los días de una frecuencia: × días / 30. */
function prorratearMes(valorMes, frecuencia) {
  return Math.round((Number(valorMes) || 0) * (DIAS_POR_FRECUENCIA[frecuencia] ?? 30) / DIAS_MES)
}
const formSueldo        = ref({ nombre: '', valor: 0, unidad: 'dia', horas_dia: 8, valor_auxilio_mes: AUXILIO_MES_DEFECTO, valor_seguridad_social_mes: 0 })
const guardandoSueldo   = ref(false)

async function cargarSueldos() {
  cargandoSueldos.value = true
  try {
    const { data } = await getSueldos(true)
    sueldos.value = data
  } catch {
    toast.error('No se pudo cargar la lista de sueldos')
  } finally {
    cargandoSueldos.value = false
  }
}

function abrirNuevoSueldo() {
  editandoSueldo.value = null
  formSueldo.value = { nombre: '', valor: 0, unidad: 'dia', horas_dia: 8, valor_auxilio_mes: AUXILIO_MES_DEFECTO, valor_seguridad_social_mes: 0 }
  mostrarFormSueldo.value = true
}

function abrirEditarSueldo(s) {
  editandoSueldo.value = s.id
  formSueldo.value = {
    nombre: s.nombre,
    valor: Number(s.valor) || 0,
    unidad: s.unidad || 'dia',
    horas_dia: Number(s.horas_dia) || 8,
    valor_auxilio_mes: Number(s.valor_auxilio_mes) || 0,
    valor_seguridad_social_mes: Number(s.valor_seguridad_social_mes) || 0,
  }
  mostrarFormSueldo.value = true
}

async function guardarSueldo() {
  if (!formSueldo.value.nombre.trim()) {
    toast.error('Ponle un nombre al sueldo')
    return
  }
  guardandoSueldo.value = true
  try {
    const payload = {
      nombre: formSueldo.value.nombre.trim(),
      valor: formSueldo.value.valor,
      unidad: formSueldo.value.unidad,
      horas_dia: formSueldo.value.horas_dia,
      valor_auxilio_mes: Number(formSueldo.value.valor_auxilio_mes) || 0,
      valor_seguridad_social_mes: Number(formSueldo.value.valor_seguridad_social_mes) || 0,
    }
    if (editandoSueldo.value) {
      await actualizarSueldo(editandoSueldo.value, payload)
      toast.success('Sueldo actualizado')
    } else {
      await crearSueldo(payload)
      toast.success('Sueldo creado')
    }
    mostrarFormSueldo.value = false
    empleadosCargados = false
    await cargarSueldos()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardandoSueldo.value = false
  }
}

async function borrarSueldo(s) {
  if (!await confirmar(`¿Eliminar el sueldo "${s.nombre}"? Si algún trabajador lo tiene asignado, se desactiva en vez de borrarse.`, { boton: 'Eliminar', tono: 'peligro' })) return
  try {
    const { data } = await eliminarSueldo(s.id)
    toast.success(data?.message ?? 'Sueldo eliminado')
    await cargarSueldos()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo eliminar')
  }
}

async function reactivarSueldo(s) {
  try {
    await actualizarSueldo(s.id, { activo: true })
    toast.success('Sueldo reactivado')
    await cargarSueldos()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo reactivar')
  }
}

const sueldosActivos   = computed(() => sueldos.value.filter(s => s.activo))
const sueldosInactivos = computed(() => sueldos.value.filter(s => !s.activo))

// Vista previa de lo que da un sueldo en cada frecuencia. Son los mismos
// días que usa el backend para liquidar (CicloNomina::diasPagados).
const DIAS_POR_FRECUENCIA = { diario: 1, semanal: 7, quincenal: 15, '20_dias': 20, mensual: 30 }
function valorDiaEquivalente(valor, unidad, horasDia) {
  return unidad === 'hora' ? (Number(valor) || 0) * (Number(horasDia) || 0) : (Number(valor) || 0)
}
function porFrecuencia(valorDia, frecuencia) {
  return (Number(valorDia) || 0) * (DIAS_POR_FRECUENCIA[frecuencia] ?? 15)
}

/**
 * Texto "X día · Y semana · Z quincena · W mes" para la vista previa de un
 * sueldo. El día va primero y con su nombre propio -- antes, en un sueldo
 * por hora, quedaba al final de la frase como "jornada completa", después de
 * semana/quincena/mes. Leído de corrido eso hacía parecer que el primer
 * número era el del día (cuando era el de la semana), y comparado a mano
 * contra una calculadora no cuadraba con nada: no había ningún cálculo mal,
 * el que se estaba comparando era el número equivocado.
 *
 * Por día no hace falta repetirlo: ya es el valor que se escribió arriba.
 */
function resumenFrecuencias(valor, unidad, horasDia) {
  const dia = valorDiaEquivalente(valor, unidad, horasDia)
  const partes = unidad === 'hora' ? [['día', dia]] : []
  partes.push(
    ['semana', porFrecuencia(dia, 'semanal')],
    ['quincena', porFrecuencia(dia, 'quincenal')],
    ['mes', porFrecuencia(dia, 'mensual')],
  )
  return partes.map(([label, monto]) => `${formatoPesos(monto)} ${label}`).join(' · ')
}

// ── Bonificaciones por producción ─────────────────────────────────────────
const bonificaciones       = ref([])
const cargandoBonos        = ref(true)
const mostrarFormBono      = ref(false)
const editandoBono         = ref(null)
// Sobre qué ventana se mide el tope. 'ciclo' sigue el ciclo de pago de cada
// trabajador; el resto son ventanas fijas iguales para todos.
const PERIODOS_BONO = [
  { value: 'ciclo', label: 'Por ciclo de pago' },
  { value: 'diario', label: 'Diario' },
  { value: 'semanal', label: 'Semanal' },
  { value: 'quincenal', label: 'Quincenal' },
  { value: '20_dias', label: 'Cada 20 días' },
  { value: 'mensual', label: 'Mensual' },
]
const formBono             = ref({ nombre: '', periodo: 'mensual', filas: [], abiertoArriba: true })
const guardandoBono        = ref(false)
const bonoAbierto          = ref(null)

async function cargarBonificaciones() {
  cargandoBonos.value = true
  try {
    const { data } = await getBonificaciones(true)
    bonificaciones.value = data
  } catch {
    toast.error('No se pudieron cargar las bonificaciones')
  } finally {
    cargandoBonos.value = false
  }
}

const bonosActivos   = computed(() => bonificaciones.value.filter(b => b.activo))
const bonosInactivos = computed(() => bonificaciones.value.filter(b => !b.activo))

// ── El cuadro del bono ──────────────────────────────────────────────────────
// El bono se piensa como el cuadro de Excel de la fábrica: "de 900.000 a
// 950.000 paga 50.000, de 951.000 a 1.000.000 paga 75.000..." El que no
// llega al primer escalón no cobra. Antes había que crear el bono con un
// "tope" suelto y después agregar los escalones de a uno; ahora se arma y se
// ve entero, y se guarda de una vez.

/** Lo que pide el generador para armar el cuadro solo. */
const generador = ref({ inicio: 900000, paso: 50000, primero: 50000, sube: 25000, escalones: 11 })

function filaVacia() {
  return { desde: '', hasta: '', monto: '' }
}

function abrirNuevoBono() {
  editandoBono.value = null
  formBono.value = { nombre: '', periodo: 'mensual', filas: [], abiertoArriba: true }
  generador.value = { inicio: 900000, paso: 50000, primero: 50000, sube: 25000, escalones: 11 }
  simulaProduccion.value = ''
  mostrarFormBono.value = true
}

function abrirEditarBono(b) {
  editandoBono.value = b.id
  const activas = b.metas.filter(m => m.activo).sort((x, y) => x.desde - y.desde)
  const ultimaAbierta = activas.length > 0 && activas[activas.length - 1].hasta === null
  formBono.value = {
    nombre: b.nombre,
    periodo: b.periodo || 'ciclo',
    filas: activas.map(m => ({ desde: m.desde, hasta: m.hasta ?? '', monto: m.monto })),
    abiertoArriba: ultimaAbierta,
  }
  simulaProduccion.value = ''
  mostrarFormBono.value = true
}

/**
 * Arma los escalones con los datos del generador. Igual que el cuadro:
 * el primero va de 900.000 a 950.000 y cada uno siguiente empieza un peso
 * después de donde terminó el anterior.
 */
function armarCuadro() {
  const g = generador.value
  const inicio = Number(g.inicio) || 0
  const paso = Number(g.paso) || 0
  const n = Math.min(Math.max(Number(g.escalones) || 0, 1), 60)
  if (paso <= 0) { toast.error('Escribe de cuánto es cada escalón'); return }
  formBono.value.filas = Array.from({ length: n }, (_, i) => ({
    desde: i === 0 ? inicio : inicio + i * paso + 1,
    hasta: inicio + (i + 1) * paso,
    monto: (Number(g.primero) || 0) + i * (Number(g.sube) || 0),
  }))
}

function agregarFila() {
  const filas = formBono.value.filas
  const ult = filas[filas.length - 1]
  if (!ult) { filas.push(filaVacia()); return }
  const ancho = Number(ult.hasta) - Number(ult.desde) + 1
  filas.push({
    desde: Number(ult.hasta) + 1 || '',
    hasta: ancho > 1 ? Number(ult.hasta) + ancho : '',
    monto: '',
  })
}

function quitarFila(i) {
  formBono.value.filas.splice(i, 1)
}

/** Las filas como las va a guardar el servidor: ordenadas, y la última abierta si se pidió. */
const escalonesBono = computed(() => {
  const filas = formBono.value.filas
    .map(f => ({ desde: Number(f.desde), hasta: f.hasta === '' || f.hasta === null ? null : Number(f.hasta), monto: Number(f.monto) || 0 }))
    .filter(f => !Number.isNaN(f.desde) && f.desde !== null)
    .sort((a, b) => a.desde - b.desde)
  if (formBono.value.abiertoArriba && filas.length) filas[filas.length - 1] = { ...filas[filas.length - 1], hasta: null }
  return filas
})

/**
 * Lo que está mal en el cuadro, en palabras. Un hueco entre dos escalones
 * es plata que se queda sin pagar sin que nadie lo note: quien caiga ahí
 * pasó el tope y no cobra nada.
 */
const problemasCuadro = computed(() => {
  const p = []
  const e = escalonesBono.value
  if (!e.length) return ['Arma el cuadro: al menos un escalón.']
  e.forEach((f, i) => {
    const n = i + 1
    if (f.hasta !== null && f.hasta < f.desde) p.push(`Escalón ${n}: el "hasta" es menor que el "desde".`)
    if (!f.monto) p.push(`Escalón ${n}: falta cuánto paga.`)
    if (f.hasta === null && i < e.length - 1) p.push(`Escalón ${n}: le falta el "hasta".`)
    const sig = e[i + 1]
    if (sig && f.hasta !== null) {
      if (sig.desde <= f.hasta) p.push(`Los escalones ${n} y ${n + 1} se pisan.`)
      else if (sig.desde > f.hasta + 1) p.push(`Hay un hueco entre ${formatoPesos(f.hasta)} y ${formatoPesos(sig.desde)}: quien caiga ahí no cobra.`)
    }
  })
  return p
})

/** La calculadora: "si produce tanto, cobra tanto". */
const simulaProduccion = ref('')
function bonoPara(escalones, produccion) {
  const v = Number(produccion) || 0
  if (!escalones.length || v < escalones[0].desde) return { monto: 0, escalon: null }
  const i = escalones.findIndex(f => v >= f.desde && (f.hasta === null || v <= f.hasta))
  return i < 0 ? { monto: 0, escalon: null } : { monto: escalones[i].monto, escalon: i + 1 }
}
const resultadoSimulado = computed(() => bonoPara(escalonesBono.value, simulaProduccion.value))

/** Lo mismo para la tarjeta de un bono ya guardado. */
const simulaEnTarjeta = ref({})
function escalonesDe(b) {
  return b.metas.filter(m => m.activo).map(m => ({ desde: m.desde, hasta: m.hasta, monto: m.monto })).sort((x, y) => x.desde - y.desde)
}

async function guardarBono() {
  if (!formBono.value.nombre.trim()) {
    toast.error('Ponle un nombre al bono')
    return
  }
  if (problemasCuadro.value.length) {
    toast.error(problemasCuadro.value[0])
    return
  }
  guardandoBono.value = true
  try {
    const { data } = await guardarCuadroBono(editandoBono.value, {
      nombre: formBono.value.nombre.trim(),
      periodo: formBono.value.periodo,
      metas: escalonesBono.value,
    })
    bonoAbierto.value = data.id
    toast.success(editandoBono.value ? 'Bono actualizado' : 'Bono creado. Ahora asígnaselo a los trabajadores en "Trabajadores".')
    mostrarFormBono.value = false
    empleadosCargados = false
    await Promise.all([cargarBonificaciones(), cargarPendientes()])
  } catch (e) {
    toast.error(e.response?.data?.message
      || Object.values(e.response?.data?.errors ?? {}).flat()[0]
      || 'No se pudo guardar')
  } finally {
    guardandoBono.value = false
  }
}

async function borrarBono(b) {
  if (!await confirmar(`¿Eliminar "${b.nombre}"? Si algún trabajador la tiene asignada, se desactiva en vez de borrarse.`, { boton: 'Eliminar', tono: 'peligro' })) return
  try {
    const { data } = await eliminarBonificacion(b.id)
    toast.success(data?.message ?? 'Bonificación eliminada')
    empleadosCargados = false
    await Promise.all([cargarBonificaciones(), cargarPendientes()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo eliminar')
  }
}

async function reactivarBono(b) {
  try {
    await actualizarBonificacion(b.id, { activo: true })
    toast.success('Bonificación reactivada')
    await cargarBonificaciones()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo reactivar')
  }
}

function abrirBono(b) {
  bonoAbierto.value = bonoAbierto.value === b.id ? null : b.id
}

// ── Trabajadores ──────────────────────────────────────────────────────────
const empleados           = ref([])
const cargandoEmpleados   = ref(true)
const mostrarFormEmpleado = ref(false)
const editandoEmpleado    = ref(null)
const SIN_BONO = ''
const formEmpleado        = ref({
  nombre: '', cedula: '', cargo: '', nomina_sueldo_id: '',
  nomina_bonificacion_id: SIN_BONO, periodicidad: 'quincenal',
  // Si le toca auxilio de transporte y si aporta seguridad social. Los
  // valores están en el sueldo; aquí solo si le aplican a esta persona.
  nomina_auxilio: true, nomina_seguridad_social: true,
  // Lo que paga la empresa por detrás, concepto por concepto: 'empresa' (lo
  // que diga Sueldos), 'si' (con su porcentaje, si es distinto) o 'no'.
  conceptos_empleador: [],
  // Para prestaciones y liquidación.
  nomina_tipo_contrato: 'indefinido', nomina_fondo_cesantias: '',
  // Ficha completa: afiliaciones y cuenta de pago (desprendible, certificado, PILA).
  nomina_fin_contrato: '', nomina_eps: '', nomina_fondo_pension: '', nomina_caja_compensacion: '', nomina_arl: '', nomina_banco: '', nomina_tipo_cuenta: '', nomina_cuenta: '',
})

function conceptosParaForm(lista) {
  return (lista ?? []).map(c => ({
    ...c,
    estado: c.excepcion_aplica === null ? 'empresa' : (c.excepcion_aplica ? 'si' : 'no'),
    porcentaje_propio: c.excepcion_porcentaje,
  }))
}

// Lo que se manda: sin excepción → null (vuelve a lo de la empresa).
function conceptosParaGuardar(lista) {
  return lista.map(c => {
    const propio = c.porcentaje_propio === '' || c.porcentaje_propio == null ? null : Number(c.porcentaje_propio)
    if (c.estado === 'empresa') return { concepto_id: c.concepto_id, aplica: null, porcentaje: null }
    if (c.estado === 'no')      return { concepto_id: c.concepto_id, aplica: false, porcentaje: null }
    return { concepto_id: c.concepto_id, aplica: true, porcentaje: propio }
  })
}
const guardandoEmpleado   = ref(false)

async function cargarEmpleados() {
  cargandoEmpleados.value = true
  try {
    const { data } = await getEmpleados(true)
    empleados.value = data
  } catch {
    toast.error('No se pudo cargar la lista de trabajadores')
  } finally {
    cargandoEmpleados.value = false
  }
}

let empleadosCargados = false
let sueldosCargados   = false
let bonosCargados     = false
watch(tab, (t) => {
  if (t === 'trabajadores' && !empleadosCargados) {
    empleadosCargados = true
    cargarEmpleados()
  }
  if ((t === 'sueldos' || t === 'trabajadores') && !sueldosCargados) {
    sueldosCargados = true
    cargarSueldos()
  }
  // El modal de trabajador necesita la lista para el select de bonificación.
  if ((t === 'bonos' || t === 'trabajadores') && !bonosCargados) {
    bonosCargados = true
    cargarBonificaciones()
  }
})

function abrirEditarEmpleado(e) {
  // Sin sueldos cargados no hay nada que asignarle.
  if (!cargandoSueldos.value && !sueldosActivos.value.length) {
    toast.error('Primero crea un sueldo en la pestaña Sueldos')
    tab.value = 'sueldos'
    return
  }
  editandoEmpleado.value = e.id
  formEmpleado.value = {
    nombre: e.nombre,
    cedula: e.cedula ?? '',
    cargo: e.cargo ?? '',
    nomina_sueldo_id: e.nomina_sueldo_id ?? '',
    nomina_bonificacion_id: e.nomina_bonificacion_id ?? SIN_BONO,
    periodicidad: e.periodicidad || 'quincenal',
    nomina_auxilio: e.nomina_auxilio !== false,
    nomina_seguridad_social: e.nomina_seguridad_social !== false,
    conceptos_empleador: conceptosParaForm(e.conceptos_empleador),
    nomina_tipo_contrato: e.nomina_tipo_contrato ?? 'indefinido',
    nomina_fondo_cesantias: e.nomina_fondo_cesantias ?? '',
    nomina_fin_contrato: e.nomina_fin_contrato ?? '',
    nomina_eps: e.nomina_eps ?? '',
    nomina_fondo_pension: e.nomina_fondo_pension ?? '',
    nomina_caja_compensacion: e.nomina_caja_compensacion ?? '',
    nomina_arl: e.nomina_arl ?? '',
    nomina_banco: e.nomina_banco ?? '',
    nomina_tipo_cuenta: e.nomina_tipo_cuenta ?? '',
    nomina_cuenta: e.nomina_cuenta ?? '',
  }
  mostrarFormEmpleado.value = true
}

// Desde acá NO se crea gente ni se le cambia el nombre, la cédula o el
// cargo: eso vive en Trabajadores, que es el único sitio donde una persona
// existe. Acá solo se asigna lo de nómina.
async function guardarEmpleado() {
  if (!formEmpleado.value.nomina_sueldo_id) {
    toast.error('Elige el sueldo de este trabajador')
    return
  }
  guardandoEmpleado.value = true
  try {
    await actualizarEmpleado(editandoEmpleado.value, {
      nomina_sueldo_id: formEmpleado.value.nomina_sueldo_id,
      // Vacío = no aplica para bonificación.
      nomina_bonificacion_id: formEmpleado.value.nomina_bonificacion_id || null,
      periodicidad: formEmpleado.value.periodicidad,
      nomina_auxilio: !!formEmpleado.value.nomina_auxilio,
      nomina_seguridad_social: !!formEmpleado.value.nomina_seguridad_social,
      conceptos_empleador: conceptosParaGuardar(formEmpleado.value.conceptos_empleador),
      nomina_tipo_contrato: formEmpleado.value.nomina_tipo_contrato || null,
      nomina_fondo_cesantias: formEmpleado.value.nomina_fondo_cesantias || null,
      nomina_fin_contrato: formEmpleado.value.nomina_fin_contrato || null,
      nomina_eps: formEmpleado.value.nomina_eps || null,
      nomina_fondo_pension: formEmpleado.value.nomina_fondo_pension || null,
      nomina_caja_compensacion: formEmpleado.value.nomina_caja_compensacion || null,
      nomina_arl: formEmpleado.value.nomina_arl || null,
      nomina_banco: formEmpleado.value.nomina_banco || null,
      nomina_tipo_cuenta: formEmpleado.value.nomina_tipo_cuenta || null,
      nomina_cuenta: formEmpleado.value.nomina_cuenta || null,
    })
    toast.success('Trabajador actualizado')
    mostrarFormEmpleado.value = false
    await Promise.all([cargarEmpleados(), cargarPendientes()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardandoEmpleado.value = false
  }
}

// No borra a la persona —eso es en Trabajadores—: le quita el sueldo, con
// lo cual deja de aparecer para cobrar pero sigue existiendo.
async function borrarEmpleado(e) {
  if (!await confirmar(`¿Sacar a "${e.nombre}" de nómina?\n\nSe le quita el sueldo y deja de aparecer para cobrar. La persona y su historial de pagos se conservan; para borrarla del todo hay que ir a Trabajadores.`, { boton: 'Sacar de nómina', tono: 'peligro' })) return
  try {
    const { data } = await eliminarEmpleado(e.id)
    toast.success(data?.message ?? 'Trabajador eliminado')
    await Promise.all([cargarEmpleados(), cargarPendientes()])
  } catch (err) {
    toast.error(err.response?.data?.message || 'No se pudo eliminar')
  }
}

// Reactivar a una persona es de Trabajadores, no de Nómina: acá solo se
// muestra quién está inactivo para que se sepa por qué no aparece.

const busquedaEmpleado = ref('')
function coincideBusqueda(e) {
  return coincide(busquedaEmpleado.value, e.nombre, e.cargo, e.cedula)
}
const nombresEmpleados = computed(() => empleados.value.map(e => [e.nombre, e.cargo]))

const empleadosActivos   = computed(() => empleados.value.filter(e => e.activo && coincideBusqueda(e)))
const empleadosInactivos = computed(() => empleados.value.filter(e => !e.activo && coincideBusqueda(e)))
const empleadosSinSueldo = computed(() => empleados.value.filter(e => e.activo && !e.nomina_sueldo_id).length)

const sueldoElegido = computed(() =>
  sueldosActivos.value.find(s => s.id === formEmpleado.value.nomina_sueldo_id) ?? null
)

// ── Agregar gente a nómina ────────────────────────────────────────────────
// La lista principal son los que YA están en nómina. Los demás se piden
// aparte: cargar 32 personas de fábrica una por una es lo que hace que nómina
// no arranque nunca, así que se les pone el sueldo a varios de una.
const modalAgregar   = ref(false)
const porAgregar     = ref([])
const cargandoAgregar = ref(false)
const seleccionados  = ref([])
const loteSueldo     = ref('')
const lotePeriodo    = ref('quincenal')
const guardandoLote  = ref(false)
const busquedaAgregar = ref('')

const porAgregarFiltrados = computed(() => porAgregar.value.filter(u => coincide(busquedaAgregar.value, u.nombre)))

async function abrirAgregar() {
  modalAgregar.value = true
  seleccionados.value = []
  busquedaAgregar.value = ''
  cargandoAgregar.value = true
  try {
    const { data } = await getEmpleados(false, { sin_sueldo: 1 })
    porAgregar.value = Array.isArray(data) ? data : []
  } catch { porAgregar.value = [] } finally { cargandoAgregar.value = false }
}

function alternarSeleccion(id) {
  seleccionados.value = seleccionados.value.includes(id)
    ? seleccionados.value.filter(x => x !== id)
    : [...seleccionados.value, id]
}
function seleccionarTodos() {
  const ids = porAgregarFiltrados.value.map(u => u.id)
  seleccionados.value = seleccionados.value.length === ids.length ? [] : ids
}

async function guardarLote() {
  if (!seleccionados.value.length) { toast.error('Elige a quién le vas a poner sueldo.'); return }
  if (!loteSueldo.value) { toast.error('Elige el sueldo.'); return }
  guardandoLote.value = true
  try {
    const { data } = await asignarEnLote({
      usuarios: seleccionados.value,
      nomina_sueldo_id: loteSueldo.value,
      periodicidad: lotePeriodo.value,
    })
    toast.success(data?.message ?? 'Listo')
    modalAgregar.value = false
    await Promise.all([cargarEmpleados(), cargarPendientes()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo asignar')
  } finally { guardandoLote.value = false }
}

// ── Préstamos ─────────────────────────────────────────────────────────────
// "Présteme 200.000 y me los descuenta en dos meses": se registra una vez y el
// sistema descuenta una cuota en cada pago, hasta saldarlo.
const modalPrestamo   = ref(false)
const empPrestamo     = ref(null)
const prestamosDe     = ref([])
const cargandoPrest   = ref(false)
const guardandoPrest  = ref(false)
const formPrestamo    = ref({ monto: '', cuotas: '', motivo: '' })

/** Lo que se le va a descontar en cada pago, para verlo antes de guardar. */
const cuotaCalculada = computed(() => {
  const m = Number(formPrestamo.value.monto) || 0
  const c = Number(formPrestamo.value.cuotas) || 0
  return m > 0 && c > 0 ? Math.ceil(m / c) : 0
})

async function abrirPrestamos(e) {
  empPrestamo.value  = e
  formPrestamo.value = { monto: '', cuotas: '', motivo: '' }
  modalPrestamo.value = true
  cargandoPrest.value = true
  try {
    const { data } = await getPrestamos(e.id, true)
    prestamosDe.value = Array.isArray(data) ? data : []
  } catch { prestamosDe.value = [] } finally { cargandoPrest.value = false }
}

async function guardarPrestamo() {
  const m = Number(formPrestamo.value.monto)
  const c = Number(formPrestamo.value.cuotas)
  if (!(m > 0)) { toast.error('¿Cuánto se le presta?'); return }
  if (!(c > 0)) { toast.error('¿En cuántos pagos se le descuenta?'); return }
  guardandoPrest.value = true
  try {
    await crearPrestamo({
      usuario_id: empPrestamo.value.id, monto: m, cuotas: c,
      motivo: formPrestamo.value.motivo.trim() || null,
    })
    toast.success('Préstamo registrado: se descuenta solo en cada pago.')
    formPrestamo.value = { monto: '', cuotas: '', motivo: '' }
    const { data } = await getPrestamos(empPrestamo.value.id, true)
    prestamosDe.value = Array.isArray(data) ? data : []
    await cargarEmpleados()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar')
  } finally { guardandoPrest.value = false }
}

async function pausarPrestamo(pr) {
  try {
    await editarPrestamo(pr.id, { activo: !pr.activo })
    const { data } = await getPrestamos(empPrestamo.value.id, true)
    prestamosDe.value = Array.isArray(data) ? data : []
    toast.success(pr.activo ? 'Pausado: deja de descontarse.' : 'Reactivado.')
  } catch (e) { toast.error(e.response?.data?.message || 'No se pudo cambiar') }
}

async function quitarPrestamo(pr) {
  if (!await confirmar(`¿Borrar el préstamo de ${formatoPesos(pr.monto)}?`, { boton: 'Borrar préstamo', tono: 'peligro' })) return
  try {
    await borrarPrestamo(pr.id)
    const { data } = await getPrestamos(empPrestamo.value.id, true)
    prestamosDe.value = Array.isArray(data) ? data : []
    toast.success('Préstamo eliminado')
    await cargarEmpleados()
  } catch (e) { toast.error(e.response?.data?.message || 'No se pudo borrar') }
}

// "El 10 llega y paga todo": un abono por fuera de la nómina. Baja el saldo y
// el próximo pago descuenta solo lo que falte (nada si pagó todo).
const abonandoId    = ref(null)
const formAbono     = ref({ monto: '', nota: '' })
const guardandoAbono = ref(false)

function abrirAbono(pr) {
  abonandoId.value = abonandoId.value === pr.id ? null : pr.id
  formAbono.value  = { monto: pr.saldo, nota: '' }
}

async function guardarAbono(pr) {
  const m = Number(formAbono.value.monto)
  if (!(m > 0)) { toast.error('¿Cuánto pagó?'); return }
  if (m > pr.saldo) { toast.error(`Solo debe ${formatoPesos(pr.saldo)}`); return }
  guardandoAbono.value = true
  try {
    await abonarPrestamo(pr.id, { monto: m, nota: formAbono.value.nota.trim() || null })
    toast.success(m >= pr.saldo
      ? 'Préstamo saldado: ya no se le descuenta nada.'
      : `Abono registrado: quedan ${formatoPesos(pr.saldo - m)}.`)
    abonandoId.value = null
    const { data } = await getPrestamos(empPrestamo.value.id, true)
    prestamosDe.value = Array.isArray(data) ? data : []
    await cargarEmpleados()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar el abono')
  } finally { guardandoAbono.value = false }
}

async function quitarAbono(pr, ab) {
  if (!await confirmar(`¿Deshacer el abono de ${formatoPesos(ab.monto)}? Vuelve a deberlo.`, { boton: 'Deshacer abono', tono: 'aviso' })) return
  try {
    await quitarAbonoPrestamo(pr.id, ab.id)
    const { data } = await getPrestamos(empPrestamo.value.id, true)
    prestamosDe.value = Array.isArray(data) ? data : []
    toast.success('Abono deshecho')
    await cargarEmpleados()
  } catch (e) { toast.error(e.response?.data?.message || 'No se pudo deshacer') }
}

// ── Adelantos de sueldo ─────────────────────────────────────────────────────
// "Le pago la quincena (o una parte) antes": se entrega hoy y el pago del
// ciclo lo descuenta solo. No se puede adelantar más de lo que va a ganar.
const modalAdelanto     = ref(false)
const empAdelanto       = ref(null)
const resumenAdelanto   = ref(null)
const cargandoAdelanto  = ref(false)
const guardandoAdelanto = ref(false)
const formAdelanto      = ref({ monto: '', nota: '' })

async function abrirAdelanto(e) {
  empAdelanto.value = e
  resumenAdelanto.value = null
  formAdelanto.value = { monto: '', nota: '' }
  modalAdelanto.value = true
  cargandoAdelanto.value = true
  try {
    const { data } = await getAdelantos(e.id)
    resumenAdelanto.value = data
  } catch (err) {
    toast.error(err.response?.data?.message || 'No se pudo cargar')
    modalAdelanto.value = false
  } finally { cargandoAdelanto.value = false }
}

async function guardarAdelanto() {
  const r = resumenAdelanto.value
  const m = Number(formAdelanto.value.monto)
  if (!(m > 0)) { toast.error('¿Cuánto se le adelanta?'); return }
  if (m > r.disponible) { toast.error(`Solo se le puede adelantar hasta ${formatoPesos(r.disponible)}`); return }
  guardandoAdelanto.value = true
  try {
    const { data } = await darAdelanto({
      usuario_id: empAdelanto.value.id, monto: m, nota: formAdelanto.value.nota.trim() || null,
    })
    resumenAdelanto.value = data
    formAdelanto.value = { monto: '', nota: '' }
    toast.success(`Adelanto de ${formatoPesos(m)} registrado: se descuenta solo al pagar.`)
    empleadosCargados = false
    cargarPendientes()
  } catch (err) {
    toast.error(err.response?.data?.message || 'No se pudo registrar')
  } finally { guardandoAdelanto.value = false }
}

async function quitarAdelantoDe(a) {
  if (!await confirmar(`¿Borrar el adelanto de ${formatoPesos(a.monto)}? Úsalo solo si se anotó por error.`, { boton: 'Borrar adelanto', tono: 'peligro' })) return
  try {
    const { data } = await quitarAdelanto(a.id)
    resumenAdelanto.value = data
    toast.success('Adelanto borrado')
    empleadosCargados = false
    cargarPendientes()
  } catch (err) { toast.error(err.response?.data?.message || 'No se pudo borrar') }
}

// ── Novedades del trabajador: faltas y ajustes ────────────────────────────
const mostrarNovedades  = ref(false)
const empleadoNovedades = ref(null)
const novedadTab        = ref('produccion')
const formFalta         = ref({ fecha_inicio: '', fecha_fin: '', horas: 8, motivo: '' })
const formIncapacidad   = ref({ fecha_inicio: '', fecha_fin: '', motivo: '' })
const formAjuste        = ref({ fecha: '', nombre: '', monto: 0, signo: 1 })
const formProduccion    = ref({ fecha: '', concepto: '', valor_unitario: 0, cantidad: 1 })
const guardandoNovedad  = ref(false)
const historialFaltas        = ref([])
const historialIncapacidades = ref([])
const historialAjustes  = ref([])
const historialProd     = ref([])
const cargandoHistorial = ref(false)

// Atajos para lo que más se repite, para no acordarse de ponerle el signo menos.
// "Anticipo" y "Préstamo" ya no van aquí: un descuento baja lo que la nómina
// costó y Finanzas veía la quincena más barata. Van por Adelanto de sueldo y
// por Préstamos, que se descuentan solos sin tocar el costo.
const CONCEPTOS_DESCUENTO = ['Herramienta']

/** Si escriben "anticipo"/"adelanto" o "préstamo" como descuento, se manda a su módulo. */
const ajusteVaAOtroLado = computed(() => {
  if (formAjuste.value.signo !== -1) return null
  const n = formAjuste.value.nombre || ''
  if (/anticip|adelant/i.test(n)) return 'adelanto'
  if (/pr[eé]stam/i.test(n)) return 'prestamo'
  return null
})

function irAAdelanto() {
  const e = empleadoNovedades.value
  mostrarNovedades.value = false
  if (e) abrirAdelanto(e)
}

function irAPrestamos() {
  const e = empleadoNovedades.value
  mostrarNovedades.value = false
  if (e) abrirPrestamos(e)
}
// "Hora extra" y "Recargo" ya no van como bono escrito a mano: van por la
// pestaña Horas extra, que saca el valor del valor hora y cuenta como salario.
const CONCEPTOS_BONO      = ['Bonificación']

/** Si escriben "hora extra" o "recargo" como bono, se manda a su pestaña. */
const ajusteEsHoraExtra = computed(() =>
  formAjuste.value.signo === 1 && /hora.{0,3}extra|recargo|dominical|nocturn/i.test(formAjuste.value.nombre || '')
)

// ── Horas extra y recargos ────────────────────────────────────────────────
const tiposHoraExtra      = ref([])
const formHoraExtra       = ref({ fecha: '', tipo_id: null, horas: 1, nota: '' })
const historialHorasExtra = ref([])

async function cargarTiposHoraExtra() {
  try {
    const { data } = await getTiposHoraExtra()
    tiposHoraExtra.value = data
    if (!formHoraExtra.value.tipo_id && data.length) formHoraExtra.value.tipo_id = data[0].id
  } catch {
    toast.error('No se pudieron cargar los tipos de hora extra')
  }
}

const tipoHoraExtraElegido = computed(() => tiposHoraExtra.value.find(t => t.id === formHoraExtra.value.tipo_id) || null)

/** Lo que vale con el sueldo y el porcentaje de hoy. Al pagar se recalcula con los del ciclo. */
const valorHoraExtraForm = computed(() => {
  const t = tipoHoraExtraElegido.value
  if (!t) return 0
  const factor = t.calculo === 'recargo' ? t.porcentaje / 100 : 1 + t.porcentaje / 100
  return Math.round((Number(formHoraExtra.value.horas) || 0) * (Number(empleadoNovedades.value?.valor_hora_efectivo) || 0) * factor)
})

function textoTipoHoraExtra(t) {
  if (!t) return ''
  return t.calculo === 'recargo' ? `recargo del ${t.porcentaje} %` : `hora + ${t.porcentaje} %`
}

function irAHorasExtra() {
  novedadTab.value = 'horas'
  formAjuste.value.nombre = ''
}

// Las horas que se están corrigiendo (desde el historial). null = anotar nuevas.
const editandoHoraExtra = ref(null)

/** Lleva unas horas sin pagar al formulario para corregirlas. */
function corregirHoraExtra(h) {
  editandoHoraExtra.value = h.id
  formHoraExtra.value = { fecha: h.fecha, tipo_id: h.tipo_id, horas: h.horas, nota: h.nota || '' }
  novedadTab.value = 'horas'
  document.querySelector('[data-hoja-novedades]')?.scrollTo({ top: 0, behavior: 'smooth' })
}

function cancelarCorreccionHoraExtra() {
  editandoHoraExtra.value = null
  const tipo = formHoraExtra.value.tipo_id
  resetFormsNovedad()
  formHoraExtra.value.tipo_id = tipo
}

/** Se cambió un tipo o un porcentaje desde aquí mismo: todo lo que se ve se recalcula. */
async function alCambiarTiposHoraExtra() {
  await Promise.all([cargarTiposHoraExtra(), cargarNovedades(), cargarPendientes()])
}

async function guardarHoraExtra() {
  if (!formHoraExtra.value.tipo_id) {
    toast.error('Escoge el tipo de hora extra')
    return
  }
  if (!(Number(formHoraExtra.value.horas) > 0)) {
    toast.error('¿Cuántas horas?')
    return
  }
  guardandoNovedad.value = true
  try {
    const payload = {
      tipo_id: formHoraExtra.value.tipo_id,
      fecha: formHoraExtra.value.fecha,
      horas: formHoraExtra.value.horas,
      nota: formHoraExtra.value.nota.trim() || null,
    }
    const corrigiendo = editandoHoraExtra.value
    const { data } = corrigiendo
      ? await editarHoraExtra(corrigiendo, payload)
      : await crearHoraExtra({ usuario_id: empleadoNovedades.value.id, ...payload })
    // El tope de ley se avisa, no frena (lo decide quien lo anota).
    if (data.aviso) toast.info(`Guardado. ${data.aviso}`, 7000)
    else toast.success(`${corrigiendo ? 'Horas corregidas' : 'Horas extra registradas'}: ${formatoPesos(data.monto)}`)
    editandoHoraExtra.value = null
    const tipo = formHoraExtra.value.tipo_id
    resetFormsNovedad()
    formHoraExtra.value.tipo_id = tipo
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudieron registrar las horas')
  } finally {
    guardandoNovedad.value = false
  }
}

async function quitarHoraExtra(id) {
  try {
    await eliminarHoraExtra(id)
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo quitar')
  }
}

/** `pestana`: abrir de una en esa (el botón "Horas extra" de cada trabajador). */
async function abrirNovedades(e, pestana = null) {
  empleadoNovedades.value = e
  editandoHoraExtra.value = null
  // Si aplica para bonificación, lo que más se va a registrar es producción.
  novedadTab.value = pestana || (e.nomina_bonificacion_id ? 'produccion' : 'falta')
  resetFormsNovedad()
  mostrarNovedades.value = true
  await Promise.all([cargarNovedades(), tiposHoraExtra.value.length ? null : cargarTiposHoraExtra()])
}

function resetFormsNovedad() {
  const e = empleadoNovedades.value
  formFalta.value       = { fecha_inicio: hoyISO(), fecha_fin: '', horas: Number(e?.horas_dia_efectivo) || 8, motivo: '' }
  formIncapacidad.value = { fecha_inicio: hoyISO(), fecha_fin: '', motivo: '' }
  formAjuste.value      = { fecha: hoyISO(), nombre: '', monto: 0, signo: 1 }
  formProduccion.value  = { fecha: hoyISO(), concepto: '', valor_unitario: 0, cantidad: 1 }
  formHoraExtra.value   = { fecha: hoyISO(), tipo_id: formHoraExtra.value?.tipo_id ?? null, horas: 1, nota: '' }
  editandoHoraExtra.value = null
}

const totalProduccionForm = computed(() =>
  (Number(formProduccion.value.valor_unitario) || 0) * (Number(formProduccion.value.cantidad) || 0)
)

async function cargarNovedades() {
  if (!empleadoNovedades.value) return
  cargandoHistorial.value = true
  try {
    const [f, a, p, h] = await Promise.all([
      getAusencias({ usuario_id: empleadoNovedades.value.id }),
      getAjustes({ usuario_id: empleadoNovedades.value.id }),
      getProducciones({ usuario_id: empleadoNovedades.value.id }),
      getHorasExtra({ usuario_id: empleadoNovedades.value.id }),
    ])
    historialFaltas.value        = f.data.filter(x => x.tipo !== 'incapacidad')
    historialIncapacidades.value = f.data.filter(x => x.tipo === 'incapacidad')
    historialAjustes.value = a.data
    historialProd.value    = p.data
    historialHorasExtra.value = h.data
  } catch {
    toast.error('No se pudo cargar el historial')
  } finally {
    cargandoHistorial.value = false
  }
}

async function guardarProduccion() {
  if (!formProduccion.value.concepto.trim()) {
    toast.error('Escribe qué hizo')
    return
  }
  if (!Number(formProduccion.value.valor_unitario)) {
    toast.error('Falta cuánto vale cada una')
    return
  }
  if (!Number(formProduccion.value.cantidad)) {
    toast.error('Falta cuántas hizo')
    return
  }
  guardandoNovedad.value = true
  try {
    await crearProduccion({
      usuario_id: empleadoNovedades.value.id,
      fecha: formProduccion.value.fecha,
      concepto: formProduccion.value.concepto.trim(),
      valor_unitario: formProduccion.value.valor_unitario,
      cantidad: formProduccion.value.cantidad,
    })
    toast.success('Producción registrada')
    resetFormsNovedad()
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar')
  } finally {
    guardandoNovedad.value = false
  }
}

async function quitarProduccion(id) {
  try {
    await eliminarProduccion(id)
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo quitar')
  }
}

async function guardarFalta() {
  if (!formFalta.value.fecha_inicio) {
    toast.error('Elige la fecha')
    return
  }
  guardandoNovedad.value = true
  try {
    const { data } = await crearAusencia({
      usuario_id: empleadoNovedades.value.id,
      fecha_inicio: formFalta.value.fecha_inicio,
      fecha_fin: formFalta.value.fecha_fin || null,
      horas: formFalta.value.horas,
      motivo: formFalta.value.motivo.trim() || null,
    })
    if (data.no_aplicadas?.length) {
      toast.error(`${data.no_aplicadas.length} fecha(s) ya estaban pagadas y no se aplicaron`)
    } else {
      toast.success(data.guardadas.length > 1 ? `${data.guardadas.length} faltas registradas` : 'Falta registrada')
    }
    resetFormsNovedad()
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar la falta')
  } finally {
    guardandoNovedad.value = false
  }
}

async function guardarIncapacidad() {
  if (!formIncapacidad.value.fecha_inicio) {
    toast.error('Elige la fecha')
    return
  }
  guardandoNovedad.value = true
  try {
    const { data } = await crearIncapacidad({
      usuario_id: empleadoNovedades.value.id,
      fecha_inicio: formIncapacidad.value.fecha_inicio,
      fecha_fin: formIncapacidad.value.fecha_fin || null,
      motivo: formIncapacidad.value.motivo.trim() || null,
    })
    if (data.no_aplicadas?.length) {
      toast.error(`${data.no_aplicadas.length} día(s) ya estaban pagados y no se aplicaron`)
    } else {
      toast.success(data.guardadas.length > 1 ? `Incapacidad de ${data.guardadas.length} días registrada` : 'Incapacidad registrada')
    }
    resetFormsNovedad()
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar la incapacidad')
  } finally {
    guardandoNovedad.value = false
  }
}

async function guardarAjuste() {
  if (!formAjuste.value.nombre.trim()) {
    toast.error('Ponle un nombre al ajuste')
    return
  }
  if (!Number(formAjuste.value.monto)) {
    toast.error('El valor no puede ser cero')
    return
  }
  guardandoNovedad.value = true
  try {
    await crearAjuste({
      usuario_id: empleadoNovedades.value.id,
      fecha: formAjuste.value.fecha,
      nombre: formAjuste.value.nombre.trim(),
      monto: Number(formAjuste.value.monto) * formAjuste.value.signo,
    })
    toast.success(formAjuste.value.signo > 0 ? 'Bono registrado' : 'Descuento registrado')
    resetFormsNovedad()
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar el ajuste')
  } finally {
    guardandoNovedad.value = false
  }
}

async function quitarFalta(id) {
  try {
    await eliminarAusencia(id)
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo quitar')
  }
}

async function quitarAjuste(id) {
  try {
    await eliminarAjuste(id)
    await Promise.all([cargarNovedades(), cargarPendientes(), cargarEmpleados()])
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo quitar')
  }
}
</script>

<template>
  <div class="pantalla px-4 py-4 pb-24">
    <div class="flex items-center gap-3 mb-4">
      <BotonAtras />
      <h1 class="text-lg font-bold text-gray-800 flex items-center gap-2 flex-1">
        <BanknotesIcon class="w-5 h-5 text-blue-600" />
        Nómina
      </h1>
      <button @click="abrirHistorial" class="text-xs font-semibold text-gray-400 hover:text-blue-600 flex items-center gap-1">
        <ClockIcon class="w-4 h-4" /> Historial
      </button>
      <!-- En pastilla y no en gris suelto: es lo que se busca y no se encontraba. -->
      <button @click="abrirAjustesNomina" class="text-xs font-semibold text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 flex items-center gap-1 transition-colors" aria-label="Ajustes de nómina">
        <Cog6ToothIcon class="w-4 h-4" /> Ajustes
      </button>
    </div>

    <!-- Tabs -->
    <div class="flex gap-1 mb-4 bg-gray-100 rounded-xl p-1">
      <button
        @click="tab = 'pagos'"
        :class="['flex-1 text-xs font-semibold rounded-lg py-2 transition-colors', tab === 'pagos' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Pagos
        <span v-if="pendientes.length" class="ml-0.5 text-[10px] bg-amber-500 text-white rounded-full px-1.5 py-0.5">{{ pendientes.length }}</span>
      </button>
      <button
        @click="tab = 'trabajadores'"
        :class="['flex-1 text-xs font-semibold rounded-lg py-2 transition-colors', tab === 'trabajadores' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Gente
      </button>
      <button
        @click="tab = 'sueldos'"
        :class="['flex-1 text-xs font-semibold rounded-lg py-2 transition-colors', tab === 'sueldos' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Sueldos
      </button>
      <button
        @click="tab = 'bonos'"
        :class="['flex-1 text-xs font-semibold rounded-lg py-2 transition-colors', tab === 'bonos' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Bonos
      </button>
      <!-- Prima, cesantías, intereses, vacaciones y liquidaciones al retiro. -->
      <button
        @click="tab = 'prestaciones'"
        :class="['flex-1 text-xs font-semibold rounded-lg py-2 px-1 whitespace-nowrap transition-colors', tab === 'prestaciones' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Prestaciones
      </button>
      <!-- Lo que hizo cada trabajador en Producción, para imprimirle su hoja.
           Sección aparte: no toca los pagos ni la bonificación. -->
      <button
        @click="tab = 'taller'"
        :class="['flex-1 text-xs font-semibold rounded-lg py-2 px-1 whitespace-nowrap transition-colors', tab === 'taller' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
      >
        Taller
      </button>
    </div>

    <PrestacionesPanel v-if="tab === 'prestaciones'" />
    <TrabajoTallerPanel v-if="tab === 'taller'" />

    <!-- ═══════════ PAGOS ═══════════ -->
    <template v-if="tab === 'pagos'">
      <div v-if="cargandoPagos" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <template v-else>
        <p v-if="sinSueldo > 0" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-3">
          {{ sinSueldo }} trabajador(es) no tienen sueldo asignado y no aparecen aquí.
          <button @click="tab = 'trabajadores'" class="font-semibold underline">Asignarles uno</button>
        </p>

        <div v-if="!pendientes.length" class="text-center py-12 px-6">
          <CheckCircleIcon class="w-10 h-10 text-green-400 mx-auto mb-3" />
          <p class="text-gray-500 text-sm font-medium">No hay nada por pagar ahora mismo.</p>
          <p class="text-xs text-gray-400 mt-2">
            Cada trabajador aparece aquí solo el día que se le cierra el ciclo: la quincena el 15 y el último del mes,
            la semana el domingo, el diario ese mismo día.
          </p>
        </div>

        <template v-else>
          <!-- Total y pagar todos -->
          <div class="bg-white rounded-xl shadow-sm p-4 mb-3">
            <div class="flex items-center justify-between mb-3">
              <div>
                <p class="text-xs text-gray-400">Total por pagar</p>
                <p class="text-2xl font-bold text-gray-800">{{ formatoPesos(totalGeneral) }}</p>
                <p v-if="costoEmpleadorTotal > 0" class="text-[11px] text-gray-400 mt-0.5">
                  + {{ formatoPesos(costoEmpleadorTotal) }} que pone la empresa por detrás
                </p>
              </div>
              <p class="text-xs text-gray-400 text-right">{{ pendientes.length }} pago(s)<br>pendiente(s)</p>
            </div>
            <button
              @click="pagarTodos" :disabled="pagandoTodos"
              class="w-full bg-green-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-green-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
            >
              <IconoS v-if="pagandoTodos" class="w-3.5 h-3.5 text-white" />
              <CheckCircleIcon v-else class="w-4 h-4" />
              {{ pagandoTodos
                ? (progresoPago ? `Registrando ${progresoPago.hechos} de ${progresoPago.de}...` : 'Registrando...')
                : 'Marcar todos como pagados' }}
            </button>
          </div>

          <div v-for="grupo in gruposPagos" :key="grupo.label" class="mb-4">
            <div class="flex items-center justify-between px-1 mb-2">
              <p class="text-xs font-semibold text-gray-400 uppercase">{{ grupo.label }}</p>
              <p class="text-xs font-semibold text-gray-500">{{ formatoPesos(grupo.total) }}</p>
            </div>

            <div class="rejilla">
             <div
               v-for="persona in grupo.personas" :key="persona.usuario_id"
               :class="persona.ciclos.length > 1 ? 'bg-white rounded-xl shadow-sm overflow-hidden' : ''"
             >
              <!-- Varios ciclos acumulados: una tarjeta con todo lo que se le debe -->
              <div v-if="persona.ciclos.length > 1" class="col-span-full p-4">
                <div
                  class="flex items-start justify-between gap-2 cursor-pointer"
                  @click="personaAbierta = personaAbierta === persona.usuario_id ? null : persona.usuario_id"
                >
                  <div class="min-w-0">
                    <p class="font-semibold text-sm text-gray-800 truncate">{{ persona.nombre }}</p>
                    <p class="text-xs text-gray-500 mt-0.5">{{ persona.cargo || 'Sin cargo' }}</p>
                    <span class="inline-block mt-1 text-[11px] font-semibold rounded-full px-2 py-0.5 bg-amber-100 text-amber-700">
                      {{ persona.ciclos.length }} ciclos sin pagar · desde {{ formatoFechaCorta(persona.ciclos[0].fecha_inicio) }}
                    </span>
                  </div>
                  <div class="flex items-center gap-1.5 shrink-0">
                    <div class="text-right">
                      <p class="font-bold text-sm text-gray-800">{{ formatoPesos(persona.total) }}</p>
                      <p class="text-[11px] text-gray-400">acumulado</p>
                    </div>
                    <component :is="personaAbierta === persona.usuario_id ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-300" />
                  </div>
                </div>
                <button
                  @click="pagarPersona(persona)" :disabled="pagandoPersona === persona.usuario_id || pagandoTodos"
                  class="mt-3 w-full bg-green-600 text-white text-xs font-semibold rounded-lg px-3 py-2 hover:bg-green-700 disabled:opacity-50 flex items-center justify-center gap-1"
                >
                  <IconoS v-if="pagandoPersona === persona.usuario_id" class="w-3 h-3 text-white" />
                  <CheckCircleIcon v-else class="w-3.5 h-3.5" />
                  {{ pagandoPersona === persona.usuario_id ? 'Guardando...' : `Pagar los ${persona.ciclos.length} ciclos · ${formatoPesos(persona.total)}` }}
                </button>
              </div>

              <div class="col-span-full"
                v-if="persona.ciclos.length === 1 || personaAbierta === persona.usuario_id"
                :class="persona.ciclos.length > 1 ? 'border-t border-gray-100 p-2 space-y-2' : ''"
              >
              <div
                v-for="p in persona.ciclos" :key="clave(p)"
                :class="persona.ciclos.length > 1 ? 'rounded-lg border border-gray-100 overflow-hidden' : 'bg-white rounded-xl shadow-sm overflow-hidden'"
              >
                <div class="p-4 flex items-start justify-between gap-2 cursor-pointer" @click="pagoAbierto = pagoAbierto === clave(p) ? null : clave(p)">
                  <div class="min-w-0">
                    <p class="font-semibold text-sm text-gray-800 truncate">{{ persona.ciclos.length > 1 ? p.nombre : p.empleado_nombre }}</p>
                    <p v-if="persona.ciclos.length === 1" class="text-xs text-gray-500 mt-0.5">{{ p.empleado_cargo || 'Sin cargo' }} · {{ p.nombre }}</p>
                    <p class="text-xs text-gray-400 mt-0.5">
                      {{ p.dias }} de {{ p.dias_ciclo }} días × {{ formatoPesos(p.valor_dia) }}
                      <span v-if="p.descuento_faltas" class="text-red-500 font-medium">· −{{ formatoPesos(p.descuento_faltas) }} faltas</span>
                      <span v-if="p.auxilio_transporte" class="text-green-600 font-medium">· +{{ formatoPesos(p.auxilio_transporte) }} auxilio</span>
                      <span v-if="p.descuento_incapacidad" class="text-red-500 font-medium">· −{{ formatoPesos(p.descuento_incapacidad) }} incap.</span>
                      <span v-if="p.descuento_seguridad_social" class="text-red-500 font-medium">· −{{ formatoPesos(p.descuento_seguridad_social) }} seg. social</span>
                      <span v-if="p.total_ajustes" :class="p.total_ajustes > 0 ? 'text-green-600 font-medium' : 'text-red-500 font-medium'">
                        · {{ p.total_ajustes > 0 ? '+' : '' }}{{ formatoPesos(p.total_ajustes) }} ajustes
                      </span>
                      <span v-if="p.bonificacion" class="text-green-600 font-medium">· +{{ formatoPesos(p.bonificacion) }} bono</span>
                      <span v-if="p.horas_extra" class="text-indigo-600 font-medium">· +{{ formatoPesos(p.horas_extra) }} horas extra</span>
                      <span v-if="p.adelantos" class="text-purple-600 font-medium">· −{{ formatoPesos(p.adelantos) }} adelantado</span>
                      <span v-if="p.dias_vacaciones" class="text-blue-600 font-medium">· {{ p.dias_vacaciones }} días de vacaciones</span>
                    </p>
                  </div>
                  <div class="flex items-center gap-1.5 shrink-0">
                    <p class="font-bold text-sm text-gray-800">{{ formatoPesos(entregar(p)) }}</p>
                    <component :is="pagoAbierto === clave(p) ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-300" />
                  </div>
                </div>

                <div v-if="pagoAbierto === clave(p)" class="px-4 pb-4 border-t border-gray-50 pt-3 space-y-2.5">
                  <div class="flex justify-between text-xs">
                    <span class="text-gray-500">{{ p.sueldo_nombre }} · {{ p.dias }} días × {{ formatoPesos(p.valor_dia) }}</span>
                    <span class="text-gray-700 font-medium">{{ formatoPesos(p.subtotal) }}</span>
                  </div>
                  <!-- Auxilio y seguridad social, prorrateados del mes por los días del ciclo -->
                  <div v-if="p.auxilio_transporte" class="flex justify-between text-xs">
                    <span class="text-gray-500">Auxilio de transporte · {{ p.dias }} días × {{ formatoPesos(p.valor_auxilio_dia) }}</span>
                    <span class="text-green-600 font-medium">+{{ formatoPesos(p.auxilio_transporte) }}</span>
                  </div>
                  <div v-if="p.descuento_seguridad_social" class="flex justify-between text-xs">
                    <span class="text-gray-500">Seguridad social · {{ p.dias }} días × {{ formatoPesos(p.valor_seguridad_social_dia) }}</span>
                    <span class="text-red-600 font-medium">−{{ formatoPesos(p.descuento_seguridad_social) }}</span>
                  </div>

                  <div v-if="p.faltas.length">
                    <p class="text-[11px] font-semibold text-gray-400 uppercase mb-1">Faltas ({{ formatoPesos(p.valor_hora) }}/hora)</p>
                    <div v-for="f in p.faltas" :key="f.id" class="flex justify-between text-xs bg-amber-50 rounded-lg px-2.5 py-1.5 mb-1">
                      <span class="text-gray-600 truncate">{{ formatoFechaCorta(f.fecha) }} · {{ f.horas }}h<span v-if="f.motivo"> · {{ f.motivo }}</span></span>
                      <span class="text-red-600 font-semibold shrink-0 ml-2">−{{ formatoPesos(f.monto) }}</span>
                    </div>
                  </div>

                  <div v-if="p.incapacidades?.length">
                    <p class="text-[11px] font-semibold text-gray-400 uppercase mb-1">Incapacidad — solo auxilio ({{ formatoPesos(p.valor_auxilio_dia) }}/día)</p>
                    <div v-for="f in p.incapacidades" :key="f.id" class="flex justify-between text-xs bg-teal-50 rounded-lg px-2.5 py-1.5 mb-1">
                      <span class="text-gray-600 truncate">{{ formatoFechaCorta(f.fecha) }}<span v-if="f.motivo"> · {{ f.motivo }}</span></span>
                      <span class="text-red-600 font-semibold shrink-0 ml-2">−{{ formatoPesos(f.monto) }}</span>
                    </div>
                  </div>

                  <div v-if="p.horas_extra_detalle?.length">
                    <p class="text-[11px] font-semibold text-gray-400 uppercase mb-1">Horas extra ({{ formatoPesos(p.valor_hora) }}/hora)</p>
                    <div v-for="h in p.horas_extra_detalle" :key="h.id" class="flex justify-between text-xs bg-gray-50 rounded-lg px-2.5 py-1.5 mb-1">
                      <span class="text-gray-600 truncate">
                        {{ formatoFechaCorta(h.fecha) }} · {{ h.tipo }} · {{ h.horas }}h · {{ h.calculo === 'recargo' ? `${h.porcentaje} %` : `+${h.porcentaje} %` }}
                      </span>
                      <span class="text-indigo-600 font-semibold shrink-0 ml-2">+{{ formatoPesos(h.monto) }}</span>
                    </div>
                  </div>

                  <div v-if="p.prestamos?.length">
                    <p class="text-[11px] font-semibold text-gray-400 uppercase mb-1">Préstamos</p>
                    <div v-for="pr in p.prestamos" :key="pr.id" class="flex justify-between text-xs bg-purple-50 rounded-lg px-2.5 py-1.5 mb-1">
                      <span :class="['text-gray-600 min-w-0', pr.recortada ? '' : 'truncate']">
                        {{ pr.motivo || 'Préstamo' }} · debe {{ formatoPesos(pr.saldo) }}
                        <span v-if="pr.recortada" class="text-amber-700"> · no alcanza la cuota completa: el resto sigue en el saldo</span>
                      </span>
                      <span class="text-red-600 font-semibold shrink-0 ml-2">−{{ formatoPesos(pr.cuota_ahora) }}</span>
                    </div>
                  </div>

                  <div v-if="p.ajustes.length">
                    <p class="text-[11px] font-semibold text-gray-400 uppercase mb-1">Ajustes</p>
                    <div v-for="a in p.ajustes" :key="a.id" class="flex justify-between text-xs bg-gray-50 rounded-lg px-2.5 py-1.5 mb-1">
                      <span class="text-gray-600 truncate">{{ formatoFechaCorta(a.fecha) }} · {{ a.nombre }}</span>
                      <span :class="['font-semibold shrink-0 ml-2', a.monto >= 0 ? 'text-green-600' : 'text-red-600']">
                        {{ a.monto >= 0 ? '+' : '' }}{{ formatoPesos(a.monto) }}
                      </span>
                    </div>
                  </div>

                  <!-- Producción y bono del ciclo -->
                  <div v-if="p.bono.aplica">
                    <p class="text-[11px] font-semibold text-gray-400 uppercase mb-1">
                      Producción<span v-if="p.producciones.length"> del ciclo</span>
                    </p>
                    <div v-for="pr in p.producciones" :key="pr.id" class="flex justify-between text-xs bg-gray-50 rounded-lg px-2.5 py-1.5 mb-1">
                      <span class="text-gray-600 truncate">
                        {{ formatoFechaCorta(pr.fecha) }} · {{ pr.concepto }}
                        <span v-if="pr.cantidad !== 1" class="text-gray-400">× {{ pr.cantidad }}</span>
                      </span>
                      <span class="text-gray-700 font-medium shrink-0 ml-2">{{ formatoPesos(pr.total) }}</span>
                    </div>
                    <div class="flex justify-between text-xs font-semibold px-2.5 py-1">
                      <span class="text-gray-600">Total producido</span>
                      <span class="text-gray-800">{{ formatoPesos(p.produccion_total) }}</span>
                    </div>
                    <!-- El bono no siempre se mide sobre el ciclo: si la
                         ventana es mensual, aquí se ve el mes completo. -->
                    <template v-if="p.bono.cierra_aqui">
                      <div v-for="(v, i) in p.bono.ventanas" :key="i" class="mt-1">
                        <div
                          class="flex justify-between text-xs rounded-lg px-2.5 py-1.5"
                          :class="v.monto ? 'bg-green-50' : 'bg-amber-50'"
                        >
                          <span class="text-gray-600 truncate">
                            <template v-if="v.monto">Bono {{ v.nombre }} · {{ v.meta }}</template>
                            <template v-else>
                              {{ v.nombre }}: produjo {{ formatoPesos(v.produccion) }}, sin bono
                            </template>
                          </span>
                          <span :class="['font-semibold shrink-0 ml-2', v.monto ? 'text-green-600' : 'text-gray-400']">
                            {{ v.monto ? '+' + formatoPesos(v.monto) : formatoPesos(0) }}
                          </span>
                        </div>
                        <p v-if="p.bono.periodo !== 'ciclo'" class="text-[10px] text-gray-400 px-2.5 mt-0.5">
                          Medido sobre {{ v.nombre.toLowerCase() }} ({{ formatoPesos(v.produccion) }} producidos),
                          no solo sobre este ciclo.
                        </p>
                      </div>
                    </template>
                    <p v-else class="text-[11px] text-gray-500 bg-gray-50 rounded-lg px-2.5 py-1.5 mt-1">
                      El bono es {{ p.bono.periodo_label.toLowerCase() }} y esa ventana no cierra en este ciclo:
                      se paga completo en el pago que la cierre.
                    </p>
                  </div>

                  <CostoEmpleadorDetalle :costo="p.costo_empleador" />

                  <p class="text-[11px] text-gray-400">
                    Para agregar una falta, un ajuste o producción a este ciclo, hazlo desde el trabajador en la pestaña Gente.
                  </p>

                  <p v-if="bloqueadoPorUnoViejo(persona, p)" class="text-[11px] text-amber-700">
                    Primero se paga el ciclo más viejo ({{ persona.ciclos[0].nombre }}), o todos juntos con el botón de arriba.
                  </p>
                  <div v-if="p.adelantos" class="flex justify-between text-xs bg-purple-50 rounded-lg px-2.5 py-1.5">
                    <span class="text-purple-700">Ya se le adelantó (el ciclo vale {{ formatoPesos(p.total) }})</span>
                    <span class="text-purple-700 font-semibold">−{{ formatoPesos(p.adelantos) }}</span>
                  </div>
                  <div class="flex items-center justify-between pt-2 border-t border-gray-50">
                    <p class="text-sm font-bold text-gray-800">
                      {{ formatoPesos(entregar(p)) }}
                      <span v-if="p.adelantos" class="block text-[10px] font-normal text-gray-400">por entregar</span>
                    </p>
                    <button
                      @click.stop="pagarUno(p)" :disabled="pagandoClave === clave(p) || bloqueadoPorUnoViejo(persona, p)"
                      class="bg-green-600 text-white text-xs font-semibold px-3 py-1.5 rounded-lg hover:bg-green-700 disabled:opacity-50 flex items-center gap-1"
                    >
                      <IconoS v-if="pagandoClave === clave(p)" class="w-3 h-3 text-white" />
                      <CheckCircleIcon v-else class="w-3.5 h-3.5" />
                      {{ pagandoClave === clave(p) ? 'Guardando...' : 'Pagado' }}
                    </button>
                  </div>
                </div>
              </div>
              </div>
             </div>
            </div>
          </div>
        </template>
      </template>
    </template>

    <!-- ═══════════ TRABAJADORES ═══════════ -->
    <template v-else-if="tab === 'trabajadores'">
      <div class="mb-3">
        <p class="text-xs text-gray-400">
          Los trabajadores se dan de alta en <span class="font-semibold text-gray-500">Trabajadores</span> y aparecen
          acá solos. Desde esta pantalla se les asigna el sueldo, la bonificación y cada cuánto se les paga.
        </p>
      </div>

      <Buscador
        v-model="busquedaEmpleado" class="mb-3"
        placeholder="Buscar por nombre, cargo o cédula..."
        :nombres="nombresEmpleados" :sin-resultados="!empleadosActivos.length && !empleadosInactivos.length"
      />

      <p v-if="empleadosSinSueldo > 0" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-3">
        {{ empleadosSinSueldo }} trabajador(es) todavía no tienen sueldo asignado: no se les puede liquidar hasta elegirles uno.
      </p>

      <div v-if="cargandoEmpleados" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <div v-else-if="!empleadosActivos.length && !empleadosInactivos.length" class="text-center py-12 px-4">
        <template v-if="busquedaEmpleado.trim()">
          <p class="text-gray-400 text-sm">Nadie en nómina coincide con "{{ busquedaEmpleado }}".</p>
        </template>
        <template v-else>
          <p class="text-gray-600 text-sm font-medium">Todavía no hay nadie en nómina.</p>
          <p class="text-gray-400 text-xs mt-1 max-w-xs mx-auto">
            Estar en nómina es tener un sueldo asignado. Elige a quién le vas a pagar
            y con qué sueldo; puedes hacerlo con varios a la vez.
          </p>
          <button @click="abrirAgregar"
            class="mt-4 bg-blue-600 text-white text-sm font-semibold rounded-xl px-5 py-2.5 hover:bg-blue-700 transition-colors">
            Agregar gente a nómina
          </button>
        </template>
      </div>

      <div v-else class="rejilla">
        <!-- Dentro del bloque de la lista, no entre medio: puesto como un
             `v-if` suelto partia la cadena v-if/v-else-if/v-else y el `v-else`
             —que es esta lista— dejaba de renderizarse en cuanto habia gente. -->
        <button @click="abrirAgregar"
          class="col-span-full w-full mb-1 flex items-center justify-center gap-2 py-2.5 rounded-xl border-2 border-dashed border-blue-300 text-blue-600 text-sm font-semibold hover:bg-blue-50 transition-colors">
          <PlusIcon class="w-4 h-4" /> Agregar gente a nómina
        </button>

        <div v-for="e in empleadosActivos" :key="e.id" class="bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex-1">
              <p class="font-semibold text-sm text-gray-800 truncate flex items-center gap-1.5">
                {{ e.nombre }}
                <span class="text-[10px] font-semibold text-blue-600 bg-blue-50 rounded-full px-1.5 py-0.5 shrink-0">{{ e.periodicidad_label }}</span>
              </p>
              <p class="text-xs text-gray-500 mt-0.5">{{ e.cargo || 'Sin cargo' }} <span v-if="e.cedula">· CC {{ e.cedula }}</span></p>
              <p class="text-xs mt-0.5" :class="e.nomina_sueldo_id ? 'text-gray-600' : 'text-amber-600 font-medium'">
                {{ e.label_efectivo }}<span v-if="e.nomina_sueldo_id">: {{ formatoPesos(e.valor_dia_efectivo) }}/día · {{ formatoPesos(e.valor_hora_efectivo) }}/hora</span>
              </p>
              <!-- Qué le aplica de lo que trae el sueldo: se ve de un vistazo a
                   quién se le suma auxilio y a quién se le descuenta seguridad. -->
              <p v-if="e.nomina_sueldo_id && (e.sueldo?.valor_auxilio_mes > 0 || e.sueldo?.valor_seguridad_social_mes > 0)" class="text-[11px] mt-0.5 flex flex-wrap gap-1">
                <span v-if="e.sueldo?.valor_auxilio_mes > 0" :class="['rounded-full px-1.5 py-0.5', e.nomina_auxilio ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-400 line-through']">auxilio transporte</span>
                <span v-if="e.sueldo?.valor_seguridad_social_mes > 0" :class="['rounded-full px-1.5 py-0.5', e.nomina_seguridad_social ? 'bg-red-50 text-red-700' : 'bg-gray-100 text-gray-400 line-through']">seg. social</span>
              </p>
              <p v-if="e.bonificacion_nombre" class="text-[11px] text-purple-600 mt-0.5 flex items-center gap-1">
                <TrophyIcon class="w-3 h-3 shrink-0" /> {{ e.bonificacion_nombre }}
              </p>
            </div>
            <div class="flex items-center gap-1 shrink-0">
              <button @click="abrirEditarEmpleado(e)" class="p-1.5 text-gray-300 hover:text-blue-600 transition-colors" aria-label="Editar">
                <PencilSquareIcon class="w-4 h-4" />
              </button>
              <button @click="borrarEmpleado(e)" class="p-1.5 text-gray-300 hover:text-red-600 transition-colors" aria-label="Eliminar">
                <TrashIcon class="w-4 h-4" />
              </button>
            </div>
          </div>

          <!-- Lo que se le anota a la persona, con nombre: antes eran íconos
               grises sin texto y nadie sabía que las horas extra iban en el
               del calendario. -->
          <div class="mt-2.5 flex flex-wrap gap-1.5">
            <button @click="abrirNovedades(e)" class="flex items-center gap-1 text-xs font-semibold text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors">
              <CalendarIcon class="w-3.5 h-3.5" /> Faltas y novedades
            </button>
            <button @click="abrirNovedades(e, 'horas')" class="flex items-center gap-1 text-xs font-semibold text-indigo-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors">
              <ClockIcon class="w-3.5 h-3.5" /> Horas extra
            </button>
            <button @click="abrirAdelanto(e)" class="flex items-center gap-1 text-xs font-semibold text-green-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors">
              <BanknotesIcon class="w-3.5 h-3.5" /> Adelanto
            </button>
            <button @click="abrirPrestamos(e)" class="flex items-center gap-1 text-xs font-semibold text-purple-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors">
              <CreditCardIcon class="w-3.5 h-3.5" /> Préstamos
            </button>
            <CertificadoLaboral :empleado="e" />
          </div>

          <!-- Lo que lleva devengado en el ciclo en curso -->
          <div v-if="e.ciclo" class="mt-2.5 pt-2.5 border-t border-gray-50">
            <div class="flex items-center justify-between gap-2">
              <div class="min-w-0">
                <p class="text-[11px] text-gray-400 truncate">{{ e.ciclo.nombre }}</p>
                <p class="text-xs text-gray-600 mt-0.5">
                  Lleva <span class="font-semibold text-gray-800">{{ e.ciclo.dias }}</span> de {{ e.ciclo.dias_ciclo }} días
                  <span v-if="e.ciclo.descuento_faltas" class="text-red-500">· −{{ formatoPesos(e.ciclo.descuento_faltas) }} faltas</span>
                  <span v-if="e.ciclo.auxilio_transporte" class="text-green-600">· +{{ formatoPesos(e.ciclo.auxilio_transporte) }} auxilio</span>
                  <span v-if="e.ciclo.descuento_incapacidad" class="text-red-500">· −{{ formatoPesos(e.ciclo.descuento_incapacidad) }} incap.</span>
                  <span v-if="e.ciclo.descuento_seguridad_social" class="text-red-500">· −{{ formatoPesos(e.ciclo.descuento_seguridad_social) }} seg. social</span>
                  <span v-if="e.ciclo.total_ajustes" :class="e.ciclo.total_ajustes > 0 ? 'text-green-600' : 'text-red-500'">
                    · {{ e.ciclo.total_ajustes > 0 ? '+' : '' }}{{ formatoPesos(e.ciclo.total_ajustes) }}
                  </span>
                </p>
              </div>
              <div class="text-right shrink-0">
                <p class="text-[10px] text-gray-400">Acumulado</p>
                <p class="font-bold text-sm text-green-700">{{ formatoPesos(e.ciclo.total) }}</p>
              </div>
            </div>
            <!-- Producción acumulada y cómo va para el bono -->
            <div v-if="e.ciclo.bono.aplica" class="mt-1.5 pt-1.5 border-t border-dashed border-gray-100">
              <div class="flex items-center justify-between gap-2">
                <p class="text-[11px] text-gray-500 truncate flex items-center gap-1">
                  <TrophyIcon class="w-3 h-3 text-purple-500 shrink-0" />
                  Produjo <span class="font-semibold text-gray-700">{{ formatoPesos(e.ciclo.bono.produccion_medida) }}</span>
                  <span v-if="e.ciclo.bono.periodo !== 'ciclo'" class="text-gray-400">({{ e.ciclo.bono.periodo_label.toLowerCase() }})</span>
                </p>
                <p v-if="e.ciclo.bonificacion" class="text-xs font-bold text-purple-600 shrink-0">
                  +{{ formatoPesos(e.ciclo.bonificacion) }}
                </p>
              </div>
              <p class="text-[11px] mt-0.5" :class="e.ciclo.bonificacion ? 'text-purple-500' : 'text-gray-400'">
                <template v-if="!e.ciclo.bono.cierra_aqui">
                  Bono {{ e.ciclo.bono.periodo_label.toLowerCase() }}: se cobra en el ciclo que cierre esa ventana.
                </template>
                <template v-else-if="e.ciclo.bonificacion">Bono {{ e.ciclo.bono.meta }}</template>
                <template v-else-if="!e.ciclo.bono.alcanzo_tope">
                  Le faltan {{ formatoPesos(e.ciclo.bono.falta_para_tope) }} para el tope de {{ formatoPesos(e.ciclo.bono.tope) }}
                </template>
                <template v-else>Pasó el tope, pero no cae en ninguna meta activa</template>
              </p>
            </div>

            <p v-if="e.ciclo.faltas_programadas.length" class="text-[11px] text-amber-600 mt-1">
              {{ e.ciclo.faltas_programadas.length }} falta(s) avisada(s) en este ciclo, aún sin descontar
              (−{{ formatoPesos(e.ciclo.faltas_programadas.reduce((s, f) => s + f.monto, 0)) }})
            </p>
            <p v-if="e.ciclo.incapacidades_programadas?.length" class="text-[11px] text-teal-600 mt-1">
              {{ e.ciclo.incapacidades_programadas.length }} día(s) de incapacidad avisados en este ciclo
              (−{{ formatoPesos(e.ciclo.incapacidades_programadas.reduce((s, f) => s + f.monto, 0)) }} de auxilio)
            </p>
            <p v-if="e.faltas_futuras" class="text-[11px] text-gray-400 mt-1">
              {{ e.faltas_futuras }} novedad(es) avisada(s) para ciclos siguientes.
            </p>
          </div>
        </div>

        <template v-if="empleadosInactivos.length">
          <p class="col-span-full text-xs font-semibold text-gray-400 uppercase pt-2">Desactivados</p>
          <div v-for="e in empleadosInactivos" :key="e.id" class="bg-gray-50 rounded-xl p-4 flex items-center justify-between gap-2">
            <p class="text-sm text-gray-500 truncate">{{ e.nombre }}</p>
            <span class="text-[11px] text-gray-400 shrink-0">Se reactiva en Trabajadores</span>
          </div>
        </template>
      </div>

      <!-- Nuevo / editar trabajador -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
        >
          <div v-if="mostrarFormEmpleado" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarFormEmpleado = false">
            <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
              <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
                <div class="flex items-center gap-2.5">
                  <div class="w-9 h-9 rounded-xl bg-blue-50 flex items-center justify-center shrink-0">
                    <UsersIcon class="w-5 h-5 text-blue-600" />
                  </div>
                  <p class="font-semibold text-gray-800">Nómina de {{ formEmpleado.nombre }}</p>
                </div>
                <button @click="mostrarFormEmpleado = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors">
                  <XMarkIcon class="w-5 h-5" />
                </button>
              </div>
              <div class="p-5 space-y-4">
                <!-- Identidad: se ve, no se toca. Se edita en Trabajadores,
                     que es donde la persona existe. -->
                <div class="bg-gray-50 border border-gray-200 rounded-xl px-3.5 py-2.5 text-xs text-gray-600 space-y-0.5">
                  <p class="font-semibold text-gray-800">{{ formEmpleado.nombre }}</p>
                  <p>
                    {{ formEmpleado.cargo || 'Sin cargo' }}
                    <span v-if="formEmpleado.cedula">· CC {{ formEmpleado.cedula }}</span>
                  </p>
                  <p class="text-[11px] text-gray-400 pt-1">
                    El nombre, la cédula y el cargo se cambian en Trabajadores.
                  </p>
                </div>

                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Frecuencia de pago *</label>
                  <select v-model="formEmpleado.periodicidad" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow">
                    <option v-for="op in PERIODICIDADES" :key="op.value" :value="op.value">{{ op.label }}</option>
                  </select>
                  <p class="text-[11px] text-gray-400 mt-1">Cada cuánto se le paga. Aparece solo en Pagos el día que se le cierra el ciclo.</p>
                </div>

                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Sueldo *</label>
                  <select v-model="formEmpleado.nomina_sueldo_id" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow">
                    <option value="">Elegir sueldo...</option>
                    <option v-for="s in sueldosActivos" :key="s.id" :value="s.id">
                      {{ s.nombre }} — {{ formatoPesos(s.valor) }}/{{ s.unidad === 'hora' ? 'hora' : 'día' }}
                    </option>
                  </select>
                  <p class="text-[11px] text-gray-400 mt-1">
                    Los sueldos se crean una sola vez en la pestaña Sueldos y se reutilizan aquí.
                  </p>
                </div>

                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Bonificación por producción</label>
                  <select v-model="formEmpleado.nomina_bonificacion_id" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow">
                    <option :value="SIN_BONO">No aplica</option>
                    <option v-for="b in bonosActivos" :key="b.id" :value="b.id">
                      {{ b.nombre }}{{ b.tope_activo ? ` — tope ${formatoPesos(b.tope)}` : ' — sin tope' }}
                    </option>
                  </select>
                  <p class="text-[11px] text-gray-400 mt-1">
                    Si aplica, lo que produzca en el ciclo se compara contra la escalera de ese esquema.
                    Los esquemas se crean en la pestaña Bonos.
                  </p>
                </div>

                <!-- Auxilio y seguridad social: el valor lo trae el sueldo,
                     pero si le aplican a ESTA persona se decide aquí. El mismo
                     "Mínimo" lo comparten unos con y otros sin. -->
                <div v-if="sueldoElegido && (Number(sueldoElegido.valor_auxilio_mes) || Number(sueldoElegido.valor_seguridad_social_mes))" class="space-y-2">
                  <label v-if="Number(sueldoElegido.valor_auxilio_mes)" class="flex items-center gap-2.5 cursor-pointer select-none">
                    <button type="button" @click="formEmpleado.nomina_auxilio = !formEmpleado.nomina_auxilio"
                      :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', formEmpleado.nomina_auxilio ? 'bg-green-600' : 'bg-gray-300']">
                      <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', formEmpleado.nomina_auxilio ? 'translate-x-5' : 'translate-x-0.5']" />
                    </button>
                    <span class="text-sm text-gray-700">
                      Recibe auxilio de transporte
                      <span class="text-xs text-gray-400">(+{{ formatoPesos(prorratearMes(sueldoElegido.valor_auxilio_mes, formEmpleado.periodicidad)) }} por ciclo)</span>
                    </span>
                  </label>
                  <label v-if="Number(sueldoElegido.valor_seguridad_social_mes)" class="flex items-center gap-2.5 cursor-pointer select-none">
                    <button type="button" @click="formEmpleado.nomina_seguridad_social = !formEmpleado.nomina_seguridad_social"
                      :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', formEmpleado.nomina_seguridad_social ? 'bg-red-500' : 'bg-gray-300']">
                      <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', formEmpleado.nomina_seguridad_social ? 'translate-x-5' : 'translate-x-0.5']" />
                    </button>
                    <span class="text-sm text-gray-700">
                      Se le descuenta seguridad social
                      <span class="text-xs text-gray-400">(−{{ formatoPesos(prorratearMes(sueldoElegido.valor_seguridad_social_mes, formEmpleado.periodicidad)) }} por ciclo)</span>
                    </span>
                  </label>
                </div>

                <!-- Lo que la empresa pone por detrás: no cambia lo que cobra,
                     pero es lo que Finanzas cuenta como costo de la nómina. -->
                <!-- Contrato y fondo: los usan la consignación de cesantías y la liquidación. -->
                <div v-if="sueldoElegido" class="grid grid-cols-2 gap-2">
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Contrato</label>
                    <select v-model="formEmpleado.nomina_tipo_contrato" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2">
                      <option value="indefinido">Indefinido</option>
                      <option value="fijo">Término fijo</option>
                      <option value="obra_labor">Obra o labor</option>
                      <option value="aprendizaje">Aprendizaje</option>
                      <option value="servicios">Prestación de servicios</option>
                    </select>
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Fondo de cesantías</label>
                    <input v-model="formEmpleado.nomina_fondo_cesantias" maxlength="120" placeholder="Ej. Porvenir"
                      class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                  </div>
                  <div v-if="formEmpleado.nomina_tipo_contrato !== 'indefinido'" class="col-span-2">
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Hasta cuándo va el contrato</label>
                    <input v-model="formEmpleado.nomina_fin_contrato" type="date" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                  </div>
                </div>

                <!-- Ficha completa: la usan el desprendible, el certificado laboral y la PILA. -->
                <details v-if="sueldoElegido" class="rounded-lg border border-gray-100 px-2.5 py-2" :open="!!(formEmpleado.nomina_eps || formEmpleado.nomina_cuenta)">
                  <summary class="text-xs font-semibold text-gray-500 cursor-pointer">Afiliaciones y cuenta de pago</summary>
                  <div class="grid grid-cols-2 gap-2 mt-2">
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1">EPS</label>
                      <input v-model="formEmpleado.nomina_eps" maxlength="120" placeholder="Ej. Sanitas" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1">Fondo de pensión</label>
                      <input v-model="formEmpleado.nomina_fondo_pension" maxlength="120" placeholder="Ej. Colpensiones" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1">Caja de compensación</label>
                      <input v-model="formEmpleado.nomina_caja_compensacion" maxlength="120" placeholder="Ej. Comfenalco" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1">ARL</label>
                      <input v-model="formEmpleado.nomina_arl" maxlength="120" placeholder="Ej. Sura" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1">Banco</label>
                      <input v-model="formEmpleado.nomina_banco" maxlength="120" placeholder="Ej. Bancolombia" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-gray-500 mb-1">Tipo de cuenta</label>
                      <select v-model="formEmpleado.nomina_tipo_cuenta" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2">
                        <option value="">Sin escoger</option>
                        <option value="ahorros">Ahorros</option>
                        <option value="corriente">Corriente</option>
                        <option value="billetera">Nequi / Daviplata</option>
                      </select>
                    </div>
                    <div class="col-span-2">
                      <label class="block text-xs font-semibold text-gray-500 mb-1">Número de cuenta o celular</label>
                      <input v-numero="'cuenta'" v-model="formEmpleado.nomina_cuenta" maxlength="40" class="w-full text-sm border border-gray-200 rounded-lg px-2 py-2" />
                    </div>
                  </div>
                </details>

                <div v-if="sueldoElegido && formEmpleado.conceptos_empleador.length" class="space-y-2">
                  <div>
                    <p class="text-xs font-semibold text-gray-500">Lo que paga la empresa por esta persona</p>
                    <p class="text-[11px] text-gray-400">No cambia lo que cobra. "Empresa" = lo que se puso en Sueldos; cámbialo si a esta persona no le toca o le toca distinto.</p>
                  </div>
                  <div v-for="c in formEmpleado.conceptos_empleador" :key="c.concepto_id" class="rounded-lg border border-gray-100 px-2.5 py-2">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-sm text-gray-700 min-w-0 truncate">{{ c.nombre }}</span>
                      <div class="flex gap-0.5 shrink-0 bg-gray-100 rounded-lg p-0.5">
                        <button v-for="op in ['empresa', 'si', 'no']" :key="op" type="button" @click="c.estado = op"
                          :class="['text-[11px] font-semibold rounded-md px-2 py-1 transition-colors',
                            c.estado === op ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
                          {{ op === 'empresa' ? `Empresa (${c.aplica_por_defecto ? 'sí' : 'no'})` : op === 'si' ? 'Sí' : 'No' }}
                        </button>
                      </div>
                    </div>
                    <div v-if="c.estado === 'si'" class="flex items-center gap-1.5 mt-1.5">
                      <span class="text-[11px] text-gray-400">Su porcentaje</span>
                      <input v-numero="'decimal'" v-model.number="c.porcentaje_propio" type="number" step="0.001" min="0" max="100"
                        :placeholder="String(c.porcentaje_empresa)"
                        class="w-20 text-right text-sm border border-gray-200 rounded-lg px-2 py-1 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                      <span class="text-xs text-gray-400">%</span>
                      <span v-if="c.clave === 'arl'" class="text-[10px] text-gray-400">riesgo 1: 0,522 · 3 (taller): 2,436</span>
                    </div>
                  </div>
                </div>

                <div v-if="sueldoElegido" class="bg-blue-50 border border-blue-100 rounded-xl px-3.5 py-2.5 text-xs text-blue-700 space-y-0.5">
                  <p class="font-semibold">
                    {{ formatoPesos(sueldoElegido.valor) }}/{{ sueldoElegido.unidad === 'hora' ? 'hora' : 'día' }}
                    <span v-if="sueldoElegido.unidad === 'hora'">· jornada de {{ sueldoElegido.horas_dia }}h</span>
                  </p>
                  <p>
                    Sueldo {{ formatoPesos(porFrecuencia(valorDiaEquivalente(sueldoElegido.valor, sueldoElegido.unidad, sueldoElegido.horas_dia), formEmpleado.periodicidad)) }}
                    {{ PERIODICIDADES.find(p => p.value === formEmpleado.periodicidad)?.label.toLowerCase() }}
                    ({{ DIAS_POR_FRECUENCIA[formEmpleado.periodicidad] }} días × {{ formatoPesos(valorDiaEquivalente(sueldoElegido.valor, sueldoElegido.unidad, sueldoElegido.horas_dia)) }})
                  </p>
                  <!-- La misma cuenta que hace la liquidación, para que no haya sorpresa al pagar. -->
                  <p v-if="formEmpleado.nomina_auxilio && Number(sueldoElegido.valor_auxilio_mes)">
                    + {{ formatoPesos(prorratearMes(sueldoElegido.valor_auxilio_mes, formEmpleado.periodicidad)) }} auxilio de transporte
                  </p>
                  <p v-if="formEmpleado.nomina_seguridad_social && Number(sueldoElegido.valor_seguridad_social_mes)">
                    − {{ formatoPesos(prorratearMes(sueldoElegido.valor_seguridad_social_mes, formEmpleado.periodicidad)) }} seguridad social
                  </p>
                  <p class="font-semibold pt-0.5 border-t border-blue-100">
                    Cobra {{ formatoPesos(
                      porFrecuencia(valorDiaEquivalente(sueldoElegido.valor, sueldoElegido.unidad, sueldoElegido.horas_dia), formEmpleado.periodicidad)
                      + (formEmpleado.nomina_auxilio ? prorratearMes(sueldoElegido.valor_auxilio_mes, formEmpleado.periodicidad) : 0)
                      - (formEmpleado.nomina_seguridad_social ? prorratearMes(sueldoElegido.valor_seguridad_social_mes, formEmpleado.periodicidad) : 0)
                    ) }} por ciclo completo, sin faltas ni bonos.
                  </p>
                </div>
              </div>
              <div class="flex gap-2.5 p-5 pt-2">
                <button @click="mostrarFormEmpleado = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
                <button
                  @click="guardarEmpleado" :disabled="guardandoEmpleado"
                  class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
                >
                  <IconoS v-if="guardandoEmpleado" class="w-3.5 h-3.5 text-white" />
                  {{ guardandoEmpleado ? 'Guardando...' : 'Guardar' }}
                </button>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </template>

    <!-- ═══════════ SUELDOS ═══════════ -->
    <template v-else-if="tab === 'sueldos'">
      <!-- Antes las horas extra y los aportes estaban debajo de todos los
           sueldos, donde nadie los encontraba: ahora viven en Ajustes (botón
           de arriba) y aquí queda el acceso, de primero. -->
      <button type="button" @click="abrirAjustesNomina"
        class="w-full mb-3 bg-white rounded-xl shadow-sm p-3.5 flex items-center gap-3 text-left">
        <span class="w-9 h-9 rounded-xl bg-gray-100 flex items-center justify-center shrink-0">
          <Cog6ToothIcon class="w-5 h-5 text-gray-600" />
        </span>
        <span class="min-w-0 flex-1">
          <span class="block text-sm font-semibold text-gray-800">Ajustes de nómina</span>
          <span class="block text-xs text-gray-400">Horas extra y recargos · aportes y prestaciones</span>
        </span>
        <ChevronRightIcon class="w-4 h-4 text-gray-300 shrink-0" />
      </button>

      <div class="flex items-center justify-between mb-3">
        <p class="text-xs text-gray-400">Se crean una vez y se reutilizan al dar de alta trabajadores.</p>
        <button
          @click="abrirNuevoSueldo"
          class="flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold px-3 py-2 rounded-xl hover:bg-blue-700 transition-colors shadow-sm shrink-0"
        >
          <PlusIcon class="w-4 h-4" /> Nuevo
        </button>
      </div>

      <div v-if="cargandoSueldos" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-blue-500" />
      </div>

      <div v-else class="rejilla">
        <div v-for="s in sueldosActivos" :key="s.id" class="bg-white rounded-xl shadow-sm p-4">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0 flex items-center gap-2.5">
              <div class="w-9 h-9 rounded-xl bg-blue-50 flex items-center justify-center shrink-0">
                <TagIcon class="w-5 h-5 text-blue-600" />
              </div>
              <div class="min-w-0">
                <p class="font-semibold text-sm text-gray-800 truncate">{{ s.nombre }}</p>
                <p class="text-xs text-gray-500 mt-0.5">
                  {{ formatoPesos(s.valor) }}/{{ s.unidad === 'hora' ? 'hora' : 'día' }}
                  <span v-if="s.unidad === 'hora'">({{ s.horas_dia }}h/día)</span>
                  <span v-if="Number(s.valor_auxilio_mes)" class="text-gray-400">· auxilio {{ formatoPesos(s.valor_auxilio_mes) }}/mes</span>
                  <span v-if="Number(s.valor_seguridad_social_mes)" class="text-gray-400">· seg. social {{ formatoPesos(s.valor_seguridad_social_mes) }}/mes</span>
                </p>
                <p class="text-[11px] text-gray-400 mt-0.5">
                  {{ resumenFrecuencias(s.valor, s.unidad, s.horas_dia) }}
                </p>
              </div>
            </div>
            <div class="flex items-center gap-1 shrink-0">
              <button @click="abrirEditarSueldo(s)" class="p-1.5 text-gray-300 hover:text-blue-600 transition-colors" aria-label="Editar">
                <PencilSquareIcon class="w-4 h-4" />
              </button>
              <button @click="borrarSueldo(s)" class="p-1.5 text-gray-300 hover:text-red-600 transition-colors" aria-label="Eliminar">
                <TrashIcon class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>

        <p v-if="!sueldosActivos.length" class="col-span-full text-center py-8 text-gray-400 text-sm">
          Todavía no hay sueldos creados. Crea uno para poder dar de alta trabajadores.
        </p>

        <template v-if="sueldosInactivos.length">
          <p class="col-span-full text-xs font-semibold text-gray-400 uppercase pt-2">Desactivados</p>
          <div v-for="s in sueldosInactivos" :key="s.id" class="bg-gray-50 rounded-xl p-4 flex items-center justify-between gap-2">
            <p class="text-sm text-gray-500 truncate">{{ s.nombre }}</p>
            <button @click="reactivarSueldo(s)" class="text-xs font-semibold text-blue-600 hover:text-blue-700 shrink-0">Reactivar</button>
          </div>
        </template>

      </div>

      <!-- Nuevo / editar sueldo -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
        >
          <div v-if="mostrarFormSueldo" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarFormSueldo = false">
            <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
              <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
                <div class="flex items-center gap-2.5">
                  <div class="w-9 h-9 rounded-xl bg-blue-50 flex items-center justify-center shrink-0">
                    <TagIcon class="w-5 h-5 text-blue-600" />
                  </div>
                  <p class="font-semibold text-gray-800">{{ editandoSueldo ? 'Editar sueldo' : 'Nuevo sueldo' }}</p>
                </div>
                <button @click="mostrarFormSueldo = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors">
                  <XMarkIcon class="w-5 h-5" />
                </button>
              </div>
              <div class="p-5 space-y-4">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Nombre *</label>
                  <input v-model="formSueldo.nombre" placeholder="Mínimo" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                  <p class="text-[11px] text-gray-400 mt-1">Este nombre es el que se elige después en cada trabajador.</p>
                </div>

                <div class="flex gap-2 bg-gray-100 rounded-xl p-1">
                  <button
                    type="button" @click="formSueldo.unidad = 'dia'"
                    :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', formSueldo.unidad === 'dia' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
                  >Por día</button>
                  <button
                    type="button" @click="formSueldo.unidad = 'hora'"
                    :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', formSueldo.unidad === 'hora' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
                  >Por hora</button>
                </div>

                <div class="grid gap-3" :class="formSueldo.unidad === 'hora' ? 'grid-cols-2' : 'grid-cols-1'">
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1.5">Valor por {{ formSueldo.unidad === 'hora' ? 'hora' : 'día' }}</label>
                    <InputPesos v-model="formSueldo.valor" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                  </div>
                  <div v-if="formSueldo.unidad === 'hora'">
                    <label class="block text-xs font-semibold text-gray-500 mb-1.5">Horas por día</label>
                    <input
                      v-numero="'decimal'"
                      v-model.number="formSueldo.horas_dia" type="number" step="0.5" min="0.5" max="24"
                      class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow"
                    />
                  </div>
                </div>
                <p class="text-[11px] text-gray-400 -mt-2">
                  = {{ resumenFrecuencias(formSueldo.valor, formSueldo.unidad, formSueldo.horas_dia) }}
                </p>

                <!-- Al mes, como lo publica el decreto. Se prorratea por los
                     días de cada ciclo: la quincena cobra la mitad. -->
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Auxilio de transporte al mes</label>
                  <InputPesos v-model="formSueldo.valor_auxilio_mes" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                  <p class="text-[11px] text-gray-400 mt-1">
                    Se <strong>suma</strong> al pago por los días trabajados
                    <template v-if="Number(formSueldo.valor_auxilio_mes)">
                      ({{ formatoPesos(prorratearMes(formSueldo.valor_auxilio_mes, 'quincenal')) }} la quincena,
                      {{ formatoPesos(Number(formSueldo.valor_auxilio_mes) / DIAS_MES) }} el día)</template>,
                    y es lo que se descuenta por un día de incapacidad. En la ficha de cada trabajador se apaga para quien no tiene derecho.
                  </p>
                </div>

                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Seguridad social al mes</label>
                  <InputPesos v-model="formSueldo.valor_seguridad_social_mes" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                  <p class="text-[11px] text-gray-400 mt-1">
                    Se <strong>descuenta</strong> del pago, prorrateado igual
                    <template v-if="Number(formSueldo.valor_seguridad_social_mes)">
                      ({{ formatoPesos(prorratearMes(formSueldo.valor_seguridad_social_mes, 'quincenal')) }} la quincena)</template>.
                    Déjalo en 0 si con este sueldo no se descuenta; a quien no aporte se le apaga en su ficha.
                  </p>
                </div>
                <p class="text-[11px] text-gray-400">
                  Las horas por día también se usan para descontar faltas parciales (media jornada, una cita médica).
                  Cambiar el valor mueve lo que todavía no se ha cobrado; lo ya pagado no se toca.
                </p>
              </div>
              <div class="flex gap-2.5 p-5 pt-2">
                <button @click="mostrarFormSueldo = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
                <button
                  @click="guardarSueldo" :disabled="guardandoSueldo"
                  class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
                >
                  <IconoS v-if="guardandoSueldo" class="w-3.5 h-3.5 text-white" />
                  {{ guardandoSueldo ? 'Guardando...' : 'Guardar' }}
                </button>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </template>

    <!-- ═══════════ BONOS ═══════════
         Se ven como el cuadro de Excel de la fábrica: de tanto a tanto,
         paga tanto. El que no llega al primer escalón no cobra. -->
    <template v-else-if="tab === 'bonos'">
      <div class="flex items-start justify-between gap-3 mb-3">
        <p class="text-sm text-gray-600 leading-snug">
          Bonos por producción: según cuánto produzca cada quien en el periodo, cobra lo que diga su cuadro.
        </p>
        <button
          @click="abrirNuevoBono"
          class="flex items-center gap-1.5 bg-purple-600 text-white text-sm font-semibold px-3.5 min-h-10 rounded-xl hover:bg-purple-700 transition-colors shadow-sm shrink-0"
        >
          <PlusIcon class="w-4 h-4" /> Nuevo bono
        </button>
      </div>

      <div v-if="cargandoBonos" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-purple-500" />
      </div>

      <div v-else class="rejilla">
        <div v-if="!bonosActivos.length" class="col-span-full text-center py-10 px-6 bg-white rounded-xl shadow-sm">
          <TrophyIcon class="w-10 h-10 text-purple-300 mx-auto mb-2" />
          <p class="text-sm text-gray-600">Todavía no hay bonos.</p>
          <p class="text-sm text-gray-500 mt-1">Crea uno con su cuadro y después asígnaselo en "Trabajadores" a quien aplique.</p>
        </div>

        <div v-for="b in bonosActivos" :key="b.id" class="bg-white rounded-xl shadow-sm overflow-hidden">
          <!-- Encabezado: qué es, desde cuánto paga, a cuántos aplica -->
          <button type="button" class="w-full p-4 flex items-start justify-between gap-3 text-left" @click="abrirBono(b)">
            <div class="min-w-0 flex items-start gap-3">
              <div class="w-10 h-10 rounded-xl bg-purple-50 flex items-center justify-center shrink-0">
                <TrophyIcon class="w-5 h-5 text-purple-600" />
              </div>
              <div class="min-w-0">
                <p class="font-semibold text-gray-800 truncate">{{ b.nombre }}</p>
                <p class="text-sm text-gray-600 mt-0.5">
                  Desde {{ formatoPesos(escalonesDe(b)[0]?.desde ?? b.tope) }} · {{ b.periodo_label.toLowerCase() }}
                </p>
                <p class="text-xs text-gray-500 mt-0.5">
                  {{ escalonesDe(b).length }} escalón{{ escalonesDe(b).length === 1 ? '' : 'es' }}
                  <template v-if="escalonesDe(b).length">
                    · paga de {{ formatoPesos(escalonesDe(b)[0].monto) }} a {{ formatoPesos(escalonesDe(b)[escalonesDe(b).length - 1].monto) }}
                  </template>
                  · {{ b.num_trabajadores }} trabajador{{ b.num_trabajadores === 1 ? '' : 'es' }}
                </p>
              </div>
            </div>
            <component :is="bonoAbierto === b.id ? ChevronUpIcon : ChevronDownIcon" class="w-5 h-5 text-gray-400 shrink-0 mt-1" aria-hidden="true" />
          </button>

          <!-- El cuadro, como en Excel, y la calculadora -->
          <div v-if="bonoAbierto === b.id" class="px-4 pb-4 border-t border-gray-100 pt-3 space-y-3">
            <p class="text-sm text-gray-600">
              Quien no llegue a <strong>{{ formatoPesos(escalonesDe(b)[0]?.desde ?? b.tope) }}</strong>
              {{ b.periodo === 'ciclo' ? 'en su ciclo de pago' : `en ${b.periodo === 'mensual' ? 'el mes' : 'el periodo'}` }}
              no cobra bono.
            </p>

            <div v-if="escalonesDe(b).length" class="rounded-xl border border-purple-100 overflow-hidden">
              <table class="w-full text-sm tabular-nums">
                <thead class="bg-purple-50 text-xs font-semibold text-purple-900">
                  <tr>
                    <th class="text-left px-3 py-2">Si produce</th>
                    <th class="text-right px-3 py-2">Cobra</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(m, i) in escalonesDe(b)" :key="i"
                    :class="['border-t border-purple-50', bonoPara(escalonesDe(b), simulaEnTarjeta[b.id]).escalon === i + 1 ? 'bg-amber-50' : '']"
                  >
                    <td class="px-3 py-2 text-gray-700">
                      {{ formatoPesos(m.desde) }}
                      <span class="text-gray-400">{{ m.hasta === null ? ' en adelante' : ' a ' }}</span>
                      <template v-if="m.hasta !== null">{{ formatoPesos(m.hasta) }}</template>
                    </td>
                    <td class="px-3 py-2 text-right font-semibold text-purple-800">{{ formatoPesos(m.monto) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <p v-else class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
              Este bono no tiene cuadro: nadie cobra nada. Edítalo para armarlo.
            </p>

            <!-- Para comprobarlo con un número de verdad -->
            <div v-if="escalonesDe(b).length" class="flex flex-wrap items-center gap-2 bg-gray-50 rounded-xl px-3 py-2.5">
              <label :for="`sim-${b.id}`" class="text-sm text-gray-700">Si produce</label>
              <InputPesos
                :id="`sim-${b.id}`" v-model="simulaEnTarjeta[b.id]" permite-vacio placeholder="947.000"
                class="w-36 rounded-lg border border-gray-300 px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500"
              />
              <span v-if="simulaEnTarjeta[b.id] !== '' && simulaEnTarjeta[b.id] != null" class="text-sm text-gray-700">
                → cobra <strong class="text-purple-800">{{ formatoPesos(bonoPara(escalonesDe(b), simulaEnTarjeta[b.id]).monto) }}</strong>
              </span>
            </div>

            <div class="flex gap-2 pt-1">
              <button
                @click="abrirEditarBono(b)"
                class="flex-1 min-h-11 flex items-center justify-center gap-1.5 rounded-xl border border-purple-200 text-purple-700 text-sm font-semibold hover:bg-purple-50"
              >
                <PencilSquareIcon class="w-4 h-4" aria-hidden="true" /> Editar cuadro
              </button>
              <button
                @click="borrarBono(b)"
                class="min-h-11 px-4 flex items-center justify-center gap-1.5 rounded-xl border border-gray-200 text-gray-600 text-sm font-medium hover:text-red-600 hover:border-red-200"
                :aria-label="`Eliminar ${b.nombre}`"
              >
                <TrashIcon class="w-4 h-4" aria-hidden="true" />
              </button>
            </div>
          </div>
        </div>

        <template v-if="bonosInactivos.length">
          <p class="col-span-full text-xs font-semibold text-gray-500 uppercase pt-2">Desactivados</p>
          <div v-for="b in bonosInactivos" :key="b.id" class="bg-gray-50 rounded-xl p-4 flex items-center justify-between gap-2">
            <p class="text-sm text-gray-600 truncate">{{ b.nombre }}</p>
            <button @click="reactivarBono(b)" class="text-sm font-semibold text-blue-600 hover:text-blue-700 shrink-0 min-h-10 px-2">Reactivar</button>
          </div>
        </template>
      </div>

      <!-- Nuevo / editar bono: el cuadro entero en un solo lugar -->
      <Teleport to="body">
        <Transition
          enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
        >
          <div v-if="mostrarFormBono" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarFormBono = false">
            <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full min-w-0 sm:max-w-xl max-h-[94dvh] flex flex-col overflow-hidden shadow-2xl">
              <div class="shrink-0 flex items-center justify-between gap-3 pl-5 pr-2 py-2 border-b border-gray-100">
                <div class="flex items-center gap-2.5 min-w-0">
                  <div class="w-9 h-9 rounded-xl bg-purple-50 flex items-center justify-center shrink-0">
                    <TrophyIcon class="w-5 h-5 text-purple-600" aria-hidden="true" />
                  </div>
                  <p class="font-semibold text-gray-800 truncate">{{ editandoBono ? 'Editar bono' : 'Nuevo bono' }}</p>
                </div>
                <button @click="mostrarFormBono = false" class="w-11 h-11 rounded-full flex items-center justify-center text-gray-500 hover:bg-gray-100" aria-label="Cerrar">
                  <XMarkIcon class="w-5 h-5" aria-hidden="true" />
                </button>
              </div>

              <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-5 py-5 space-y-6">
                <!-- 1. Qué es -->
                <div class="space-y-3">
                  <div>
                    <label for="bono-nombre" class="block text-sm font-medium text-gray-700 mb-1">Nombre</label>
                    <input
                      id="bono-nombre" v-model="formBono.nombre" placeholder="Ej. Bono taller" autocomplete="off"
                      class="w-full rounded-xl border border-gray-300 px-3.5 py-2.5 text-base text-gray-800 focus:outline-none focus:ring-2 focus:ring-purple-500"
                    />
                    <p class="text-xs text-gray-500 mt-1">Es el que se escoge después en cada trabajador.</p>
                  </div>
                  <div>
                    <label for="bono-periodo" class="block text-sm font-medium text-gray-700 mb-1">¿Cada cuánto se mide lo producido?</label>
                    <select
                      id="bono-periodo" v-model="formBono.periodo"
                      class="w-full rounded-xl border border-gray-300 px-3.5 py-2.5 text-base text-gray-800 focus:outline-none focus:ring-2 focus:ring-purple-500"
                    >
                      <option v-for="op in PERIODOS_BONO" :key="op.value" :value="op.value">{{ op.label }}</option>
                    </select>
                    <p class="text-xs text-gray-500 mt-1">
                      <template v-if="formBono.periodo === 'ciclo'">Sobre el ciclo de pago de cada quien (al quincenal, por quincena).</template>
                      <template v-else>Se mide todo {{ formBono.periodo === 'mensual' ? 'el mes' : 'el periodo' }} y se paga una sola vez, en el pago que lo cierra.</template>
                    </p>
                  </div>
                </div>

                <!-- 2. Armar el cuadro solo -->
                <div class="rounded-2xl bg-purple-50/70 border border-purple-100 p-4 space-y-3">
                  <div>
                    <p class="text-sm font-semibold text-purple-900">Armar el cuadro</p>
                    <p class="text-xs text-purple-900/70">Pon cómo crece y se llenan los escalones solos. Después puedes corregir cualquiera.</p>
                  </div>
                  <div class="grid grid-cols-2 gap-2.5">
                    <div>
                      <label for="gen-inicio" class="block text-xs font-medium text-gray-700 mb-1">Empieza a pagar desde</label>
                      <InputPesos id="gen-inicio" v-model="generador.inicio" class="w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500" />
                    </div>
                    <div>
                      <label for="gen-paso" class="block text-xs font-medium text-gray-700 mb-1">Cada escalón es de</label>
                      <InputPesos id="gen-paso" v-model="generador.paso" class="w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500" />
                    </div>
                    <div>
                      <label for="gen-primero" class="block text-xs font-medium text-gray-700 mb-1">El primero paga</label>
                      <InputPesos id="gen-primero" v-model="generador.primero" class="w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500" />
                    </div>
                    <div>
                      <label for="gen-sube" class="block text-xs font-medium text-gray-700 mb-1">Cada escalón sube</label>
                      <InputPesos id="gen-sube" v-model="generador.sube" class="w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500" />
                    </div>
                    <div>
                      <label for="gen-escalones" class="block text-xs font-medium text-gray-700 mb-1">Cuántos escalones</label>
                      <input
                        v-numero="'entero'"
                        id="gen-escalones" v-model.number="generador.escalones" type="number" min="1" max="60"
                        class="w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500"
                      />
                    </div>
                    <div class="flex items-end">
                      <button
                        type="button" @click="armarCuadro"
                        class="w-full min-h-11 rounded-lg bg-purple-600 text-white text-sm font-semibold hover:bg-purple-700"
                      >{{ formBono.filas.length ? 'Volver a armar' : 'Armar cuadro' }}</button>
                    </div>
                  </div>
                </div>

                <!-- 3. El cuadro, editable -->
                <div class="space-y-2">
                  <p class="text-sm font-semibold text-gray-800">El cuadro</p>
                  <p v-if="!formBono.filas.length" class="text-sm text-gray-500">
                    Todavía no hay escalones. Ármalo arriba o agrégalos uno por uno.
                  </p>
                  <div v-else class="rounded-xl border border-gray-200 overflow-hidden">
                    <div class="grid grid-cols-[1fr_1fr_1fr_2.5rem] gap-1.5 px-2 py-2 bg-gray-50 text-xs font-semibold text-gray-600">
                      <span>Desde</span><span>Hasta</span><span>Paga</span><span class="sr-only">Quitar</span>
                    </div>
                    <div
                      v-for="(f, i) in formBono.filas" :key="i"
                      class="grid grid-cols-[1fr_1fr_1fr_2.5rem] gap-1.5 items-center px-2 py-1.5 border-t border-gray-100"
                    >
                      <InputPesos v-model="f.desde" :aria-label="`Escalón ${i + 1}: desde`" class="w-full min-w-0 rounded-lg border border-gray-300 px-2 py-1.5 text-base tabular-nums focus:outline-none focus:ring-2 focus:ring-purple-500" />
                      <span
                        v-if="formBono.abiertoArriba && i === formBono.filas.length - 1"
                        class="text-sm text-gray-500 px-1"
                      >en adelante</span>
                      <InputPesos v-else v-model="f.hasta" permite-vacio :aria-label="`Escalón ${i + 1}: hasta`" class="w-full min-w-0 rounded-lg border border-gray-300 px-2 py-1.5 text-base tabular-nums focus:outline-none focus:ring-2 focus:ring-purple-500" />
                      <InputPesos v-model="f.monto" :aria-label="`Escalón ${i + 1}: paga`" class="w-full min-w-0 rounded-lg border border-purple-300 bg-purple-50/40 px-2 py-1.5 text-base font-semibold text-purple-900 tabular-nums focus:outline-none focus:ring-2 focus:ring-purple-500" />
                      <button
                        type="button" @click="quitarFila(i)"
                        class="w-10 h-10 flex items-center justify-center rounded-lg text-gray-400 hover:text-red-600 hover:bg-red-50"
                        :aria-label="`Quitar escalón ${i + 1}`"
                      ><XMarkIcon class="w-4 h-4" aria-hidden="true" /></button>
                    </div>
                  </div>
                  <button
                    type="button" @click="agregarFila"
                    class="w-full min-h-11 flex items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-gray-300 text-gray-600 text-sm font-medium hover:border-purple-300 hover:text-purple-700"
                  >
                    <PlusIcon class="w-4 h-4" aria-hidden="true" /> Agregar escalón
                  </button>

                  <label class="flex items-start gap-3 rounded-xl border border-gray-200 p-3 cursor-pointer">
                    <input type="checkbox" v-model="formBono.abiertoArriba" class="mt-0.5 w-5 h-5 shrink-0 rounded border-gray-300 text-purple-600 focus:ring-purple-500" />
                    <span>
                      <span class="block text-sm font-medium text-gray-800">Por encima del último escalón sigue pagando lo mismo</span>
                      <span class="block text-xs text-gray-500">
                        Si se apaga, quien produzca más que el último "hasta" no cobra bono.
                      </span>
                    </span>
                  </label>

                  <!-- Lo que está mal, antes de guardar -->
                  <ul v-if="formBono.filas.length && problemasCuadro.length" class="text-sm text-amber-900 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2 space-y-0.5" aria-live="polite">
                    <li v-for="p in problemasCuadro" :key="p">• {{ p }}</li>
                  </ul>
                </div>

                <!-- 4. Probarlo -->
                <div v-if="escalonesBono.length" class="flex flex-wrap items-center gap-2 bg-gray-50 rounded-xl px-3 py-3">
                  <label for="bono-simula" class="text-sm text-gray-700">Probar: si produce</label>
                  <InputPesos
                    id="bono-simula" v-model="simulaProduccion" permite-vacio placeholder="947.000"
                    class="w-36 rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-base focus:outline-none focus:ring-2 focus:ring-purple-500"
                  />
                  <span v-if="simulaProduccion !== '' && simulaProduccion != null" class="text-sm text-gray-700" aria-live="polite">
                    → cobra <strong class="text-purple-800">{{ formatoPesos(resultadoSimulado.monto) }}</strong>
                    <span v-if="resultadoSimulado.escalon" class="text-gray-500"> (escalón {{ resultadoSimulado.escalon }})</span>
                    <span v-else class="text-gray-500"> (no llega)</span>
                  </span>
                </div>
              </div>

              <div class="shrink-0 flex gap-2.5 px-5 pt-3 pb-[max(1rem,env(safe-area-inset-bottom))] border-t border-gray-100">
                <button @click="mostrarFormBono = false" class="flex-1 min-h-12 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl hover:bg-gray-200">Cancelar</button>
                <button
                  @click="guardarBono" :disabled="guardandoBono"
                  class="flex-1 min-h-12 bg-purple-600 text-white text-sm font-semibold rounded-xl hover:bg-purple-700 disabled:opacity-50 flex items-center justify-center gap-1.5"
                >
                  <IconoS v-if="guardandoBono" class="w-3.5 h-3.5 text-white" />
                  {{ guardandoBono ? 'Guardando…' : 'Guardar bono' }}
                </button>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </template>

    <!-- ═══════════ NOVEDADES: producción, faltas y ajustes ═══════════ -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="mostrarNovedades" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarNovedades = false">
          <div data-hoja-novedades class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
            <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
              <div class="flex items-center gap-2.5 min-w-0">
                <div class="w-9 h-9 rounded-xl bg-amber-50 flex items-center justify-center shrink-0">
                  <CalendarIcon class="w-5 h-5 text-amber-600" />
                </div>
                <p class="font-semibold text-gray-800 truncate">{{ empleadoNovedades?.nombre }}</p>
              </div>
              <button @click="mostrarNovedades = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="px-5 pt-4">
              <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
                <button
                  v-if="empleadoNovedades?.nomina_bonificacion_id"
                  type="button" @click="novedadTab = 'produccion'"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', novedadTab === 'produccion' ? 'bg-white text-purple-600 shadow-sm' : 'text-gray-500']"
                >Producción</button>
                <button
                  type="button" @click="novedadTab = 'falta'"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', novedadTab === 'falta' ? 'bg-white text-amber-600 shadow-sm' : 'text-gray-500']"
                >Falta</button>
                <button
                  type="button" @click="novedadTab = 'incapacidad'"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', novedadTab === 'incapacidad' ? 'bg-white text-teal-600 shadow-sm' : 'text-gray-500']"
                >Incapacidad</button>
                <button
                  type="button" @click="novedadTab = 'horas'"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 whitespace-nowrap transition-colors', novedadTab === 'horas' ? 'bg-white text-indigo-600 shadow-sm' : 'text-gray-500']"
                >Horas extra</button>
                <button
                  type="button" @click="novedadTab = 'ajuste'"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', novedadTab === 'ajuste' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
                >Bono</button>
              </div>
            </div>

            <!-- Registrar producción -->
            <div v-if="novedadTab === 'produccion'" class="p-5 space-y-4 border-b border-gray-100">
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Qué hizo? *</label>
                <input v-model="formProduccion.concepto" placeholder="Mesa de comedor, silla blanca, base cama redonda..." class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
              </div>
              <div class="grid grid-cols-3 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Fecha</label>
                  <input v-model="formProduccion.fecha" type="date" class="w-full rounded-xl border border-gray-200 px-2.5 py-2.5 text-xs text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">C/u</label>
                  <InputPesos v-model="formProduccion.valor_unitario" class="w-full rounded-xl border border-gray-200 px-2.5 py-2.5 text-xs text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Cantidad</label>
                  <input
                    v-numero="'entero'"
                    v-model.number="formProduccion.cantidad" type="number" step="1" min="1"
                    class="w-full rounded-xl border border-gray-200 px-2.5 py-2.5 text-xs text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow"
                  />
                </div>
              </div>
              <p class="text-xs text-gray-500 -mt-2">
                Suma <span class="font-bold text-purple-600">{{ formatoPesos(totalProduccionForm) }}</span>
                a la producción del ciclo.
              </p>
              <button
                @click="guardarProduccion" :disabled="guardandoNovedad"
                class="w-full bg-purple-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-purple-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="guardandoNovedad" class="w-3.5 h-3.5 text-white" />
                <WrenchScrewdriverIcon v-else class="w-4 h-4" />
                {{ guardandoNovedad ? 'Registrando...' : 'Registrar producción' }}
              </button>
            </div>

            <!-- Registrar falta -->
            <div v-else-if="novedadTab === 'falta'" class="p-5 space-y-4 border-b border-gray-100">
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Desde *</label>
                  <input v-model="formFalta.fecha_inicio" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Hasta</label>
                  <input v-model="formFalta.fecha_fin" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
              </div>
              <p class="text-[11px] text-gray-400 -mt-2">
                Deja "Hasta" vacío si es un solo día. Puede ser una fecha futura: si avisa que va a faltar la quincena
                que viene, se descuenta sola cuando esa quincena se pague.
              </p>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Horas que faltó</label>
                  <input
                    v-numero="'decimal'"
                    v-model.number="formFalta.horas" type="number" step="0.5" min="0.5" max="24"
                    class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow"
                  />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Motivo</label>
                  <input v-model="formFalta.motivo" placeholder="Cita médica..." class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
              </div>
              <p class="text-[11px] text-gray-400 -mt-2">
                Jornada completa: {{ empleadoNovedades?.horas_dia_efectivo }}h.
                Se descuentan {{ formatoPesos((Number(formFalta.horas) || 0) * (Number(empleadoNovedades?.valor_hora_efectivo) || 0)) }} por cada día del rango.
              </p>
              <button
                @click="guardarFalta" :disabled="guardandoNovedad"
                class="w-full bg-amber-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-amber-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="guardandoNovedad" class="w-3.5 h-3.5 text-white" />
                {{ guardandoNovedad ? 'Registrando...' : 'Registrar falta' }}
              </button>
            </div>

            <!-- Registrar incapacidad -->
            <div v-else-if="novedadTab === 'incapacidad'" class="p-5 space-y-4 border-b border-gray-100">
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Desde *</label>
                  <input v-model="formIncapacidad.fecha_inicio" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Hasta</label>
                  <input v-model="formIncapacidad.fecha_fin" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
              </div>
              <p class="text-[11px] text-gray-400 -mt-2">
                Deja "Hasta" vacío si es un solo día. Cada día cae en el ciclo que le toque, igual que una falta.
              </p>
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">Motivo</label>
                <input v-model="formIncapacidad.motivo" placeholder="Incapacidad EPS, accidente..." class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
              </div>
              <p class="text-[11px] text-teal-700 bg-teal-50 rounded-lg px-2.5 py-2 -mt-1">
                El día se paga completo. Solo se descuenta el auxilio de transporte:
                <span class="font-semibold">−{{ formatoPesos(empleadoNovedades?.valor_auxilio_dia_efectivo || 0) }} por día</span>.
                <template v-if="!(empleadoNovedades?.valor_auxilio_dia_efectivo)">
                  Este sueldo no tiene auxilio configurado, así que no se descuenta nada.
                </template>
              </p>
              <button
                @click="guardarIncapacidad" :disabled="guardandoNovedad"
                class="w-full bg-teal-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-teal-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="guardandoNovedad" class="w-3.5 h-3.5 text-white" />
                {{ guardandoNovedad ? 'Registrando...' : 'Registrar incapacidad' }}
              </button>
            </div>

            <!-- Registrar horas extra o recargo -->
            <div v-else-if="novedadTab === 'horas'" class="p-5 space-y-4 border-b border-gray-100">
              <div v-if="editandoHoraExtra" class="flex items-center justify-between gap-2 text-xs text-indigo-700 border border-indigo-200 rounded-lg px-3 py-2">
                <span class="font-semibold">Corrigiendo horas anotadas</span>
                <button type="button" @click="cancelarCorreccionHoraExtra" class="font-semibold text-gray-500">Cancelar</button>
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">Tipo *</label>
                <select v-model="formHoraExtra.tipo_id" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow">
                  <option v-for="t in tiposHoraExtra" :key="t.id" :value="t.id">{{ t.nombre }} · {{ textoTipoHoraExtra(t) }}</option>
                </select>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Fecha *</label>
                  <input v-model="formHoraExtra.fecha" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Horas *</label>
                  <input
                    v-numero="'decimal'"
                    v-model.number="formHoraExtra.horas" type="number" step="0.25" min="0.25" max="24"
                    class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow"
                  />
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">Nota</label>
                <input v-model="formHoraExtra.nota" placeholder="Entrega de la cama Bali, inventario..." class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
              </div>
              <p v-if="tipoHoraExtraElegido" class="text-xs text-gray-500 -mt-1">
                {{ formHoraExtra.horas || 0 }} h × {{ formatoPesos(empleadoNovedades?.valor_hora_efectivo || 0) }}
                × {{ tipoHoraExtraElegido.calculo === 'recargo' ? (tipoHoraExtraElegido.porcentaje / 100).toLocaleString('es-CO') : (1 + tipoHoraExtraElegido.porcentaje / 100).toLocaleString('es-CO') }}
                = <span class="font-bold text-indigo-600">{{ formatoPesos(valorHoraExtraForm) }}</span>
              </p>
              <p class="text-[11px] text-gray-400 -mt-2">
                <template v-if="tipoHoraExtraElegido?.calculo === 'recargo'">La hora ya va en el sueldo: solo se suma el recargo. </template>
                Entra en el ciclo de esa fecha y cuenta como salario (aportes, prima y cesantías). El valor final sale con el sueldo del ciclo.
                Tope de ley: 2 al día y 12 a la semana (se avisa, no se frena).
              </p>
              <button
                @click="guardarHoraExtra" :disabled="guardandoNovedad || !tiposHoraExtra.length"
                class="w-full bg-indigo-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-indigo-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="guardandoNovedad" class="w-3.5 h-3.5 text-white" />
                <ClockIcon v-else class="w-4 h-4" />
                {{ guardandoNovedad ? 'Guardando...' : (editandoHoraExtra ? 'Guardar cambios' : 'Registrar horas extra') }}
              </button>

              <!-- Los tipos y sus porcentajes, aquí mismo: si el cálculo no cuadra se
                   corrige sin salir de Novedades (es el mismo panel de Sueldos). -->
              <TiposHoraExtraConfig
                class="border border-gray-100 shadow-none"
                subtitulo="¿El cálculo no cuadra? Cambia el % o cómo se calcula"
                @guardado="alCambiarTiposHoraExtra"
              />
            </div>

            <!-- Registrar bono o descuento -->
            <div v-else class="p-5 space-y-4 border-b border-gray-100">
              <div class="flex gap-2 bg-gray-100 rounded-xl p-1">
                <button
                  type="button" @click="formAjuste.signo = 1"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', formAjuste.signo === 1 ? 'bg-white text-green-600 shadow-sm' : 'text-gray-500']"
                >Bono (suma)</button>
                <button
                  type="button" @click="formAjuste.signo = -1"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', formAjuste.signo === -1 ? 'bg-white text-red-600 shadow-sm' : 'text-gray-500']"
                >Descuento (resta)</button>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Fecha *</label>
                  <input v-model="formAjuste.fecha" type="date" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-500 mb-1.5">Valor</label>
                  <InputPesos v-model="formAjuste.monto" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">Concepto *</label>
                <input v-model="formAjuste.nombre" :placeholder="formAjuste.signo === 1 ? 'Bonificación, auxilio...' : 'Herramienta, daño...'" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-shadow" />
                <div class="flex flex-wrap gap-1.5 mt-1.5">
                  <button
                    v-for="c in (formAjuste.signo === 1 ? CONCEPTOS_BONO : CONCEPTOS_DESCUENTO)" :key="c"
                    type="button" @click="formAjuste.nombre = c"
                    class="text-[11px] font-medium text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors"
                  >{{ c }}</button>
                  <button v-if="formAjuste.signo === 1" type="button" @click="irAHorasExtra"
                    class="text-[11px] font-medium text-indigo-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors"
                  >Hora extra o recargo → Horas extra</button>
                  <button v-if="formAjuste.signo !== 1" type="button" @click="irAAdelanto"
                    class="text-[11px] font-medium text-green-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors"
                  >Anticipo → Adelanto de sueldo</button>
                  <button v-if="formAjuste.signo !== 1" type="button" @click="irAPrestamos"
                    class="text-[11px] font-medium text-purple-700 bg-gray-100 hover:bg-gray-200 rounded-full px-2.5 py-1 transition-colors"
                  >Préstamo → Préstamos</button>
                </div>
              </div>
              <div v-if="ajusteEsHoraExtra" class="text-[11px] text-amber-700 border border-amber-200 rounded-lg px-3 py-2">
                Las horas extra y los recargos se anotan en <strong>Horas extra</strong>, por horas: el sistema saca el valor
                del sueldo y cuentan como salario para aportes y prestaciones.
                <button type="button" @click="irAHorasExtra" class="block mt-1 font-semibold text-indigo-700">Ir a Horas extra →</button>
              </div>
              <div v-else-if="ajusteVaAOtroLado === 'adelanto'" class="text-[11px] text-amber-700 border border-amber-200 rounded-lg px-3 py-2">
                Un anticipo se registra en <strong>Adelanto de sueldo</strong>, no como descuento: así se descuenta solo
                el día de pago y Finanzas no ve la nómina más barata.
                <button type="button" @click="irAAdelanto" class="block mt-1 font-semibold text-green-700">Ir a Adelanto de sueldo →</button>
              </div>
              <div v-else-if="ajusteVaAOtroLado === 'prestamo'" class="text-[11px] text-amber-700 border border-amber-200 rounded-lg px-3 py-2">
                Un préstamo se registra en <strong>Préstamos</strong>, no como descuento: ahí se descuenta solo por cuotas,
                se ve cuánto debe y Finanzas no ve la nómina más barata.
                <button type="button" @click="irAPrestamos" class="block mt-1 font-semibold text-purple-700">Ir a Préstamos →</button>
              </div>
              <p class="text-[11px] text-gray-400">
                Entra en el ciclo que contenga esa fecha, igual que una falta.
              </p>
              <button
                @click="guardarAjuste" :disabled="guardandoNovedad || !!ajusteVaAOtroLado || ajusteEsHoraExtra"
                :class="['w-full text-white text-sm font-semibold rounded-xl px-4 py-2.5 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5', formAjuste.signo === 1 ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700']"
              >
                <IconoS v-if="guardandoNovedad" class="w-3.5 h-3.5 text-white" />
                {{ guardandoNovedad ? 'Registrando...' : (formAjuste.signo === 1 ? 'Registrar bono' : 'Registrar descuento') }}
              </button>
            </div>

            <!-- Historial -->
            <div class="p-5 space-y-2.5">
              <p class="text-xs font-semibold text-gray-500 uppercase">Historial</p>

              <div v-if="cargandoHistorial" class="flex justify-center py-8">
                <IconoS class="w-8 h-8 text-amber-500" />
              </div>

              <template v-else>
                <p v-if="!historialFaltas.length && !historialIncapacidades.length && !historialAjustes.length && !historialProd.length && !historialHorasExtra.length" class="text-center py-6 text-gray-400 text-sm">
                  Sin producción, faltas, horas extra ni ajustes registrados todavía.
                </p>

                <div v-for="h in historialHorasExtra" :key="'h' + h.id" class="bg-gray-50 rounded-xl px-3.5 py-3">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800">{{ h.tipo }} · {{ formatoFecha(h.fecha) }} · {{ h.horas }}h</p>
                      <p class="text-xs text-gray-500 mt-0.5">
                        {{ formatoPesos(h.valor_hora) }}/hora · {{ h.calculo === 'recargo' ? `recargo ${h.porcentaje} %` : `+${h.porcentaje} %` }}
                      </p>
                      <p v-if="h.nota" class="text-xs text-gray-500 italic mt-0.5">{{ h.nota }}</p>
                      <p class="text-[11px] text-gray-400 mt-1">Registrada el {{ formatoFechaHora(h.registrada_en) }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1 shrink-0">
                      <p class="text-sm font-semibold text-indigo-600">+{{ formatoPesos(h.monto) }}</p>
                      <div v-if="!h.pagada" class="flex items-center gap-2">
                        <button @click="corregirHoraExtra(h)" class="text-gray-300 hover:text-indigo-600 transition-colors" aria-label="Corregir horas extra">
                          <PencilSquareIcon class="w-4 h-4" />
                        </button>
                        <button @click="quitarHoraExtra(h.id)" class="text-gray-300 hover:text-red-600 transition-colors" aria-label="Quitar horas extra">
                          <XMarkIcon class="w-4 h-4" />
                        </button>
                      </div>
                    </div>
                  </div>
                  <p class="text-[11px] font-semibold mt-1.5" :class="h.pagada ? 'text-green-600' : 'text-indigo-500'">
                    {{ h.pagada ? `Ya pagada · ${h.ciclo}` : `Se paga en: ${h.ciclo}` }}
                  </p>
                </div>

                <div v-for="p in historialProd" :key="'p' + p.id" class="bg-purple-50/60 rounded-xl px-3.5 py-3">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800 truncate">
                        {{ p.concepto }}<span v-if="p.cantidad !== 1" class="text-gray-500"> × {{ p.cantidad }}</span>
                      </p>
                      <p class="text-xs text-gray-500 mt-0.5">
                        {{ formatoFecha(p.fecha) }} · {{ formatoPesos(p.valor_unitario) }} c/u
                      </p>
                      <p class="text-[11px] text-gray-400 mt-1">Registrada el {{ formatoFechaHora(p.registrada_en) }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1 shrink-0">
                      <p class="text-sm font-semibold text-purple-600">{{ formatoPesos(p.total) }}</p>
                      <button v-if="!p.pagada" @click="quitarProduccion(p.id)" class="text-gray-300 hover:text-red-600 transition-colors">
                        <XMarkIcon class="w-4 h-4" />
                      </button>
                    </div>
                  </div>
                  <p class="text-[11px] font-semibold mt-1.5" :class="p.pagada ? 'text-green-600' : 'text-purple-500'">
                    {{ p.pagada ? `Ya pagada · ${p.ciclo}` : `Suma en: ${p.ciclo}` }}
                  </p>
                </div>

                <div v-for="a in historialFaltas" :key="'f' + a.id" class="bg-amber-50/60 rounded-xl px-3.5 py-3">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800">Falta · {{ formatoFecha(a.fecha) }} · {{ a.horas }}h</p>
                      <p v-if="a.motivo" class="text-xs text-gray-500 italic mt-0.5">{{ a.motivo }}</p>
                      <p class="text-[11px] text-gray-400 mt-1">Registrada el {{ formatoFechaHora(a.registrada_en) }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1 shrink-0">
                      <p class="text-sm font-semibold text-red-600">−{{ formatoPesos(a.monto) }}</p>
                      <button v-if="!a.pagada" @click="quitarFalta(a.id)" class="text-gray-300 hover:text-red-600 transition-colors">
                        <XMarkIcon class="w-4 h-4" />
                      </button>
                    </div>
                  </div>
                  <p class="text-[11px] font-semibold mt-1.5" :class="a.pagada ? 'text-green-600' : 'text-blue-500'">
                    {{ a.pagada ? `Ya descontada · ${a.ciclo}` : `Se descuenta en: ${a.ciclo}` }}
                  </p>
                </div>

                <div v-for="a in historialIncapacidades" :key="'i' + a.id" class="bg-teal-50/70 rounded-xl px-3.5 py-3">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800">Incapacidad · {{ formatoFecha(a.fecha) }}</p>
                      <p v-if="a.motivo" class="text-xs text-gray-500 italic mt-0.5">{{ a.motivo }}</p>
                      <p class="text-[11px] text-gray-400 mt-1">Registrada el {{ formatoFechaHora(a.registrada_en) }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1 shrink-0">
                      <p class="text-sm font-semibold text-red-600">−{{ formatoPesos(a.monto) }}</p>
                      <button v-if="!a.pagada" @click="quitarFalta(a.id)" class="text-gray-300 hover:text-red-600 transition-colors">
                        <XMarkIcon class="w-4 h-4" />
                      </button>
                    </div>
                  </div>
                  <p class="text-[11px] text-gray-500 mt-1">Solo auxilio de transporte — el día se paga completo.</p>
                  <p class="text-[11px] font-semibold mt-1" :class="a.pagada ? 'text-green-600' : 'text-blue-500'">
                    {{ a.pagada ? `Ya descontada · ${a.ciclo}` : `Se descuenta en: ${a.ciclo}` }}
                  </p>
                </div>

                <div v-for="a in historialAjustes" :key="'a' + a.id" class="bg-gray-50 rounded-xl px-3.5 py-3">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800 truncate">{{ a.nombre }}</p>
                      <p class="text-xs text-gray-500 mt-0.5">{{ formatoFecha(a.fecha) }}</p>
                      <p class="text-[11px] text-gray-400 mt-1">Registrado el {{ formatoFechaHora(a.registrado_en) }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-1 shrink-0">
                      <p class="text-sm font-semibold" :class="a.monto >= 0 ? 'text-green-600' : 'text-red-600'">
                        {{ a.monto >= 0 ? '+' : '' }}{{ formatoPesos(a.monto) }}
                      </p>
                      <button v-if="!a.pagado" @click="quitarAjuste(a.id)" class="text-gray-300 hover:text-red-600 transition-colors">
                        <XMarkIcon class="w-4 h-4" />
                      </button>
                    </div>
                  </div>
                  <p v-if="a.pagado" class="text-[11px] font-semibold text-green-600 mt-1.5">Ya pagado · {{ a.ciclo }}</p>
                </div>
              </template>
            </div>

            <div class="flex gap-2.5 p-5 pt-2">
              <button @click="mostrarNovedades = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cerrar</button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- ═══════════ HISTORIAL DE PAGOS ═══════════ -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="mostrarHistorial" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarHistorial = false">
          <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
            <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
              <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-green-50 flex items-center justify-center shrink-0">
                  <ClockIcon class="w-5 h-5 text-green-600" />
                </div>
                <p class="font-semibold text-gray-800">Pagos hechos</p>
              </div>
              <button @click="mostrarHistorial = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-2.5">
              <div v-if="cargandoHistorial2" class="flex justify-center py-8">
                <IconoS class="w-8 h-8 text-green-500" />
              </div>

              <p v-else-if="!historial.length" class="text-center py-8 text-gray-400 text-sm">Todavía no se ha pagado nada.</p>

              <div v-else v-for="p in historial" :key="p.id" class="bg-gray-50 rounded-xl px-3.5 py-3">
                <div class="flex items-start justify-between gap-2">
                  <div class="min-w-0">
                    <p class="text-sm font-semibold text-gray-800 truncate">{{ p.empleado_nombre }}</p>
                    <p class="text-xs text-gray-500 mt-0.5">{{ p.nombre }} · {{ p.periodicidad_label }}</p>
                    <p class="text-[11px] text-gray-400 mt-0.5">
                      {{ p.dias }} días × {{ formatoPesos(p.valor_dia) }}
                      <span v-if="p.descuento_faltas">· −{{ formatoPesos(p.descuento_faltas) }} faltas</span>
                      <span v-if="p.auxilio_transporte">· +{{ formatoPesos(p.auxilio_transporte) }} auxilio</span>
                      <span v-if="p.descuento_incapacidad">· −{{ formatoPesos(p.descuento_incapacidad) }} incap.</span>
                      <span v-if="p.descuento_seguridad_social">· −{{ formatoPesos(p.descuento_seguridad_social) }} seg. social</span>
                      <span v-if="p.total_ajustes">· {{ p.total_ajustes > 0 ? '+' : '' }}{{ formatoPesos(p.total_ajustes) }} ajustes</span>
                      <span v-if="p.bonificacion">· +{{ formatoPesos(p.bonificacion) }} bono</span>
                      <span v-if="p.horas_extra">· +{{ formatoPesos(p.horas_extra) }} horas extra</span>
                    </p>
                    <p v-if="p.horas_extra_detalle?.length" class="text-[10px] text-gray-400 mt-0.5">
                      {{ p.horas_extra_detalle.map(h => `${h.tipo} ${h.horas}h`).join(' · ') }}
                    </p>
                    <p v-if="p.bonificacion_nombre" class="text-[11px] text-purple-500 mt-0.5">{{ p.bonificacion_nombre }}</p>
                    <p v-if="p.bonificacion_detalle" class="text-[10px] text-gray-400 mt-0.5">{{ p.bonificacion_detalle }}</p>
                    <p v-if="p.dias_vacaciones" class="text-[11px] text-blue-600 mt-0.5">{{ p.dias_vacaciones }} días de vacaciones en este ciclo</p>
                    <p v-if="p.adelantos" class="text-[11px] text-purple-600 mt-0.5">
                      Se le adelantaron {{ formatoPesos(p.adelantos) }} · ese día se le entregaron {{ formatoPesos(p.a_entregar) }}
                    </p>
                    <p class="text-[11px] text-gray-400 mt-1">Pagado el {{ formatoFechaHora(p.pagado_at) }}</p>
                    <CostoEmpleadorDetalle :costo="p.costo_empleador" class="mt-2 bg-white" />
                  </div>
                  <div class="flex flex-col items-end gap-1.5 shrink-0">
                    <p class="font-bold text-sm text-gray-800">{{ formatoPesos(p.total) }}</p>
                    <button @click="desprendible(p)" :disabled="bajandoDesprendible === p.id" class="text-[11px] font-semibold text-blue-600 transition-colors flex items-center gap-1 disabled:opacity-50">
                      <DocumentTextIcon class="w-3 h-3" /> {{ bajandoDesprendible === p.id ? 'Haciendo…' : 'Desprendible' }}
                    </button>
                    <button @click="deshacer(p)" class="text-[11px] text-gray-400 hover:text-red-600 transition-colors flex items-center gap-1">
                      <ArrowUturnLeftIcon class="w-3 h-3" /> Deshacer
                    </button>
                  </div>
                </div>
              </div>
            </div>

            <div class="flex gap-2.5 p-5 pt-2">
              <button @click="mostrarHistorial = false" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cerrar</button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Adelanto de sueldo -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="modalAdelanto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center"
          @click.self="modalAdelanto = false">
          <div class="absolute inset-0 bg-black/40" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto">
            <div class="sticky top-0 bg-white/95 backdrop-blur-sm px-5 py-4 border-b border-gray-100 flex items-start justify-between gap-3">
              <div>
                <h3 class="text-lg font-bold text-gray-800">Adelanto de sueldo</h3>
                <p class="text-xs text-gray-500 mt-0.5">{{ empAdelanto?.nombre }}</p>
              </div>
              <button @click="modalAdelanto = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:bg-gray-100 shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div v-if="cargandoAdelanto || !resumenAdelanto" class="flex justify-center py-10">
              <IconoS class="w-8 h-8 text-green-500" />
            </div>
            <div v-else class="p-5 space-y-4">
              <div class="bg-gray-50 rounded-xl p-3 space-y-1.5 text-xs">
                <p class="text-[11px] font-semibold text-gray-400 uppercase">{{ resumenAdelanto.ciclo.nombre }}</p>
                <div class="flex justify-between gap-2">
                  <span class="text-gray-500">Lleva ganado hoy ({{ resumenAdelanto.ciclo.dias_hoy }} días)</span>
                  <span class="font-medium text-gray-700">{{ formatoPesos(resumenAdelanto.ciclo.ganado_hoy) }}</span>
                </div>
                <div v-if="resumenAdelanto.ciclo_en_curso" class="flex justify-between gap-2">
                  <span class="text-gray-500">El ciclo completo</span>
                  <span class="font-medium text-gray-700">{{ formatoPesos(resumenAdelanto.ciclo_en_curso) }}</span>
                </div>
                <div v-if="resumenAdelanto.sin_pagar" class="flex justify-between gap-2">
                  <span class="text-amber-700">Ciclos cerrados sin pagar</span>
                  <span class="font-medium text-amber-700">{{ formatoPesos(resumenAdelanto.sin_pagar) }}</span>
                </div>
                <div v-if="resumenAdelanto.adelantado" class="flex justify-between gap-2">
                  <span class="text-purple-700">Ya se le adelantó</span>
                  <span class="font-medium text-purple-700">−{{ formatoPesos(resumenAdelanto.adelantado) }}</span>
                </div>
                <div class="flex justify-between gap-2 pt-1.5 border-t border-gray-200">
                  <span class="font-semibold text-gray-700">Se le puede adelantar</span>
                  <span class="font-bold text-gray-800">{{ formatoPesos(resumenAdelanto.disponible) }}</span>
                </div>
              </div>

              <template v-if="resumenAdelanto.disponible > 0">
                <div class="space-y-2">
                  <label class="block text-xs font-semibold text-gray-500">Cuánto se le entrega hoy</label>
                  <InputPesos v-model="formAdelanto.monto" placeholder="Una parte o todo"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500" />
                  <div class="flex gap-2">
                    <button @click="formAdelanto.monto = Math.round(resumenAdelanto.disponible / 2)"
                      class="flex-1 text-xs font-semibold rounded-full bg-gray-100 text-gray-600 py-1.5 hover:bg-gray-200">La mitad</button>
                    <button @click="formAdelanto.monto = resumenAdelanto.disponible"
                      class="flex-1 text-xs font-semibold rounded-full bg-gray-100 text-gray-600 py-1.5 hover:bg-gray-200">Todo el sueldo</button>
                  </div>
                  <input v-model="formAdelanto.nota" type="text" maxlength="160" placeholder="Nota (opcional): en efectivo, por el festivo…"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500" />
                </div>
                <p class="text-xs text-gray-500">
                  El día de pago se le descuenta solo y se le entrega lo que falte.
                  Si después falta, lo adelantado de más pasa al siguiente pago.
                </p>
                <button @click="guardarAdelanto" :disabled="guardandoAdelanto"
                  class="w-full bg-green-600 text-white text-sm font-semibold rounded-xl py-2.5 hover:bg-green-700 disabled:opacity-50 transition-colors">
                  {{ guardandoAdelanto ? 'Guardando...' : 'Registrar adelanto' }}
                </button>
              </template>
              <p v-else class="text-xs text-gray-500 text-center">Ya se le adelantó todo lo que va a ganar hasta el final de este ciclo.</p>

              <div v-if="resumenAdelanto.adelantos.length" class="border-t border-gray-100 pt-4 space-y-2">
                <p class="text-[11px] font-semibold text-gray-400 uppercase">Adelantos</p>
                <div v-for="a in resumenAdelanto.adelantos" :key="a.id" class="flex items-start justify-between gap-2 text-xs">
                  <div class="min-w-0">
                    <p class="text-gray-700 font-medium">{{ formatoPesos(a.monto) }} · {{ formatoFechaCorta(a.fecha) }}</p>
                    <p class="text-[11px] text-gray-400 truncate">
                      <template v-if="a.descontado">Descontado{{ a.en_pago ? ' en ' + a.en_pago : ' en la liquidación' }}</template>
                      <template v-else-if="a.es_resto">Lo que sobró de un adelanto: va en el próximo pago</template>
                      <template v-else>Se descuenta en el próximo pago</template>
                      <template v-if="a.nota"> · {{ a.nota }}</template>
                    </p>
                  </div>
                  <button v-if="!a.descontado && !a.es_resto" @click="quitarAdelantoDe(a)"
                    class="text-[11px] font-semibold text-red-500 hover:text-red-700 shrink-0">Borrar</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Préstamos del trabajador -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="modalPrestamo" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center"
          @click.self="modalPrestamo = false">
          <div class="absolute inset-0 bg-black/40" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto">
            <div class="sticky top-0 bg-white/95 backdrop-blur-sm px-5 py-4 border-b border-gray-100 flex items-start justify-between gap-3">
              <div>
                <h3 class="text-lg font-bold text-gray-800">Préstamos</h3>
                <p class="text-xs text-gray-500 mt-0.5">{{ empPrestamo?.nombre }}</p>
              </div>
              <button @click="modalPrestamo = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:bg-gray-100 shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-4">
              <!-- Lo que ya debe -->
              <div v-if="cargandoPrest" class="flex justify-center py-4">
                <IconoS class="w-8 h-8 text-purple-500" />
              </div>
              <div v-else-if="prestamosDe.length" class="space-y-2">
                <p class="text-[11px] font-semibold text-gray-400 uppercase">Lo que se le está descontando</p>
                <div v-for="pr in prestamosDe" :key="pr.id"
                  :class="['rounded-xl border p-3', pr.saldado ? 'bg-gray-50 border-gray-200' : 'bg-purple-50 border-purple-200']">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800 truncate">
                        {{ pr.motivo || 'Préstamo' }} · {{ formatoPesos(pr.monto) }}
                      </p>
                      <p class="text-[11px] text-gray-500 mt-0.5">
                        {{ formatoPesos(pr.valor_cuota) }} por pago · {{ pr.cuotas_pagadas }} de {{ pr.cuotas }} cuotas
                      </p>
                      <p v-if="pr.abonado_aparte" class="text-[11px] text-gray-500">
                        Pagó por fuera {{ formatoPesos(pr.abonado_aparte) }}
                      </p>
                    </div>
                    <div class="text-right shrink-0">
                      <p v-if="pr.saldado" class="text-xs font-bold text-green-600">Saldado</p>
                      <template v-else>
                        <p class="text-[11px] text-gray-400">Queda</p>
                        <p class="text-sm font-bold text-purple-700">{{ formatoPesos(pr.saldo) }}</p>
                      </template>
                    </div>
                  </div>
                  <div v-if="!pr.saldado" class="flex gap-3 mt-2 pt-2 border-t border-purple-100">
                    <button @click="abrirAbono(pr)" class="text-[11px] font-semibold text-purple-700 hover:text-purple-900">
                      Pagó por fuera
                    </button>
                    <button @click="pausarPrestamo(pr)" class="text-[11px] font-semibold text-gray-600 hover:text-gray-800">
                      {{ pr.activo ? 'Pausar el descuento' : 'Reanudar' }}
                    </button>
                    <button v-if="!pr.cuotas_pagadas && !pr.abonos?.length" @click="quitarPrestamo(pr)"
                      class="text-[11px] font-semibold text-red-500 hover:text-red-700 ml-auto">
                      Borrar
                    </button>
                  </div>
                  <p v-else-if="!pr.activo" class="text-[11px] text-gray-400 mt-1">Pausado</p>

                  <!-- Abono por fuera de la nómina -->
                  <div v-if="abonandoId === pr.id && !pr.saldado" class="mt-2 space-y-2 bg-white rounded-lg border border-purple-200 p-2.5">
                    <div class="flex gap-2">
                      <InputPesos v-model="formAbono.monto" placeholder="Cuánto pagó"
                        class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                      <button @click="formAbono.monto = pr.saldo" class="text-[11px] font-semibold text-purple-700 px-2 shrink-0">Todo</button>
                    </div>
                    <input v-model="formAbono.nota" type="text" maxlength="160" placeholder="Nota (opcional): en efectivo, transferencia…"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                    <p class="text-[11px] text-gray-500">
                      <template v-if="Number(formAbono.monto) >= pr.saldo">Queda saldado: en el próximo pago ya no se le descuenta nada.</template>
                      <template v-else-if="Number(formAbono.monto) > 0">
                        Quedan {{ formatoPesos(pr.saldo - Number(formAbono.monto)) }}; se le sigue descontando
                        {{ formatoPesos(Math.min(pr.valor_cuota, pr.saldo - Number(formAbono.monto))) }} por pago hasta saldar.
                      </template>
                    </p>
                    <button @click="guardarAbono(pr)" :disabled="guardandoAbono"
                      class="w-full bg-purple-600 text-white text-xs font-semibold rounded-lg py-2 hover:bg-purple-700 disabled:opacity-50">
                      {{ guardandoAbono ? 'Guardando...' : 'Registrar abono' }}
                    </button>
                  </div>

                  <div v-if="pr.abonos?.length" class="mt-2 space-y-1">
                    <div v-for="ab in pr.abonos" :key="ab.id" class="flex items-center justify-between gap-2 text-[11px] text-gray-500">
                      <span class="min-w-0 truncate">
                        Abono {{ formatoFechaCorta(ab.fecha) }} · {{ formatoPesos(ab.monto) }}<template v-if="ab.nota"> · {{ ab.nota }}</template>
                      </span>
                      <button @click="quitarAbono(pr, ab)" class="font-semibold text-red-500 hover:text-red-700 shrink-0">Deshacer</button>
                    </div>
                  </div>
                </div>
              </div>
              <p v-else class="text-xs text-gray-400 text-center py-2">No tiene préstamos.</p>

              <!-- Uno nuevo -->
              <div class="border-t border-gray-100 pt-4 space-y-3">
                <p class="text-[11px] font-semibold text-gray-400 uppercase">Prestarle</p>
                <div class="grid grid-cols-2 gap-3">
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Cuánto</label>
                    <InputPesos v-model="formPrestamo.monto" placeholder="200.000"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">En cuántos pagos</label>
                    <input v-numero="'entero'" v-model="formPrestamo.cuotas" type="number" min="1" placeholder="4"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
                  </div>
                </div>
                <input v-model="formPrestamo.motivo" type="text" maxlength="160" placeholder="Motivo (opcional)"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />

                <p v-if="cuotaCalculada" class="text-xs text-purple-800 bg-purple-50 border border-purple-200 rounded-lg px-3 py-2">
                  Se le descontarán <strong>{{ formatoPesos(cuotaCalculada) }}</strong> en cada pago,
                  hasta completar {{ formatoPesos(Number(formPrestamo.monto) || 0) }}.
                  La última cuota se ajusta para no cobrar de más.
                </p>

                <button @click="guardarPrestamo" :disabled="guardandoPrest"
                  class="w-full bg-purple-600 text-white text-sm font-semibold rounded-xl py-2.5 hover:bg-purple-700 disabled:opacity-50 transition-colors">
                  {{ guardandoPrest ? 'Guardando...' : 'Registrar préstamo' }}
                </button>
              </div>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- A quién le vamos a pagar -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="modalAgregar" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center"
          @click.self="modalAgregar = false">
          <div class="absolute inset-0 bg-black/40" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto">
            <div class="sticky top-0 bg-white/95 backdrop-blur-sm px-5 py-4 border-b border-gray-100 flex items-start justify-between gap-3">
              <div>
                <h3 class="text-lg font-bold text-gray-800">Agregar a nómina</h3>
                <p class="text-xs text-gray-500 mt-0.5">Elige a varios y ponles el mismo sueldo de una vez</p>
              </div>
              <button @click="modalAgregar = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:bg-gray-100 shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-4">
              <div v-if="cargandoAgregar" class="flex justify-center py-6">
                <IconoS class="w-8 h-8 text-blue-500" />
              </div>

              <template v-else-if="porAgregar.length">
                <div class="relative">
                  <input v-model="busquedaAgregar" type="text" placeholder="Buscar trabajador..."
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
                <QuisisteDecir v-if="!porAgregarFiltrados.length" :texto="busquedaAgregar" :nombres="porAgregar" @usar="busquedaAgregar = $event" />

                <div class="flex items-center justify-between">
                  <button @click="seleccionarTodos" class="text-xs font-semibold text-blue-600 hover:text-blue-700">
                    {{ seleccionados.length === porAgregarFiltrados.length ? 'Quitar todos' : 'Elegir todos' }}
                  </button>
                  <span class="text-xs text-gray-400">{{ seleccionados.length }} elegido(s)</span>
                </div>

                <div class="max-h-56 overflow-y-auto border border-gray-100 rounded-xl divide-y divide-gray-100">
                  <button v-for="u in porAgregarFiltrados" :key="u.id" type="button" @click="alternarSeleccion(u.id)"
                    class="w-full flex items-center gap-2.5 px-3 py-2.5 hover:bg-blue-50 text-left transition-colors">
                    <input type="checkbox" :checked="seleccionados.includes(u.id)" tabindex="-1"
                      class="rounded border-gray-300 text-blue-600 pointer-events-none" />
                    <div class="min-w-0">
                      <p class="text-sm text-gray-800 truncate">{{ u.nombre }}</p>
                      <p class="text-[11px] text-gray-400">{{ u.rol_nombre ?? u.rol }}</p>
                    </div>
                  </button>
                  <p v-if="!porAgregarFiltrados.length" class="text-xs text-gray-400 text-center py-4">
                    Nadie con ese nombre.
                  </p>
                </div>

                <div class="grid grid-cols-2 gap-3">
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Sueldo</label>
                    <select v-model="loteSueldo"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                      <option value="">Elige...</option>
                      <option v-for="sd in sueldosActivos" :key="sd.id" :value="sd.id">{{ sd.nombre }}</option>
                    </select>
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Cada cuánto cobra</label>
                    <select v-model="lotePeriodo"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                      <option value="diario">Diario</option>
                      <option value="semanal">Semanal</option>
                      <option value="quincenal">Quincenal</option>
                      <option value="20_dias">Cada 20 días</option>
                      <option value="mensual">Mensual</option>
                    </select>
                  </div>
                </div>

                <p v-if="!sueldosActivos.length" class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1.5">
                  No hay sueldos cargados todavía. Créalos primero en la pestaña de Sueldos.
                </p>

                <button @click="guardarLote" :disabled="guardandoLote || !seleccionados.length || !loteSueldo"
                  class="w-full bg-blue-600 text-white text-sm font-semibold rounded-xl py-2.5 hover:bg-blue-700 disabled:opacity-50 transition-colors">
                  {{ guardandoLote ? 'Guardando...' : `Agregar ${seleccionados.length || ''} a nómina` }}
                </button>
              </template>

              <p v-else class="text-sm text-gray-500 text-center py-6">
                Ya están todos en nómina.
              </p>
            </div>
          </div>
        </div>
      </Transition>
      <!-- Ajustes de nómina: todo lo que se configura una vez, junto y a la mano. -->
      <Transition
        enter-active-class="transition-opacity duration-150" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="mostrarAjustesNomina" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarAjustesNomina = false">
          <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
            <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 z-10 bg-white rounded-t-3xl sm:rounded-t-2xl">
              <div class="flex items-center gap-2.5 min-w-0">
                <div class="w-9 h-9 rounded-xl bg-gray-100 flex items-center justify-center shrink-0">
                  <Cog6ToothIcon class="w-5 h-5 text-gray-600" />
                </div>
                <div class="min-w-0">
                  <p class="font-semibold text-gray-800 truncate">Ajustes de nómina</p>
                  <p class="text-xs text-gray-400">Lo que se configura una vez</p>
                </div>
              </div>
              <button @click="mostrarAjustesNomina = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors shrink-0" aria-label="Cerrar">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>
            <div class="p-4 space-y-3">
              <TiposHoraExtraConfig abierto-inicial class="border border-gray-100" @guardado="() => { tiposHoraExtra = []; cargarPendientes() }" />
              <CostoEmpleadorConfig class="border border-gray-100" @guardado="cargarPendientes" />
              <button type="button" @click="irAPrestaciones"
                class="w-full bg-white rounded-xl shadow-sm border border-gray-100 p-4 flex items-center gap-2.5 text-left">
                <span class="w-9 h-9 rounded-xl bg-gray-100 flex items-center justify-center shrink-0">
                  <CalendarIcon class="w-5 h-5 text-gray-600" />
                </span>
                <span class="min-w-0 flex-1">
                  <span class="block font-semibold text-sm text-gray-800">Prima, cesantías y vacaciones</span>
                  <span class="block text-xs text-gray-400">Fechas límite, días de vacaciones, indemnización · en Prestaciones → Ajustes</span>
                </span>
                <ChevronRightIcon class="w-4 h-4 text-gray-300 shrink-0" />
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
