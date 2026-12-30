<script setup>
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { mesBogota, fechaBogota, hoyBogota } from '@/utils/fechas'
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { useToast } from '@/composables/useToast'
import { useRouter } from 'vue-router'
import api from '@/api'
import {
  ReceiptPercentIcon,
  CheckCircleIcon,
  ClockIcon,
  ExclamationCircleIcon,
  XCircleIcon,
  ChevronDownIcon,
  ChevronUpIcon,
  Cog6ToothIcon,
  ArrowTopRightOnSquareIcon,
  PlusIcon,
  XMarkIcon,
  ChartBarIcon,
  ArrowDownTrayIcon,
  PencilIcon,
  QuestionMarkCircleIcon,
  AdjustmentsHorizontalIcon,
  EllipsisHorizontalIcon,
  ArrowPathIcon,
  UserGroupIcon,
  PrinterIcon,
} from '@heroicons/vue/24/outline'
import { exportarComisionesExcel } from '@/utils/excelComisiones'
import { vendedoresDelMes } from '@/utils/vendedoresDelMes'
import { explicacionDelBloque, porQueNoComisiona, desgloseDelBloque, cobrosDeMasTexto } from '@/utils/explicarListas'
import { cargarReglasVigentes, reglasPara, num, divisor, laParte, partePagada, poolDeSiempre, cuentaPool, cuandoSePaga } from '@/utils/reglasComision'
import { useAuthStore } from '@/stores/auth'
import InputPesos from '@/components/common/InputPesos.vue'
import DesgloseComision from '@/components/comisiones/DesgloseComision.vue'
import TotalesTienda from '@/components/comisiones/TotalesTienda.vue'
import CuentaDeLaTienda from '@/components/comisiones/CuentaDeLaTienda.vue'
import OrdenesDeLaTienda from '@/components/comisiones/OrdenesDeLaTienda.vue'
import PorEntrarDelEquipo from '@/components/comisiones/PorEntrarDelEquipo.vue'
import ComprobantePago from '@/components/comisiones/ComprobantePago.vue'
import { confirmar } from '@/composables/useConfirmar'
import { formatPct } from '@/utils/descuentos'

const router = useRouter()
const auth   = useAuthStore()
const toast  = useToast()

// ── Estado ─────────────────────────────────────────────────────────────────────
const tab          = ref('lista')     // pendiente | lista | pagada
const vistaTab     = ref('estado')    // estado | resumen (el filtro de persona reemplazó a 'vendedor')
const cargando     = ref(true)
const comisiones   = ref([])
const vendedores   = ref([])
const resumenData  = ref([])
const cargandoRes  = ref(false)
const mesActual    = ref(mesBogota())
const expandidos   = ref(new Set())
const expandidosRes = ref(new Set())
const pagando      = ref(null)
const pagandoListas = ref(null) // vendedor_id en proceso
// Metas, equipos, anticipos e historial van en una hoja aparte (usuario,
// 2026-12-01): antes se abrían en medio de la página y había que bajar a
// buscar si se habían abierto o no.
const mostrarMetas = ref(false)
const pestanaMetas = ref('tiendas')
const recalculando = ref(false)
// En qué va el recálculo ({ hechas, total }), para el botón: "Calculando… 120/380".
const avanceRecalculo = ref(null)
const guardandoMeta = ref(null)
const metaEdits    = ref({})
const metas        = ref([])

// Las reglas que rigen en el mes, para que el desglose y los totales digan el
// porcentaje de verdad y no "5%" escrito a mano (utils/reglasComision).
const reglasVigentes = ref(null)
const reglasDe = (r) => reglasPara(reglasVigentes.value, { tiendaId: r.tienda_id, usuarioId: r.vendedor_id })

// Asesores asignados (para panel metas)
const todosVendedores  = ref([])   // lista para el select
const agregandoAsesor  = ref({})   // tienda_id → vendedor_id seleccionado
const guardandoAsesor  = ref(null) // tienda_id en proceso
const guardandoCompartidas = ref(null) // tienda_id en proceso
const removiendoAsesor = ref(null) // registro id en proceso

// ── Carga ──────────────────────────────────────────────────────────────────────
async function cargar() {
  cargando.value = true
  try {
    // El mes va en las dos: la pantalla dice "agosto" y la lista traia todos
    // los meses mezclados, y el selector de vendedor contaba lo mismo.
    const params = { mes: mesActual.value }
    if (vendedorSel.value) {
      params.vendedor_id = vendedorSel.value
    }

    // Sin filtro de vendedor, el selector sale de la misma lista del mes (ver
    // vendedoresDelMes): pedirlo aparte repetía toda la cuenta en el servidor.
    // Y las metas van a la vez, no después (2026-11-19).
    const filtrada = !!params.vendedor_id
    const [cRes, vRes, reglas] = await Promise.all([
      api.get('/comisiones', { params }),
      filtrada ? api.get('/comisiones/vendedores', { params: { mes: mesActual.value } }) : null,
      cargarReglasVigentes(mesActual.value),
      cargarMetas(),
    ])
    reglasVigentes.value = reglas
    comisiones.value = cRes.data
    vendedores.value = filtrada ? vRes.data : vendedoresDelMes(cRes.data)
  } catch {
    toast.error('Error cargando bonificaciones')
  } finally {
    cargando.value = false
  }
}

// Cambiar el mes tiene que recargarlo todo. Solo recargaba el resumen (o las
// metas, segun el selector que se tocara), asi que la lista de comisiones se
// quedaba con el mes anterior mientras la pantalla decia otro.
async function cambiarMes() {
  await Promise.all([cargar(), cargarResumen(), cargarIndependientes()])
}

async function cargarMetas() {
  const { data } = await api.get('/comisiones/metas', { params: { mes: mesActual.value } })
  metas.value = data
  // Número, no texto: InputPesos trabaja con números y es quien pone los puntos.
  metaEdits.value = Object.fromEntries(data.map(m => [m.tienda_id, m.meta != null ? Number(m.meta) : '']))
  // En null y no sin definir: así el selector muestra "+ Agregar asesor…" y no sale en blanco.
  for (const m of data) agregandoAsesor.value[m.tienda_id] ??= null
  await cargarReemplazos()
}

// ── Reemplazos entre tiendas ──────────────────────────────────────────────────
// Alguien se va tres días o un mes a cubrir a otra tienda. Mientras está allá
// vende para esa tienda, así que reparte SU pool por los días que estuvo, y a
// quien cubre le descuenta esos mismos días.
const reemplazos       = ref([])
const repartoPorTienda = ref({})
const nuevoReemplazo   = ref({})
const guardandoReemp   = ref(null)
const abrirReemplazo   = ref({})

async function cargarReemplazos() {
  try {
    const { data } = await api.get('/comisiones/reemplazos', { params: { mes: mesActual.value } })
    reemplazos.value = data.reemplazos ?? []
    repartoPorTienda.value = Object.fromEntries((data.reparto ?? []).map(r => [r.tienda_id, r]))
  } catch {
    reemplazos.value = []
    repartoPorTienda.value = {}
  }
}

function reemplazosDe(tiendaId) {
  return reemplazos.value.filter(r => r.tienda_id === tiendaId)
}

/**
 * Cambió quién reparte —un reemplazo, alguien que entra o sale del equipo—,
 * así que cambia lo que cobra cada uno: se recarga todo, no solo la lista de
 * reemplazos. Antes se recargaba solo esa lista y las tarjetas del resumen
 * seguían mostrando a Paola cobrando su parte estando de vacaciones.
 */
async function recargarPorCambioDeReparto() {
  await cargar()
  if (vistaTab.value === 'resumen') await cargarResumen()
}

/** Los días del mes que se está viendo, para proponer el reemplazo completo. */
function rangoDelMes() {
  const [a, m] = mesActual.value.split('-').map(Number)
  return {
    desde: `${mesActual.value}-01`,
    hasta: `${mesActual.value}-${String(new Date(a, m, 0).getDate()).padStart(2, '0')}`,
  }
}

function empezarReemplazo(tiendaId) {
  abrirReemplazo.value = { ...abrirReemplazo.value, [tiendaId]: true }
  if (! nuevoReemplazo.value[tiendaId]) {
    nuevoReemplazo.value[tiendaId] = {
      tipo: 'reemplazo', usuario_id: null, reemplaza_a_id: null, ...rangoDelMes(),
    }
  }
}

async function agregarReemplazo(tiendaId) {
  const f = nuevoReemplazo.value[tiendaId]
  if (!f?.usuario_id || !f.desde) { toast.error('Elige quién va y desde cuándo.'); return }
  // En un reemplazo, a quién cubre no es opcional: es lo que hace que se lleve
  // SU parte y que al resto del equipo no le baje la comisión. En un traslado
  // no cubre a nadie, entra como uno más.
  if (f.tipo === 'reemplazo' && !f.reemplaza_a_id) {
    toast.error('Dinos a quién está cubriendo.')
    return
  }

  guardandoReemp.value = tiendaId
  try {
    await api.post('/comisiones/reemplazos', {
      tienda_id:      tiendaId,
      tipo:           f.tipo,
      usuario_id:     f.usuario_id,
      reemplaza_a_id: f.tipo === 'reemplazo' ? f.reemplaza_a_id : undefined,
      desde:          f.desde,
      hasta:          f.hasta || undefined,
    })
    nuevoReemplazo.value[tiendaId] = { tipo: 'reemplazo', usuario_id: null, reemplaza_a_id: null, ...rangoDelMes() }
    abrirReemplazo.value = { ...abrirReemplazo.value, [tiendaId]: false }
    await recargarPorCambioDeReparto()
    toast.success('Reemplazo registrado.')
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar.')
  } finally {
    guardandoReemp.value = null
  }
}

async function quitarReemplazo(id) {
  try {
    await api.delete(`/comisiones/reemplazos/${id}`)
    await recargarPorCambioDeReparto()
  } catch {
    toast.error('No se pudo quitar.')
  }
}

// ── Editar fechas de un reemplazo ya registrado ─────────────────────────────
// La fecha de vuelta casi nunca es la que se anotó al principio —llega antes,
// o se corre—, así que tiene que poderse cambiar sin borrar el reemplazo y
// crear uno nuevo.
const editandoReemplazo = ref(null)   // id del reemplazo que se está editando
const edicionReemplazo  = ref({})     // { desde, hasta }

function empezarEdicionReemplazo(r) {
  editandoReemplazo.value = r.id
  edicionReemplazo.value  = { desde: r.desde, hasta: r.hasta || '' }
}

function cancelarEdicionReemplazo() {
  editandoReemplazo.value = null
}

async function guardarEdicionReemplazo(id) {
  const f = edicionReemplazo.value
  if (f.hasta && f.hasta < f.desde) {
    toast.error('La fecha de regreso no puede ser antes de que empezó.')
    return
  }

  guardandoReemp.value = id
  try {
    await api.put(`/comisiones/reemplazos/${id}`, {
      desde: f.desde,
      hasta: f.hasta || null,
    })
    editandoReemplazo.value = null
    await recargarPorCambioDeReparto()
    toast.success('Fechas actualizadas.')
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo actualizar.')
  } finally {
    guardandoReemp.value = null
  }
}

async function cargarResumen() {
  cargandoRes.value = true
  try {
    const { data } = await api.get('/comisiones/resumen', { params: { mes: mesActual.value } })
    resumenData.value = data
    // Lo de meses anteriores que entra en el mismo pago: si Listas está
    // filtrada por un mes, no trae todo, así que se pide aparte.
    // (Sin filtro se usa lo de Listas, que se carga al abrir: pedirlo dos veces cuesta.)
    if (mesListas.value) {
      api.get('/comisiones/por-pagar', { silencioso: true })
        .then(r => { porPagarTodo.value = r.data })
        .catch(() => { porPagarTodo.value = null })
    }
  } catch {
    toast.error('Error cargando resumen')
  } finally {
    cargandoRes.value = false
  }
}

// Los independientes no van por meta ni por pool: cobran un porcentaje fijo
// de todo lo que venden entre ellos, asi que se calcula y se muestra aparte.
const indepData = ref(null)
function fechaCorta(f) {
  if (!f) return ''
  const [a, m, d] = f.split('-')
  const meses = ['ene','feb','mar','abr','may','jun','jul','ago','sep','oct','nov','dic']
  return `${Number(d)} de ${meses[Number(m) - 1]}`
}

async function cargarIndependientes() {
  try {
    const { data } = await api.get('/comisiones/independientes', { params: { mes: mesActual.value } })
    indepData.value = (data?.independientes?.length || data?.almacenes?.length) ? data : null
  } catch { indepData.value = null }
}

async function cargarTodosVendedores() {
  if (todosVendedores.value.length > 0) return
  try {
    // Con uno mismo incluido: acá se arma el equipo de una tienda, y quien
    // mira la pantalla también puede ser del equipo. Por defecto la lista se
    // excluye a sí misma porque su otro uso es compartir una venta.
    const { data } = await api.get('/asesores', { params: { incluirme: 1 } })
    todosVendedores.value = data
  } catch { /* silencioso */ }
}

// Recalcular corre aparte en el servidor: dentro de la petición tardaba
// minutos y el proxy la cortaba con un 502. El botón lo pide y aquí se
// pregunta cada 10 s hasta que termina; al terminar se recarga la pantalla.
let esperaRecalculo = null

async function recalcular() {
  recalculando.value = true
  try {
    const { data } = await api.post('/comisiones/recalcular')
    toast.success(data.estado === 'corriendo'
      ? 'Ya se está recalculando. La pantalla se actualiza sola al terminar.'
      : 'Recalculando… puede tardar unos minutos. La pantalla se actualiza sola al terminar.', 6000)
    esperarRecalculo()
  } catch (e) {
    toast.error(e.response?.data?.error || 'Error al recalcular')
    recalculando.value = false
  }
}

function esperarRecalculo() {
  clearTimeout(esperaRecalculo)
  esperaRecalculo = setTimeout(async () => {
    let estado
    try {
      ({ data: estado } = await api.get('/comisiones/recalcular/estado', { silencioso: true }))
    } catch {
      return esperarRecalculo()   // un tropiezo de red: se vuelve a preguntar
    }
    avanceRecalculo.value = estado.avance ?? null
    if (estado.estado === 'pedido' || estado.estado === 'corriendo') return esperarRecalculo()

    recalculando.value = false
    avanceRecalculo.value = null
    if (estado.estado === 'listo') {
      const r = estado.resultado || {}
      toast.success(`Recalculado — ${r.actualizadas ?? 0} actualizadas` + (r.notificadas ? ' · aviso del día de pago enviado' : ''))
      await cargar()
      if (vistaTab.value === 'resumen') await cargarResumen()
      cargarIndependientes()
      cargarListas()
    } else if (estado.estado === 'fallo') {
      toast.error('El recálculo falló. Intenta de nuevo en un momento.')
    } else {
      toast.error('El recálculo no arrancó. Intenta de nuevo.')
    }
  }, 10000)
}

onBeforeUnmount(() => clearTimeout(esperaRecalculo))

// ── Confirmar un pago ────────────────────────────────────────────────────────
// Una hoja que dice a quién, cuánto y de qué, en vez de la ventanita gris del
// navegador (usuario, 2026-12-01; las reglas de la app dejan confirm() solo
// para borrar). Devuelve una promesa: true si tocó "Pagar".
const confirmacion = ref(null)   // { titulo, persona, monto, lineas, boton, resolver }
function pedirConfirmacion({ titulo, persona, monto, texto, boton = 'Pagar' }) {
  return new Promise(resolver => {
    const lineas = String(texto ?? '').split(String.fromCharCode(10)).map(l => l.trim()).filter(Boolean)
    confirmacion.value = { titulo, persona, monto, lineas, boton, resolver }
  })
}
function responderConfirmacion(si) {
  confirmacion.value?.resolver(si)
  confirmacion.value = null
}

async function pagar(id) {
  const c = comisiones.value.find(x => x.id === id)
  const ok = await pedirConfirmacion({
    titulo: 'Marcar como pagada',
    persona: c?.vendedor_nombre,
    monto: c?.monto_comision,
    texto: c ? `Orden ${c.orden_referencia ?? ('#' + c.orden_numero)} · ${c.tienda_nombre ?? ''}` : '',
  })
  if (!ok) return
  pagando.value = id
  try {
    const { data } = await api.post(`/comisiones/${id}/pagar`)
    toast.success(data?.anticipos_descontados > 0
      ? `Bonificación pagada. Se descontaron ${cop(data.anticipos_descontados)} de anticipos; a entregar ${cop(data.neto)}`
      : 'Bonificación marcada como pagada', 6000)
    cargarListas()
    await cargar()
    if (vistaTab.value === 'resumen') await cargarResumen()
  } catch (e) {
    toast.error(e.response?.data?.error || 'Error al pagar')
  } finally {
    pagando.value = null
  }
}

function totalListasVendedor(r) {
  // Al independiente no le cuadra sumando sus órdenes: el bolsón de
  // restauraciones no cuelga de ellas. El servidor manda la cifra.
  if (r.es_independiente) return Number(r.comision_lista) || 0
  return r.ordenes.filter(o => o.estado === 'lista').reduce((s, o) => s + o.monto_comision, 0)
}

// ── Listas: lo que toca pagar, por vendedor ─────────────────────────────────
// Aquí las comisiones se pagan todas de una, no orden por orden, así que
// "Listas" muestra una tarjeta por persona con su total y un solo botón. Y del
// mes que toca pagar, no del que va corriendo: ese es el de Resumen.
//
// Cuando el pago se atrasa se juntan meses: el 20 de noviembre todavía está
// septiembre sin pagar y ya toca octubre. Antes Listas abría solo en el mes que
// toca y lo de septiembre no se veía si nadie cambiaba el mes a mano. Ahora
// trae TODO lo que hay por pagar: una tarjeta por persona con un bloque por
// mes, la fecha en que se debía pagar cada uno, y un solo botón que paga del
// mes más viejo al más nuevo (así cada mes descuenta su propio anticipo).
// Escogiendo un mes se ve solo ese, como antes.
const mesListas       = ref('')   // '' = todo lo que hay por pagar
const listasData      = ref({ personas: [], atrasados: [] })
const cargandoListas  = ref(false)
const expandidosListas = ref(new Set())
const recibo          = ref(null)   // lo que se acaba de pagar, un recibo por mes

// Con ?detalle=1 (lo mismo que el Excel): cada mes de cada persona dice de
// dónde sale lo que se le paga, y aparte las tiendas que no comisionan y por
// qué. Las cifras son las mismas; solo vienen más campos.
const reglasListas = ref({})   // { 'YYYY-MM': vigentes }

async function cargarListas() {
  cargandoListas.value = true
  try {
    const { data } = await api.get('/comisiones/por-pagar', { params: { detalle: 1, ...(mesListas.value ? { mes: mesListas.value } : {}) } })
    const meses = [...new Set([data.mes_que_toca, ...(data.personas ?? []).flatMap(p => p.bloques.map(b => b.mes)),
      ...(data.tiendas_sin_pago ?? []).map(t => t.mes)].filter(Boolean))]
    reglasListas.value = Object.fromEntries(await Promise.all(meses.map(async m => [m, await cargarReglasVigentes(m).catch(() => null)])))
    listasData.value = data
    if (data.foto) fotoListas = data.foto
  } catch {
    toast.error('Error cargando las bonificaciones listas')
  } finally {
    cargandoListas.value = false
  }
}

function verTodoLoPorPagar() {
  mesListas.value = ''
  cargarListas()
}

/** Una tarjeta por persona con algo listo para pagar (lo atrasado primero). */
const porPagar = computed(() => listasData.value.personas ?? [])

const totalPorPagar = computed(() => Number(listasData.value.lista) || 0)

/** Lo que falta entregar de un mes atrasado, sin lo que ya se dio en abonos y anticipos. */
function faltaDelMes(mes) {
  return porPagar.value.reduce((s, p) => s + p.bloques.filter(b => b.mes === mes).reduce((t, b) => t + (Number(b.entregar) || 0), 0), 0)
}

const MESES_LARGOS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto',
  'septiembre', 'octubre', 'noviembre', 'diciembre']

/** "2026-09" → "septiembre 2026". */
function nombreMes(mes) {
  if (!mes) return ''
  const [a, m] = mes.split('-').map(Number)
  return `${MESES_LARGOS[m - 1]} ${a}`
}

/** "oct": para las marcas chicas. */
function mesCorto(mes) {
  if (!mes) return ''
  return MESES_LARGOS[Number(mes.split('-')[1]) - 1].slice(0, 3)
}

/**
 * Lo que una persona trae de meses ya pagados o atrasados, por mes. Un mes ya
 * pagado no se reabre: lo suyo que quedó listo después viene dentro del bloque
 * del mes que toca (`de_antes`; usuario, 2026-12-21, R-1132).
 */
function loQueTrae(p) {
  const porMes = new Map()
  for (const b of p.bloques) {
    for (const d of b.de_antes ?? []) porMes.set(d.mes, (porMes.get(d.mes) || 0) + (Number(d.lista) || 0))
    if (b.atrasada) porMes.set(b.mes, (porMes.get(b.mes) || 0) + (Number(b.entregar) || 0))
  }
  return [...porMes.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([mes, monto]) => ({ mes, monto }))
}

/** "diciembre 2026" → "Diciembre 2026", para títulos y selectores. */
function mayuscula(s) {
  return s ? s.charAt(0).toUpperCase() + s.slice(1) : ''
}

/** "2026-10-20" → "20 oct". */
function diaCorto(f) {
  if (!f) return ''
  const [, m, d] = f.split('-').map(Number)
  return `${d} ${['ene','feb','mar','abr','may','jun','jul','ago','sep','oct','nov','dic'][m - 1]}`
}

/** Clave de una tarjeta de Listas: una por persona. */
function clavePersona(p) {
  return `p_${p.vendedor_id}`
}

/** Cada bloque se reconoce por su mes (y tienda, si trabajó en dos ese mes). */
function claveBloque(p, b) {
  return `${p.vendedor_id}_${b.mes}_${b.tienda_id}`
}

/** Si en sus bloques hay más de una tienda: solo entonces vale la pena nombrarla. */
function variasTiendas(p) {
  return new Set(p.bloques.map(b => b.tienda_id)).size > 1
}

/** La cuenta de la tienda de un bloque (meta, pool, trimestre, reparto). */
function tiendaDelBloque(b) {
  return (listasData.value.tiendas ?? []).find(t => t.mes === b.mes && t.tienda_id === b.tienda_id) ?? null
}

const reglasListasDe = (mes, tiendaId = null, usuarioId = null) =>
  reglasPara(reglasListas.value[mes] ?? null, { tiendaId, usuarioId })

/**
 * Las órdenes que no van por la bonificación de la tienda (restauraciones, lo
 * compartido, lo individual): cada una paga lo suyo y se listan aparte. Las de
 * la tienda salen completas, también las de los compañeros, en
 * OrdenesDeLaTienda (usuario, 2026-12-30). Sin `cuentas_tienda` (servidor
 * viejo o un mes sin eso), van todas aquí, como antes.
 */
function ordenesAparte(b) {
  const lista = b.ordenes_listas ?? []
  return b.cuentas_tienda?.length ? lista.filter(o => !['pool', 'parte_pool'].includes(o.forma_pago)) : lista
}

const totalAparte = b => ordenesAparte(b).reduce((s, o) => s + (Number(o.monto_comision) || 0), 0)

/** "12 órdenes de la tienda, 5 suyas · 2 aparte" */
function cuantasOrdenes(b) {
  const plural = (n, uno, varios) => `${n} ${n === 1 ? uno : varios}`
  const aparte = ordenesAparte(b).length
  if (!b.cuentas_tienda?.length) return plural(aparte, 'orden', 'órdenes')
  const deTienda = b.cuentas_tienda.flatMap(c => c.ordenes)
  const suyas = deTienda.filter(o => o.es_suya).length
  return `${plural(deTienda.length, 'orden', 'órdenes')} de la tienda, ${plural(suyas, 'suya', 'suyas')}${aparte ? ` · ${aparte} aparte` : ''}`
}

/** De quién es una orden que va aparte: "Suya", "De Gladys", "Suya y de Gladys". */
function deQuienEs(p, o) {
  const quienes = o.vendio ?? []
  if (!quienes.length) return ''
  const otros = quienes.filter(v => v.id !== p.vendedor_id).map(v => v.nombre).filter(Boolean).join(' y ')
  const suya = quienes.some(v => v.id === p.vendedor_id)
  return suya ? (otros ? `Suya y de ${otros}` : 'Suya') : (otros ? `De ${otros}` : '')
}

/**
 * Lo que un independiente cobra del bolsón y no cuelga de sus propias órdenes,
 * con las restauraciones de los demás de donde sale (usuario, 2026-12-02:
 * "Henry tiene 1.000.000 y le aparecen tres; el resto las tiene Flabio"). Sus
 * órdenes + esto = lo del mes.
 *
 * No calcula plata nueva: el total es lo del mes menos lo de sus órdenes.
 */
function delBolson(p, b) {
  if (!b.es_independiente) return null
  const deSusOrdenes = (b.ordenes_listas ?? []).reduce((s, o) => s + (Number(o.monto_comision) || 0), 0)
  const falta = Math.round((Number(b.lista) || 0) - deSusOrdenes)
  if (falta < 1) return null

  const items = (b.independiente?.bolson_restauraciones ?? [])
    .filter(o => !String(o.vendedor ?? '').startsWith(p.vendedor_nombre))
    .map(o => ({ referencia: o.referencia, cliente: o.cliente, de: o.vendedor, valor: Number(o.valor) || 0 }))
  // Todas pagan el mismo %, así que a prorrata del valor es exacto.
  const suma = items.reduce((s, o) => s + o.valor, 0)
  return {
    items: items.map(o => ({ ...o, aporte: suma > 0 ? Math.round(falta * o.valor / suma) : 0 })),
    total: falta,
    deSusOrdenes: Math.round(deSusOrdenes),
  }
}

/** De dónde sale lo de ese mes, en palabras (lo mismo que el Excel). */
function porQueSale(p, b) {
  return explicacionDelBloque(p, b, reglasListasDe(b.mes, b.tienda_id, p.vendedor_id), tiendaDelBloque(b))
}

/**
 * La línea corta de pendientes bajo cada mes, con el porqué de verdad. Decía
 * siempre "(el cliente no ha pagado la mitad)", también en agosto de
 * Unicentro, donde las 8 ya habían pagado la mitad y no comisionaban porque la
 * tienda no llegó a la meta (2026-11-04).
 */
function textoPendientes(p, b) {
  const deEquipo = (b.ordenes_equipo ?? []).length
  return [
    ...textoPendientesPropias(p, b),
    ...(deEquipo ? [`${deEquipo} del equipo ${deEquipo === 1 ? 'todavía no cuenta' : 'todavía no cuentan'}`] : []),
  ]
}

function textoPendientesPropias(p, b) {
  const lista = b.ordenes_pendientes ?? []
  const r = reglasListasDe(b.mes, b.tienda_id, p.vendedor_id)
  const plural = (n, uno, varios) => `${n} ${n !== 1 ? varios : uno}`
  if (!lista.length) {
    return b.pendientes > 0 ? [`${plural(b.pendientes, 'todavía pendiente', 'todavía pendientes')} (el cliente no ha pagado ${laParte(r.req_pagado_pct)})`] : []
  }
  const sinPago = lista.filter(o => !o.cumple_pago).length
  const conPago = lista.length - sinPago
  const out = []
  if (sinPago) out.push(`${plural(sinPago, 'todavía pendiente', 'todavía pendientes')} (el cliente no ha pagado ${laParte(r.req_pagado_pct)})`)
  if (conPago) {
    out.push(b.cuenta?.meta_cumplida === false && b.periodicidad !== 'trimestral'
      ? `${plural(conPago, 'no bonifica', 'no bonifican')} (ya pagaron, pero la tienda no llegó a la meta)`
      : `${plural(conPago, 'espera', 'esperan')} ${b.periodicidad === 'trimestral' ? 'el cierre del trimestre' : 'a que la tienda llegue a la meta'}`)
  }
  return out
}

/**
 * La marca de una orden que todavía no cuenta, con las mismas reglas que la
 * línea naranja de arriba: le falta la mitad (y cuánto), espera la meta o el
 * trimestre, o ya no bonifica porque la tienda no llegó a la meta.
 */
function porQueNoCuenta(p, b, o) {
  const r = reglasListasDe(b.mes, b.tienda_id, p.vendedor_id)
  if (!o.cumple_pago) {
    const falta = Math.max(0, Math.ceil((Number(o.valor_total) || 0) * (Number(r.req_pagado_pct) || 0) - (Number(o.pagado) || 0)))
    return `Le faltan ${cop(falta)} para ${laParte(r.req_pagado_pct)}`
  }
  if (b.periodicidad === 'trimestral') return 'Espera el cierre del trimestre'
  return b.cuenta?.meta_cumplida === false ? 'No bonifica: no hubo meta' : 'Espera la meta'
}

/** Por qué no le dio nada lo que vendió en una tienda sin comisión (la misma cuenta de abajo). */
function motivoSinPago(v) {
  const t = tiendasSinPago.value.find(x => x.tienda_id === v.tienda_id && x.mes === v.mes_de_la_cuenta)
  return t ? ['Ahí no hubo bonificación en este pago:', ...t.lineas] : []
}

const tiendasSinPago = computed(() => (listasData.value.tiendas_sin_pago ?? [])
  .map(t => ({ ...t, lineas: porQueNoComisiona(t, reglasListasDe(t.mes, t.tienda_id), listasData.value.mes_que_toca) })))

function toggleExpandLista(clave) {
  const s = new Set(expandidosListas.value)
  s.has(clave) ? s.delete(clave) : s.add(clave)
  expandidosListas.value = s
}

/** Lo que se descuenta de un mes que es anticipo (lo demás es abono ya dado). */
function anticipoDelBloque(b) {
  return Math.max(0, (Number(b.se_descuenta) || 0) - (Number(b.abonos) || 0))
}

/** "− 200.000 anticipo − 100.000 abono", lo que aplique. */
function textoDescuentoBloque(b) {
  const partes = []
  if (anticipoDelBloque(b) > 0) partes.push(`− ${cop(anticipoDelBloque(b))} anticipo`)
  if (b.abonos > 0) partes.push(`− ${cop(b.abonos)} abono ya dado`)
  return partes.join(' ')
}

/**
 * Los meses distintos de una tarjeta. Un mes puede venir en dos bloques
 * (Manuela: agosto en El Edén y en Tienda Virtual): eso es un mes, no dos.
 */
function mesesDe(p) {
  return [...new Set(p.bloques.map(b => b.mes))]
}

/** Los bloques del mes más viejo: es lo único que se puede pagar suelto. */
function bloquesDelMesMasViejo(p) {
  return p.bloques.filter(b => b.mes === p.bloques[0].mes)
}

/** El texto del confirm: mes por mes, en el orden en que se va a pagar. */
function textoPagoPersona(p, bloques = p.bloques) {
  const lineas = bloques.map(b =>
    `• ${nombreMes(b.mes)}${variasTiendas(p) ? ` (${b.tienda_nombre})` : ''}${b.atrasada ? ' (atrasada)' : ''}: ${cop(b.lista)}`
    + (b.se_descuenta > 0 ? ` ${textoDescuentoBloque(b)} = ${cop(b.entregar)}` : '')
    + (b.de_antes ?? []).map(d => `\n   incluye ${cop(d.lista)} que viene de ${nombreMes(d.mes)}`).join(''))
  const soloUnaParte = bloques.length < p.bloques.length
  const entregar = soloUnaParte ? bloques.reduce((s, b) => s + (Number(b.entregar) || 0), 0) : p.entregar
  return lineas.join('\n')
    + `\n\nA entregar: ${cop(entregar)}`
    + (!soloUnaParte && p.sigue_debiendo > 0 ? `\n(Sigue debiendo ${cop(p.sigue_debiendo)} de anticipos)` : '')
    + (!soloUnaParte && mesesDe(p).length > 1 ? '\nSe paga primero el mes más viejo. Queda un recibo por mes.' : '')
    + (soloUnaParte ? `\n\nLo demás (${mesesDe(p).filter(m => !bloques.some(b => b.mes === m)).map(nombreMes).join(', ')}) sigue en Listas para pagarlo después.` : '')
}

/** Lo que se entrega si se paga solo el mes más viejo. */
function entregarMesMasViejo(p) {
  return bloquesDelMesMasViejo(p).reduce((s, b) => s + (Number(b.entregar) || 0), 0)
}

/**
 * Pagar todo, o solo el mes más viejo (pedido del dueño, 2026-10-23: "un
 * botón para poder pagar un mes y luego el otro"). Siempre del más viejo al
 * más nuevo: el servidor frena si se salta uno, porque los anticipos se
 * descuentan "hasta el mes que se paga". Desde el comprobante llegan escogidos
 * los meses que se van a pagar (`escogidos`). Devuelve true si quedó pagado.
 */
async function pagarPersona(p, soloElMasViejo = false, escogidos = null) {
  const bloques = escogidos ?? (soloElMasViejo ? bloquesDelMesMasViejo(p) : p.bloques)
  const unaParte = bloques.length < p.bloques.length
  const meses = mesesDe({ bloques })
  const titulo = meses.length === 1 ? nombreMes(meses[0]) : `${meses.length} meses`
  const entregar = unaParte ? bloques.reduce((s, b) => s + (Number(b.entregar) || 0), 0) : p.entregar
  const ok = await pedirConfirmacion({
    titulo: `Pagar ${titulo}`,
    persona: p.vendedor_nombre,
    monto: entregar,
    texto: textoPagoPersona(p, bloques).replace(/^A entregar: .*$/m, ''),
  })
  if (!ok) return false
  pagandoListas.value = clavePersona(p) + (soloElMasViejo ? '_mes' : '')
  try {
    const { data } = await api.post('/comisiones/pagar-meses', {
      vendedor_id: p.vendedor_id,
      bloques: bloques.map(b => ({ mes: b.mes, tienda_id: b.tienda_id || null })),
    })
    recibo.value = data
    return true
  } catch (e) {
    toast.error(e.response?.data?.error || 'Error al pagar', 7000)
    // Si se alcanzó a pagar un mes antes del error, que se vea su recibo.
    const parciales = e.response?.data?.recibos
    if (parciales?.length) {
      recibo.value = { vendedor_id: p.vendedor_id, vendedor_nombre: p.vendedor_nombre, recibos: parciales, incompleto: true,
        monto: parciales.reduce((s, r) => s + r.monto, 0),
        anticipos_descontados: parciales.reduce((s, r) => s + r.anticipos_descontados, 0),
        neto: parciales.reduce((s, r) => s + r.neto, 0) }
    }
    return false
  } finally {
    pagandoListas.value = null
    await Promise.all([cargarListas(), cargar()])
  }
}

// ── Comprobante para imprimir y firmar ──────────────────────────────────────
// Antes de pagar (se escogen los meses) o de lo ya pagado un día (usuario,
// 2026-12-24). Todo lo arma el servidor; aquí solo se abre.
const comprobante = ref(null)   // { vendedorId, nombre, meses, fecha, foto }
// La cuenta que Listas dejó hecha en el servidor: sin ella, abrir el
// comprobante la repite entera y se demora lo mismo que la pantalla.
let fotoListas = null
const guardarFotoListas = (f) => { fotoListas = f }

function comprobanteDePersona(p) {
  comprobante.value = { vendedorId: p.vendedor_id, nombre: p.vendedor_nombre, meses: mesListas.value ? [mesListas.value] : [], fecha: null, foto: fotoListas }
}

function comprobanteDelRecibo() {
  const r = recibo.value
  comprobante.value = { vendedorId: r.vendedor_id, nombre: r.vendedor_nombre, meses: r.recibos.map(x => x.mes), fecha: r.fecha_pago?.slice(0, 10) ?? hoyBogota() }
}

function comprobanteDePagada(c) {
  comprobante.value = { vendedorId: c.vendedor_id, nombre: c.vendedor_nombre, meses: [], fecha: fechaBogota(c.fecha_pago) }
}

async function pagarDesdeComprobante({ persona, bloques }) {
  if (await pagarPersona(persona, false, bloques)) comprobante.value = null
}

// ── Abono: una parte de una comisión lista, antes de pagarla toda ──────────
// Pasó el día de pago y a la persona le dan un abono, no todo (dueño,
// 2026-10-19). No es todos los meses: se anota el día que se da. Listas sigue
// mostrando lo que falta y al pagar se descuenta como un anticipo de ese mes.
// La comisión no cambia, ni el pool, ni lo de los compañeros.
const abonoForm = ref(null)   // { persona, mes, monto, nota }
const guardandoAbono = ref(false)

/** Los meses de la tarjeta a los que todavía les falta algo por entregar. */
function mesesAbonables(p) {
  const porMes = {}
  for (const b of p.bloques) porMes[b.mes] = (porMes[b.mes] || 0) + (Number(b.entregar) || 0)
  return Object.entries(porMes).filter(([, falta]) => falta > 0).map(([mes, falta]) => ({ mes, falta }))
}

function abrirAbono(p) {
  const meses = mesesAbonables(p)
  if (!meses.length) return toast.error('No le falta nada por entregar')
  abonoForm.value = { persona: p, mes: meses[0].mes, monto: '', nota: '' }
}

const faltaDelAbono = computed(() => {
  const f = abonoForm.value
  return f ? (mesesAbonables(f.persona).find(m => m.mes === f.mes)?.falta ?? 0) : 0
})

async function guardarAbono() {
  const f = abonoForm.value
  const monto = Number(f.monto) || 0
  if (monto <= 0) return toast.error('Escribe cuánto se le dio')
  if (monto > faltaDelAbono.value) return toast.error(`Es más de lo que falta (${cop(faltaDelAbono.value)})`)
  guardandoAbono.value = true
  try {
    const { data } = await api.post('/comisiones/abonos', {
      vendedor_id: f.persona.vendedor_id, mes: f.mes, monto, nota: f.nota.trim() || null,
    })
    toast.success(`Abono de ${cop(data.monto)} registrado. Falta entregarle ${cop(data.queda)} de ${nombreMes(f.mes)}`, 6000)
    abonoForm.value = null
    await cargarListas()
    if (verAnticipos.value) cargarAnticipos()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar el abono')
  } finally {
    guardandoAbono.value = false
  }
}

/** El día en que se dio un abono, en hora de Bogotá (la base guarda UTC). */
function diaDelAbono(creado) {
  if (!creado) return ''
  const d = new Date(String(creado).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(creado) ? '' : 'Z'))
  return isNaN(d) ? '' : d.toLocaleDateString('es-CO', { day: 'numeric', month: 'short', timeZone: 'America/Bogota' })
}

/** Un abono anotado por error (solo mientras no se haya pagado ese mes). */
async function quitarAbono(a, m) {
  if (!await confirmar(`¿Quitar el abono de ${cop(m.monto)} a ${a.nombre} (${nombreMes(m.mes)})?`, { boton: 'Quitar abono', tono: 'peligro' })) return
  try {
    await api.delete(`/comisiones/abonos/${m.id}`)
    toast.success('Abono quitado')
    await cargarAnticipos()
    cargarListas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo quitar')
  }
}

/** El texto del confirm: comisión, anticipos y lo que de verdad se entrega. */
function textoPago(r, total) {
  const d = Math.min(Number(r?.anticipos?.debe) || 0, total)
  if (d <= 0) return `Total: ${cop(total)}`
  const sigue = (Number(r.anticipos.debe) || 0) - d
  return `Bonificación: ${cop(total)}\nMenos anticipos que se llevó: −${cop(d)}\nA entregar: ${cop(total - d)}`
    + (sigue > 0 ? `\n(Sigue debiendo ${cop(sigue)} de anticipos)` : '')
}

function toastPago(nombre, data) {
  const base = `${nombre}: ${data.pagadas} ${data.pagadas !== 1 ? 'bonificaciones' : 'bonificación'} pagada${data.pagadas !== 1 ? 's' : ''}`
  toast.success(data.anticipos_descontados > 0
    ? `${base}. Anticipos descontados ${cop(data.anticipos_descontados)}; a entregar ${cop(data.neto)}`
    : base, 6000)
}

// Una comisión se paga de tres maneras y no se distinguían en pantalla: se
// veía el desglose del pool aunque la orden no se hubiera pagado por pool.
// El resumen recibe las reglas de esa comisión (r): decía "5%" escrito a mano.
const FORMAS_PAGO = {
  restauracion_5: {
    etiqueta: 'Restauración',
    resumen:  (r) => `${num(r.pct_restauracion)}% del valor. No pasa por la bonificación de la tienda ni le suma a la meta.`,
    clase:    'bg-purple-100 text-purple-700',
  },
  restauracion_equipo: {
    etiqueta: 'Restauración de la tienda',
    resumen:  (r) => r.reparto_restauracion === 'autor_primero'
      ? `Del ${num(r.pct_restauracion)}% de la restauración, quien la hizo se lleva el ${num(r.parte_autor_restauracion)}% y el resto se parte igual entre los demás que estaban en la tienda ese día. No le suma a la meta.`
      : `El ${num(r.pct_restauracion)}% de la restauración se parte entre los que estaban en la tienda ese día: si son dos, ${num(r.pct_restauracion / 2)}% para cada uno. No le suma a la meta.`,
    clase:    'bg-purple-100 text-purple-700',
  },
  fuera_del_pool: {
    etiqueta: 'Fuera de la bonificación de la tienda',
    resumen:  () => 'Un supervisor la sacó de la bonificación de la tienda (con motivo, en el detalle de la orden): no suma a la meta ni a la bonificación de la tienda y no paga bonificación.',
    clase:    'bg-amber-100 text-amber-700',
  },
  rest_compartida: {
    etiqueta: 'Restauración compartida',
    resumen:  (r) => `Un independiente compartió con esta persona una restauración: cobra el ${num(r.pct_restauracion_compartida_persona)}% de la restauración entera, solo para ella. No se parte con la tienda ni le suma a la meta; el bolsón de los independientes la recibe entera aparte.`,
    clase:    'bg-purple-100 text-purple-700',
  },
  sin_meta_5: {
    etiqueta: 'Individual',
    resumen:  (r) => `Sin meta no hay bonificación de la tienda: cobra el ${num(r.pct_individual)}% de lo suyo, sin dividir.`,
    clase:    'bg-sky-100 text-sky-700',
  },
  reemplazo_ventas: {
    etiqueta: 'Reemplazo',
    resumen:  (r) => `La vendió cubriendo a alguien en esta tienda: cobra el ${num(r.pct_reemplazo)}% de lo que vendió esos días. Esa venta no suma a la meta ni a la bonificación de la tienda.`,
    clase:    'bg-sky-100 text-sky-700',
  },
  pool: {
    etiqueta: 'Bonificación de la tienda',
    resumen:  (r) => `Su parte de la bonificación de la tienda, igual que la de todos. Cuentan las ventas de la tienda cuyo cliente ya pagó ${laParte(r.meta_req_pagado_pct)}.`,
    clase:    'bg-gray-100 text-gray-600',
  },
  abono_almacen: {
    etiqueta: 'Le dejó un independiente',
    resumen:  (r) => `Su parte del ${num(r.almacen_pct)}% que dejó un independiente al compartir una venta con su tienda. No le suma a la meta.`,
    clase:    'bg-emerald-100 text-emerald-700',
  },
  independiente_5: {
    etiqueta: 'Independiente',
    resumen:  (r) => `Trabaja por su cuenta: ${num(r.indep_pct_venta)}% de su venta${r.iva_en_venta ? ` (÷${divisor(r.iva_divisor)})` : ''}, sobre el valor entero aunque la haya compartido con un almacén.`,
    clase:    'bg-sky-100 text-sky-700',
  },
  bolson_restauraciones: {
    etiqueta: 'Bolsón de restauraciones',
    resumen:  (r) => r.bolson_modo === 'se_reparte'
      ? `El ${num(r.indep_pct_bolson)}% de todas las restauraciones del mes, repartido entre los independientes. No cuelga de ninguna orden.`
      : `El ${num(r.indep_pct_bolson)}% de todas las restauraciones del mes, igual para cada independiente. No cuelga de ninguna orden.`,
    clase:    'bg-purple-100 text-purple-700',
  },
  parte_pool: {
    etiqueta: 'Parte del equipo',
    resumen:  () => 'Su parte de la bonificación de la tienda, igual que la de todos. Va aquí porque no tiene una venta propia por la cual pagársela: no vendió, o esas ya se le pagaron y la bonificación de la tienda creció después.',
    clase:    'bg-amber-100 text-amber-700',
  },
}
function formaPago(c) {
  const f = FORMAS_PAGO[c?.forma_pago] ?? FORMAS_PAGO.pool
  return { ...f, resumen: f.resumen(reglasDe(c ?? {})) }
}

/** El porcentaje con que se sacó una comisión que no va por el pool. */
function pctDeLaForma(c) {
  const r = reglasDe(c)
  if (c.abono_de_almacen) return r.almacen_pct
  if (c.forma_pago === 'rest_compartida') return r.pct_restauracion_compartida_persona
  if (c.forma_pago === 'restauracion_5' || c.forma_pago === 'restauracion_equipo') return r.pct_restauracion
  if (c.forma_pago === 'reemplazo_ventas') return r.pct_reemplazo
  return r.pct_individual
}

// El desglose de cada quien lo pinta DesgloseComision: la lista de renglones
// que había aquí se volvió dos barras, y las etiquetas viven con ellas.

/**
 * Una tarjeta del resumen es una persona EN UNA TIENDA.
 *
 * Quien pasa parte del mes cubriendo en otra tienda tiene comisiones en las
 * dos, y cada una es un reparto distinto: su pool, su equipo y su meta no son
 * los mismos. Con el id de la persona sola, las dos tarjetas compartían clave
 * y se pisaban al expandir o al pagar.
 */
function claveFila(r) {
  return `${r.vendedor_id}_${r.tienda_id}`
}

/**
 * Cómo se parte el pool, dicho con los días de verdad.
 *
 * Decía "÷ 4 asesores" leyendo el divisor de la meta, que ni sabe de
 * reemplazos ni se pone al día solo. El servidor manda el peso real: los
 * días suyos sobre los días de todo el equipo (en Pereira y Circunvalar,
 * los del trimestre entero, que es lo que hace que el pool se pague una
 * sola vez y no una por mes).
 */
function parteDelEquipo(c) {
  const todos = Number(c.partes_dias) || 0
  const suyos = Number(c.parte_dias) || 0
  if (todos <= 0) {
    return c.divisor_asesores > 1 ? `÷ ${c.divisor_asesores} asesores` : 'Toda la bonificación de la tienda'
  }
  const pct = Math.round(suyos / todos * 1000) / 10
  const de  = c.periodicidad === 'trimestral' ? 'del trimestre' : 'del mes'
  return `Su parte: ${suyos} de ${todos} días ${de} (${pct}%)`
}

// La meta es requisito para todo lo que sale del pool, se haya vendido o no.
function dependeDeLaMeta(c) {
  return ['pool', 'parte_pool'].includes(c?.forma_pago ?? 'pool')
}

async function pagarTodasListas(r) {
  const total = totalListasVendedor(r) + traidoQueSePagaCon(r)
  const d = Math.min(Number(r?.anticipos?.debe) || 0, total)
  const ok = await pedirConfirmacion({
    titulo: `Pagar ${r.listas} ${r.listas > 1 ? 'bonificaciones' : 'bonificación'}`,
    persona: r.vendedor_nombre,
    monto: total - d,
    texto: textoPago(r, total).replace(/^(A entregar|Total): .*$/m, '')
      + (traidoQueSePagaCon(r) > 0 ? `\nIncluye ${cop(traidoQueSePagaCon(r))} de meses anteriores que ya se pagaron.` : ''),
  })
  if (!ok) return
  pagandoListas.value = claveFila(r)
  try {
    // Con la tienda: si estuvo en dos, se paga la tarjeta que se pulsó.
    const { data } = await api.post('/comisiones/pagar-listas', {
      vendedor_id: r.vendedor_id, mes: mesActual.value, tienda_id: r.tienda_id || undefined,
    })
    toastPago(r.vendedor_nombre, data)
    await cargar()
    await cargarResumen()
  } catch (e) {
    toast.error(e.response?.data?.error || 'Error al pagar')
  } finally {
    pagandoListas.value = null
  }
}

async function guardarMeta(tiendaId) {
  const val = parseFloat(metaEdits.value[tiendaId])
  if (isNaN(val) || val < 0) { toast.error('Valor inválido'); return }
  guardandoMeta.value = tiendaId
  const meta = metas.value.find(m => m.tienda_id === tiendaId)
  const datos = {
    tienda_id:        tiendaId,
    mes:              mesActual.value,
    meta:             val,
    divisor_asesores: meta?.divisor_asesores ?? 1,
  }
  try {
    try {
      await api.post('/comisiones/metas', datos)
    } catch (e) {
      // El mes ya tiene pagos: el servidor pide confirmarlo a propósito.
      if (e.response?.status !== 409 || !e.response?.data?.requiere_confirmacion) throw e
      if (!await confirmar(e.response.data.message + '\n\n¿Cambiar la meta de todas formas?', { titulo: '¿Cambiar la meta de todas formas?', boton: 'Cambiar la meta', tono: 'aviso' })) return
      await api.post('/comisiones/metas', { ...datos, forzar: true })
    }
    toast.success('Meta guardada')
    await cargarMetas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error guardando meta')
  } finally {
    guardandoMeta.value = null
  }
}

/** Si la tienda liquida el pool cada mes o cada trimestre: queda guardado en la tienda. */
const guardandoPeriodicidad = ref(null)
async function cambiarPeriodicidad(meta, periodicidad) {
  if (!await confirmar(`¿${meta.nombre} pasa a liquidar la bonificación de la tienda ${periodicidad === 'trimestral' ? 'cada TRIMESTRE' : 'cada MES'}?`, { boton: 'Cambiar', tono: 'aviso' })) {
    await cargarMetas()
    return
  }
  guardandoPeriodicidad.value = meta.tienda_id
  try {
    await api.patch(`/comisiones/tiendas/${meta.tienda_id}/periodicidad`, { periodicidad })
    meta.periodicidad = periodicidad
    toast.success(`${meta.nombre}: ahora es ${periodicidad}`)
    await cargar()
    if (vistaTab.value === 'resumen') await cargarResumen()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo cambiar')
    await cargarMetas()
  } finally {
    guardandoPeriodicidad.value = null
  }
}

/** Un pago marcado por error vuelve a quedar sin pagar (queda en el historial). */
const deshaciendo = ref(null)
async function deshacerPago(c) {
  const motivo = prompt(`¿Deshacer el pago de ${c.vendedor_nombre} por ${cop(c.monto_comision)}?\nEscribe el motivo:`)
  if (motivo === null) return
  deshaciendo.value = c.id
  try {
    const { data } = await api.post(`/comisiones/${c.id}/deshacer-pago`, { motivo: motivo.trim() || null })
    toast.success('Pago deshecho')
    if (data.aviso) toast.info(data.aviso, 6000)
    cargarListas()
    await cargar()
    if (vistaTab.value === 'resumen') await cargarResumen()
  } catch (e) {
    toast.error(e.response?.data?.error || e.response?.data?.message || 'No se pudo deshacer')
  } finally {
    deshaciendo.value = null
  }
}

// ── Anticipos de comisión ───────────────────────────────────────────────────
const verAnticipos      = ref(false)
const anticipos         = ref([])
const cargandoAnticipos = ref(false)
const guardandoAnticipo = ref(false)
const formAnticipo      = ref({ vendedor_id: null, monto: '', activo: true, desde_mes: mesDeHoy() })

function mesDeHoy() {
  // En hora de Colombia, igual que el servidor.
  return new Date().toLocaleDateString('en-CA', { timeZone: 'America/Bogota' }).slice(0, 7)
}

async function cargarAnticipos() {
  cargandoAnticipos.value = true
  try {
    const { data } = await api.get('/comisiones/anticipos')
    anticipos.value = data
  } catch {
    toast.error('No se pudieron cargar los anticipos')
  } finally {
    cargandoAnticipos.value = false
  }
}

async function abrirAnticipos() {
  verAnticipos.value = !verAnticipos.value
  if (verAnticipos.value) await cargarAnticipos()
}

function editarConfigAnticipo(a) {
  formAnticipo.value = { vendedor_id: a.vendedor_id, monto: a.monto || '', activo: a.activo || !a.desde_mes, desde_mes: mesDeHoy() }
  toast.info(`Cambia el monto o apágalo y pulsa Guardar. Vale desde el mes que escojas.`, 4000)
}

async function guardarAnticipo() {
  const f = formAnticipo.value
  const monto = parseFloat(f.monto) || 0
  if (f.activo && monto <= 0) { toast.error('Escribe cuánto se lleva cada mes'); return }
  guardandoAnticipo.value = true
  try {
    await api.post('/comisiones/anticipos', {
      vendedor_id: f.vendedor_id, monto, activo: !!f.activo, desde_mes: f.desde_mes || undefined,
    })
    toast.success(f.activo ? 'Anticipo guardado' : 'Anticipo apagado')
    formAnticipo.value = { vendedor_id: null, monto: '', activo: true, desde_mes: mesDeHoy() }
    await cargarAnticipos()
    cargarListas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardandoAnticipo.value = false
  }
}

/** Lo que se llevó en un mes concreto, si no fue lo de siempre (0 = ese mes no tomó). */
// Hoja propia y no prompt(): el del navegador no deja sacar el teclado de números.
const anticipoMes = ref(null)   // { a, mes, mesFijo, monto, nota }
function corregirAnticipoMes(a, mes, actual) {
  anticipoMes.value = { a, mes: mes || mesDeHoy(), mesFijo: !!mes, monto: Math.round(actual || 0), nota: '' }
}
async function guardarAnticipoMes() {
  const f = anticipoMes.value
  if (!f?.mes || guardandoAnticipo.value) return
  guardandoAnticipo.value = true
  try {
    await api.put('/comisiones/anticipos/mes', {
      vendedor_id: f.a.vendedor_id, mes: f.mes, monto: Number(f.monto) || 0, nota: f.nota.trim() || null,
    })
    anticipoMes.value = null
    toast.success('Anticipo del mes corregido')
    await cargarAnticipos()
    cargarListas()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo corregir')
  } finally {
    guardandoAnticipo.value = false
  }
}

/** Quién cambió qué en comisiones este mes. */
const bitacora        = ref([])
const verBitacora     = ref(false)
const cargandoBitacora = ref(false)
const ACCIONES_BITACORA = {
  meta: 'Cambió la meta', compartidas: 'Cambió si se comparte', periodicidad: 'Cambió la periodicidad',
  equipo_entra: 'Entró al equipo', equipo_sale: 'Salió del equipo',
  movimiento_nuevo: 'Registró reemplazo/traslado', movimiento_editado: 'Corrigió reemplazo/traslado',
  movimiento_quitado: 'Quitó reemplazo/traslado', pago: 'Pagó una bonificación', pago_mes: 'Pagó el mes de alguien',
  deshacer_pago: 'Deshizo un pago', recalcular: 'Recalculó',
  anticipo_config: 'Cambió el anticipo de bonificación', anticipo_mes: 'Corrigió el anticipo de un mes',
  abono: 'Registró un abono de bonificación', abono_quitado: 'Quitó un abono de bonificación',
  fuera_del_pool: 'Sacó una orden de la bonificación de la tienda', vuelve_al_pool: 'Devolvió una orden a la bonificación de la tienda',
  trimestre_liquidado: 'Se liquidó el trimestre',
}
async function abrirBitacora() {
  verBitacora.value = !verBitacora.value
  if (!verBitacora.value) return
  await cargarBitacora()
}
async function cargarBitacora() {
  cargandoBitacora.value = true
  try {
    const { data } = await api.get('/comisiones/bitacora', { params: { mes: mesActual.value } })
    bitacora.value = data
  } catch {
    toast.error('No se pudo cargar el historial')
  } finally {
    cargandoBitacora.value = false
  }
}
// ── Hoja de Metas ────────────────────────────────────────────────────────
// verAnticipos / verBitacora siguen diciendo qué pestaña está a la vista
// (registrar un abono recarga los anticipos solo si se están mirando).
function abrirHojaMetas() {
  mostrarMetas.value = true
  cargarTodosVendedores()
  irAPestanaMetas(pestanaMetas.value)
}
function cerrarHojaMetas() {
  mostrarMetas.value = false
  verAnticipos.value = false
  verBitacora.value = false
}
function irAPestanaMetas(p) {
  pestanaMetas.value = p
  verAnticipos.value = p === 'anticipos'
  verBitacora.value = p === 'historial'
  if (p === 'anticipos') cargarAnticipos()
  if (p === 'historial') cargarBitacora()
}
async function cambiarMesEnMetas() {
  await cambiarMes()
  if (pestanaMetas.value === 'historial') cargarBitacora()
}
// Con la hoja abierta la página de atrás no se mueve, y Escape la cierra.
watch(mostrarMetas, v => { document.body.style.overflow = v ? 'hidden' : '' })
function escHojaMetas(e) {
  if (e.key === 'Escape' && mostrarMetas.value) cerrarHojaMetas()
}
onMounted(() => window.addEventListener('keydown', escHojaMetas))
onBeforeUnmount(() => {
  window.removeEventListener('keydown', escHojaMetas)
  document.body.style.overflow = ''
})
function detalleBitacora(b) {
  const d = b.detalle || {}
  if ('antes' in d && 'despues' in d && typeof d.antes !== 'object') return `${d.antes ?? '—'} → ${d.despues}`
  if (d.despues && typeof d.despues === 'object' && 'monto' in d.despues) {
    return d.despues.activo ? `${cop(d.despues.monto)} cada mes` : 'apagado'
  }
  if (d.monto != null) return cop(d.monto) + (d.motivo ? ` · ${d.motivo}` : '')
  if (d.desde) return `${d.desde} a ${d.hasta ?? 'sin fecha'}`
  return ''
}

/**
 * Prende o apaga el reparto de una tienda.
 *
 * Cambia lo que cobra su gente, así que se recarga todo: las tarjetas del
 * resumen se calculan con esto y quedarían mostrando la cuenta vieja.
 */
async function cambiarCompartidas(meta, comparte) {
  guardandoCompartidas.value = meta.tienda_id
  try {
    await api.patch(`/comisiones/tiendas/${meta.tienda_id}/compartidas`, { comparte })
    meta.comisiones_compartidas = comparte
    toast.success(comparte
      ? `${meta.nombre}: la bonificación ahora se reparte entre el equipo`
      : `${meta.nombre}: cada uno cobra el ${num(reglasDe(meta).pct_individual)}% de lo suyo`)
    await cargar()
    if (vistaTab.value === 'resumen') await cargarResumen()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo cambiar')
    await cargarMetas()
  } finally {
    guardandoCompartidas.value = null
  }
}

async function agregarAsesor(tiendaId) {
  const vendedorId = agregandoAsesor.value[tiendaId]
  if (!vendedorId) return
  guardandoAsesor.value = tiendaId
  try {
    await api.post('/comisiones/asesores-asignados', {
      tienda_id:   tiendaId,
      mes:         mesActual.value,
      vendedor_id: vendedorId,
    })
    agregandoAsesor.value[tiendaId] = null
    await recargarPorCambioDeReparto()
  } catch (e) {
    toast.error(e.response?.data?.message || 'Error agregando asesor')
  } finally {
    guardandoAsesor.value = null
  }
}

async function quitarAsesor(asesorId) {
  removiendoAsesor.value = asesorId
  try {
    // Va el mes que se está viendo: la lista puede venir arrastrada de un mes
    // anterior, y sin esto se le quitaría el asesor a ese mes ya pagado.
    await api.delete(`/comisiones/asesores-asignados/${asesorId}`, { params: { mes: mesActual.value } })
    await recargarPorCambioDeReparto()
  } catch {
    toast.error('Error eliminando asesor')
  } finally {
    removiendoAsesor.value = null
  }
}

async function cambiarVista(vista) {
  vistaTab.value = vista
  if (vista === 'resumen') {
    await cargarResumen()
  }
}

// ── Filtro de persona ────────────────────────────────────────────────────────
// Antes "Por vendedor" era otra pestaña encima de Pendientes/Listas/Pagadas.
// Ahora es un filtro que vale en las tres (usuario, 2026-12-01): en "Por pagar"
// recorta las tarjetas aquí mismo; en Pendientes y Pagadas pide al servidor
// solo lo de esa persona, como hacía la pestaña.
const vendedorSel = ref(null)
const menuMas     = ref(false)
const verIndependientes = ref(false)

/** Lo que cobran los independientes en el mes, para el renglón cerrado de Resumen. */
const totalIndependientes = computed(() => (indepData.value?.independientes ?? [])
  .reduce((s, i) => s + (Number(i.comision) || 0), 0))

/**
 * Los meses del selector: los últimos 13 hasta hoy y, si el escogido no cae
 * ahí (se escogió en Metas, por ejemplo), también ese.
 */
function mesesDelSelector(escogido) {
  const [a, m] = mesDeHoy().split('-').map(Number)
  const meses = []
  for (let i = 0; i < 13; i++) {
    const d = new Date(a, m - 1 - i, 1)
    meses.push(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`)
  }
  if (escogido && !meses.includes(escogido)) meses.push(escogido)
  return meses.sort().reverse()
}

/** Las pestañas: una sola barra. "lista" es Listas: lo que ya se puede pagar. */
function irAPestana(t) {
  if (t === 'resumen') { cambiarVista('resumen'); return }
  vistaTab.value = 'estado'
  tab.value = t
}

async function cambiarPersona() {
  // En "Por pagar" no hace falta pedir nada: las tarjetas ya están.
  await cargar()
}

// ── Computed ───────────────────────────────────────────────────────────────────
const filtradas = computed(() => {
  let list = comisiones.value
  if (vendedorSel.value) {
    list = list.filter(c => c.vendedor_id === vendedorSel.value)
  }
  return list.filter(c => (c.estado_calculado ?? c.estado) === tab.value)
})

/** Las tarjetas de "Por pagar" con el filtro de persona puesto. */
const porPagarVisibles = computed(() => vendedorSel.value
  ? porPagar.value.filter(p => p.vendedor_id === vendedorSel.value)
  : porPagar.value)

/** El total de arriba de "Por pagar": de todos, o de la persona escogida. */
const totalesPorPagar = computed(() => {
  if (!vendedorSel.value) {
    const descuenta = Number(listasData.value.se_descuenta) || 0
    return { bonificacion: totalPorPagar.value, descuenta, entregar: descuenta > 0 ? Number(listasData.value.entregar) || 0 : totalPorPagar.value }
  }
  const sum = k => porPagarVisibles.value.reduce((s, p) => s + (Number(p[k]) || 0), 0)
  return { bonificacion: sum('lista'), descuenta: sum('se_descuenta'), entregar: sum('entregar') }
})

/**
 * A quién se puede escoger en el filtro: los del mes y, en "Por pagar", también
 * quien tiene algo por pagar de meses atrás (no siempre vendió este mes).
 */
const personasDelFiltro = computed(() => {
  const mapa = new Map()
  for (const v of vendedores.value) mapa.set(v.id, v.nombre)
  for (const p of porPagar.value) if (!mapa.has(p.vendedor_id)) mapa.set(p.vendedor_id, p.vendedor_nombre)
  return [...mapa].map(([id, nombre]) => ({ id, nombre })).sort((a, b) => String(a.nombre).localeCompare(String(b.nombre), 'es'))
})

const badges = computed(() => ({
  pendiente: comisiones.value.filter(c => (c.estado_calculado ?? c.estado) === 'pendiente').length,
  // Las de "Por pagar" van por persona: el número es a cuántos hay que pagarles.
  lista:     porPagar.value.length,
  pagada:    comisiones.value.filter(c => (c.estado_calculado ?? c.estado) === 'pagada').length,
}))

// ── Resumen computed ───────────────────────────────────────────────────────────
const resumenFiltro = ref('vendedor') // 'general' | 'tienda' | 'vendedor'

// ── Lo de antes que entra en el mismo pago (usuario, 2026-12-18) ─────────────
// Resumen va por mes de venta: la R-1132 (octubre, pagada el 12 dic) no salía
// en noviembre, que es lo que miran antes del 20 para saber cuánto pagar. Ahora
// el mes que se paga en el próximo pago (y el que toca hoy) muestra aparte lo
// de meses anteriores que ya está listo y no se ha pagado. Sale de Listas: no
// se calcula nada nuevo y no suma a las cifras del mes.
const porPagarTodo = ref(null)
const fuenteLoDeAntes = computed(() => (!mesListas.value && listasData.value.personas) ? listasData.value : porPagarTodo.value)

function mesSiguiente(m) {
  const [a, mm] = m.split('-').map(Number)
  return mm === 12 ? `${a + 1}-01` : `${a}-${String(mm + 1).padStart(2, '0')}`
}

/** Solo en el mes que toca pagar hoy y en el del próximo pago: los viejos ya pasaron. */
const muestraLoDeAntes = computed(() => {
  const toca = fuenteLoDeAntes.value?.mes_que_toca
  const mes = mesActual.value
  return !!(toca && mes && (mes === toca || mes === mesSiguiente(toca)))
})

const bloquesDeAntes = computed(() => {
  if (!muestraLoDeAntes.value) return []
  return (fuenteLoDeAntes.value?.personas ?? [])
    .flatMap(p => p.bloques.flatMap(b => {
      const quien = { vendedor_id: b.vendedor_id ?? p.vendedor_id, vendedor_nombre: b.vendedor_nombre ?? p.vendedor_nombre }
      // Lo de un mes ya pagado viene dentro del bloque del mes que toca.
      const traidos = (b.de_antes ?? []).map(d => ({
        ...b, ...quien, mes: d.mes, lista: d.lista, se_cobra_el: d.se_cobra_el, de_antes: [], traido: true,
        ordenes_listas: (b.ordenes_listas ?? []).filter(o => o.de_mes === d.mes),
      }))
      const propio = { ...b, ...quien,
        lista: (Number(b.lista) || 0) - (b.de_antes ?? []).reduce((s, d) => s + (Number(d.lista) || 0), 0),
        ordenes_listas: (b.ordenes_listas ?? []).filter(o => !o.de_mes) }
      return [propio, ...traidos]
    }))
    .filter(b => b.mes < mesActual.value && Number(b.lista) > 0)
    .sort((a, b) => a.mes.localeCompare(b.mes))
})

const mismaTarjeta = (r, b) => Number(b.vendedor_id) === Number(r.vendedor_id)
  && (Number(b.tienda_id) === Number(r.tienda_id) || (b.es_independiente && r.es_independiente))

function deAntesDe(r) {
  return bloquesDeAntes.value.filter(b => mismaTarjeta(r, b))
}
const totalDeAntes = bloques => bloques.reduce((s, b) => s + (Number(b.lista) || 0), 0)

/**
 * Lo de meses ya pagados que se paga al pulsar Pagar en el mes que toca: el
 * servidor lo paga con ese mes (no los meses que nunca se pagaron, que siguen
 * yendo primero, desde Listas).
 */
function traidoQueSePagaCon(r) {
  if (mesActual.value !== fuenteLoDeAntes.value?.mes_que_toca) return 0
  return totalDeAntes(deAntesDe(r).filter(b => b.traido))
}

/** Quien tiene algo de antes pero nada en este mes: sin esto no saldría en ninguna tarjeta. */
const soloDeAntes = computed(() => {
  const sueltos = bloquesDeAntes.value.filter(b => !resumenData.value.some(r => mismaTarjeta(r, b)))
  const porPersona = new Map()
  for (const b of sueltos) {
    const k = `${b.vendedor_id}_${b.tienda_id}`
    if (!porPersona.has(k)) porPersona.set(k, { clave: k, vendedor_nombre: b.vendedor_nombre, tienda_nombre: b.tienda_nombre, bloques: [] })
    porPersona.get(k).bloques.push(b)
  }
  return [...porPersona.values()]
})

/** Las órdenes de un bloque y, si el monto no sale todo de ellas, la parte del equipo o del bolsón. */
function lineasDelBloque(b) {
  const ordenes = (b.ordenes_listas ?? []).filter(o => o.orden_id)
  const deOrdenes = ordenes.reduce((s, o) => s + (Number(o.monto_comision) || 0), 0)
  const resto = Math.round((Number(b.lista) || 0) - deOrdenes)
  return { ordenes, resto: resto > 1 ? resto : 0 }
}

const totalGeneral = computed(() => ({
  comision: resumenData.value.reduce((s, r) => s + r.comision_total, 0),
  ventas:   resumenData.value.reduce((s, r) => s + r.total_ventas, 0),
  ordenes:  resumenData.value.reduce((s, r) => s + r.total_ordenes, 0),
  asesores: resumenData.value.length,
  pendientes: resumenData.value.reduce((s, r) => s + r.pendientes, 0),
  listas:     resumenData.value.reduce((s, r) => s + r.listas, 0),
  pagadas:    resumenData.value.reduce((s, r) => s + r.pagadas, 0),
}))

const resumenPorTienda = computed(() => {
  const map = {}
  for (const r of resumenData.value) {
    if (!map[r.tienda_id]) {
      map[r.tienda_id] = {
        tienda_id:      r.tienda_id,
        tienda_nombre:  r.tienda_nombre,
        comision_total: 0,
        total_ventas:   0,
        // Las restauraciones no le suman a la meta, así que el total de la
        // tienda no se puede leer como avance contra ella sin separarlas.
        total_restauraciones: 0,
        total_ordenes:  0,
        pendientes:     0,
        listas:         0,
        pagadas:        0,
        vendedores:     [],
      }
    }
    const t = map[r.tienda_id]
    t.comision_total += r.comision_total
    t.total_ventas   += r.total_ventas
    t.total_restauraciones += (r.ordenes ?? [])
      .filter(o => o.es_restauracion)
      .reduce((s, o) => s + Number(o.valor_orden || 0), 0)
    t.total_ordenes  += r.total_ordenes
    t.pendientes     += r.pendientes
    t.listas         += r.listas
    t.pagadas        += r.pagadas
    t.vendedores.push(r)
  }
  return Object.values(map).sort((a, b) => b.comision_total - a.comision_total)
})

const expandidosTienda = ref(new Set())
function toggleExpandTienda(id) {
  if (expandidosTienda.value.has(id)) expandidosTienda.value.delete(id)
  else expandidosTienda.value.add(id)
}

function vendedoresDisponibles(tiendaId) {
  const meta = metas.value.find(m => m.tienda_id === tiendaId)
  const yaAsignados = new Set((meta?.asesores ?? []).map(a => a.vendedor_id))
  return todosVendedores.value.filter(v => !yaAsignados.has(v.id))
}

// ── Helpers ────────────────────────────────────────────────────────────────────
function cop(v) {
  if (!v && v !== 0) return '—'
  return new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(v)
}

// Llegan dos clases de fecha: un día ('2026-08-10', fecha_venta de las
// tiendas) o un momento con hora en UTC ('2026-08-10 19:30:00' de la base, o
// '2026-08-10T19:30:00.000000Z'): las restauraciones de los independientes
// traen el created_at de la orden. Antes a todo se le pegaba 'T12:00:00' y el
// momento salía "Invalid Date". Al momento se le saca el día en Colombia.
function fmtFecha(f) {
  if (!f) return '—'
  const s = String(f)
  const dia = s.length === 10
    ? s
    : fechaBogota(/[zZ]|[+-]\d\d:?\d\d$/.test(s) ? s : s.replace(' ', 'T') + 'Z')
  const d = new Date(dia + 'T12:00:00')
  if (Number.isNaN(d.getTime())) return '—'
  return d.toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })
}

function diasLabel(c) {
  if (c.estado_calculado === 'pagada') {
    return { text: 'Pagada', color: 'text-gray-600', bg: 'bg-gray-100' }
  }
  const d = c.dias_restantes
  if (d > 0)  return { text: `${d}d restantes`, color: 'text-amber-700', bg: 'bg-amber-100' }
  if (d === 0) return { text: 'Disponible hoy', color: 'text-green-700', bg: 'bg-green-100' }
  return { text: `${Math.abs(d)}d atrasada`, color: 'text-red-600', bg: 'bg-red-100' }
}

function toggleExpand(id) {
  if (expandidos.value.has(id)) expandidos.value.delete(id)
  else expandidos.value.add(id)
}

function toggleExpandRes(id) {
  if (expandidosRes.value.has(id)) expandidosRes.value.delete(id)
  else expandidosRes.value.add(id)
}

/**
 * Cuánto de la tarjeta del Resumen ya se pagó, cuánto está listo y cuánto
 * espera (usuario, 2026-12-18: "a Resumen le falta información"). Al
 * independiente no le cuadra sumando sus órdenes (el bolsón no cuelga de
 * ellas): manda la cifra del servidor, como en totalListasVendedor.
 */
function montosResumen(r) {
  if (r.es_independiente) {
    const total = Number(r.comision_total) || 0
    return {
      pagada:    Number(r.comision_pagada) || 0,
      lista:     Number(r.comision_lista) || 0,
      pendiente: Math.max(0, total - (Number(r.comision_lista_total) || 0)),
    }
  }
  const suma = e => r.ordenes.filter(o => o.estado === e).reduce((s, o) => s + (Number(o.monto_comision) || 0), 0)
  return { pagada: suma('pagada'), lista: suma('lista'), pendiente: suma('pendiente') }
}

/**
 * Lo que viene de un mes anterior: está listo y su día de pago ya pasó (no se
 * pagó a tiempo o el cliente completó la mitad después). Se marca en rojo,
 * igual que los meses atrasados de Listas.
 */
function atrasadasResumen(r) {
  return r.ordenes.filter(o => o.estado === 'lista' && o.atrasada)
}

/** Las órdenes de la tarjeta por estado, como "Órdenes que entran" / "Todavía no cuentan" de Listas. */
function gruposResumen(r) {
  const grupos = [
    { estado: 'lista',     titulo: 'Listas para pagar', uno: 'lista para pagar', varios: 'listas para pagar', clase: 'text-green-700' },
    { estado: 'pendiente', titulo: 'Todavía no cuentan', uno: 'todavía no cuenta', varios: 'todavía no cuentan', clase: 'text-amber-700' },
    { estado: 'pagada',    titulo: 'Ya pagadas',         uno: 'ya pagada',         varios: 'ya pagadas',         clase: 'text-gray-500' },
  ]
  return grupos
    .map(g => {
      // Lo atrasado primero: es lo que no puede volver a quedarse.
      const items = r.ordenes.filter(o => o.estado === g.estado)
        .sort((a, b) => Number(!!b.atrasada) - Number(!!a.atrasada))
      return { ...g, items, total: items.reduce((s, o) => s + (Number(o.monto_comision) || 0), 0) }
    })
    .filter(g => g.items.length)
}

/** Por qué una orden del Resumen todavía no se paga, con las reglas de su tarjeta. */
function porQueEsperaResumen(r, o) {
  const reglas = reglasDe(r)
  if (!o.req_50_pct) {
    const base = Number(o.valor_orden_entera) || Number(o.valor_orden) || 0
    const falta = Math.max(0, Math.ceil(base * (Number(reglas.req_pagado_pct) || 0) - (Number(o.pagado_orden) || 0)))
    return falta > 0 ? `Le faltan ${cop(falta)} para ${laParte(reglas.req_pagado_pct)}` : `Lleva ${o.pct_pagado}% pagado`
  }
  if (!o.req_mes_vencido) return `Se paga el ${diaCorto(o.fecha_disponible)}`
  if (r.periodicidad === 'trimestral') return 'Espera el cierre del trimestre'
  return o.meta_cumplida === false ? 'No llegó a la meta' : 'Espera la meta'
}

// ── Exportación a Excel ──────────────────────────────────────────────────────
// El botón "Excel" abre una hoja con tres libros, cada uno dicho en palabras.
// Antes era un solo botón que bajaba cosas distintas según la pestaña (en
// Listas lo por pagar, en las demás el mes de la pantalla, recortado por sus
// filtros): a una persona le bajó octubre queriendo Listas (2026-10-29), y el
// mes solo se podía escoger en Resumen. Ahora se escoge qué y de qué mes, y
// el mes completo sale entero, sin los filtros de la pantalla.
//   · Lo que se va a pagar → utils/excelListas.js
//   · Pagos pendientes     → utils/excelPendientes.js (estado de cuenta por persona)
//   · Un mes completo      → utils/excelComisiones.js
//   · Una tienda           → utils/excelTienda.js (para mandárselo al equipo)
//   · Cómo va el mes       → utils/excelComoVa.js (el mes en curso, estimado)
// Los datos se piden frescos al servidor: el archivo no depende de lo que la
// pantalla haya cargado antes.
const exportando = ref(false)
const hojaExcel  = ref(false)
const excelOpcion    = ref('listas')   // listas | pendientes | mes | tienda | persona | como_va
const excelMesListas = ref('')         // '' = todo lo que hay por pagar
const excelMes       = ref(mesDeHoy())
const excelVendedor  = ref('')         // '' = todas las personas
const excelPersonas  = ref([])

const enListas = computed(() => vistaTab.value === 'estado' && tab.value === 'lista')

async function cargarPersonasExcel() {
  excelPersonas.value = []
  if (!excelMes.value) return
  try {
    const { data } = await api.get('/comisiones/vendedores', { params: { mes: excelMes.value }, silencioso: true })
    excelPersonas.value = data ?? []
    if (excelVendedor.value && !excelPersonas.value.some(p => p.id === excelVendedor.value)) excelVendedor.value = ''
  } catch { /* sin la lista se baja el mes entero */ }
}

/** Abre la hoja con lo que se estaba mirando ya escogido. */
function abrirExcel() {
  excelOpcion.value    = enListas.value ? 'listas' : 'mes'
  excelMesListas.value = mesListas.value
  excelMes.value       = mesActual.value
  excelVendedor.value  = vendedorSel.value || ''
  excelMesTienda.value = mesListas.value || mesActual.value
  excelMesPersona.value = mesListas.value || mesActual.value
  // Los pagos pendientes se vuelven a pedir al abrir: pudieron pagar algo.
  pendientesParaMandar.value = null
  opcionesCargadas.value = false
  excelPendDe.value = ''
  if (excelQueTienda.value === 'pendientes' || excelQuePersona.value === 'pendientes') cargarPendientesParaMandar()
  hojaExcel.value = true
  cargarPersonasExcel()
  cargarTiendasExcel()
  cargarPersonasDelMes()
}

async function exportarExcelListas(mes) {
  const { data } = await api.get('/comisiones/por-pagar', {
    params: { detalle: 1, ...(mes ? { mes } : {}) },
  })
  if (!data.personas?.length) {
    toast.error(mes ? `No hay nada por pagar de ${nombreMes(mes)}.` : 'No hay nada listo para pagar.')
    return false
  }
  const meses = [...new Set([data.mes_que_toca, ...data.personas.flatMap(p => p.bloques.map(b => b.mes))])]
  const reglas = Object.fromEntries(await Promise.all(meses.map(async m => [m, await cargarReglasVigentes(m)])))
  const { exportarListasExcel } = await import('@/utils/excelListas')
  await exportarListasExcel({ porPagar: data, reglas, generadoPor: auth.usuario?.nombre })
  return true
}

async function exportarExcelDelMes(mes, vendedorId) {
  const [cRes, iRes, mRes, rRes, reglas] = await Promise.all([
    api.get('/comisiones', { params: { mes } }),
    api.get('/comisiones/independientes', { params: { mes } }).catch(() => ({ data: null })),
    api.get('/comisiones/metas', { params: { mes } }),
    api.get('/comisiones/reemplazos', { params: { mes } }).catch(() => ({ data: {} })),
    cargarReglasVigentes(mes),
  ])

  const filtros = {
    vista:          'mes',
    estado:         null,
    vendedorId:     vendedorId || null,
    vendedorNombre: vendedorId ? (excelPersonas.value.find(p => p.id === vendedorId)?.nombre ?? null) : null,
    agrupacion:     null,
  }

  const hayAlgo = (cRes.data ?? []).some(c => !filtros.vendedorId || c.vendedor_id === filtros.vendedorId)
  if (!hayAlgo && !(iRes.data?.independientes?.length)) {
    toast.error(`No hay bonificaciones en ${nombreMes(mes)}${filtros.vendedorNombre ? ' de ' + filtros.vendedorNombre : ''}.`)
    return false
  }

  await exportarComisionesExcel({
    mes,
    comisiones:  cRes.data ?? [],
    indep:       (iRes.data?.independientes?.length || iRes.data?.almacenes?.length) ? iRes.data : null,
    metas:       mRes.data ?? [],
    reemplazos:  rRes.data?.reemplazos ?? [],
    reparto:     Object.fromEntries((rRes.data?.reparto ?? []).map(r => [r.tienda_id, r])),
    reglas,
    filtros,
    generadoPor: auth.usuario?.nombre,
  })
  return true
}

// Una tienda en un mes, para mandárselo a sus vendedores (dueño, 2026-11-05:
// "un Excel de agosto de El Edén y se lo envío a Sebastián y Gladys").
const excelMesTienda = ref('')
const excelTienda    = ref('')
const excelTiendas   = ref([])

async function cargarTiendasExcel() {
  excelTiendas.value = []
  if (!excelMesTienda.value) return
  try {
    const { data } = await api.get('/comisiones/libro-tienda', { params: { mes: excelMesTienda.value }, silencioso: true })
    excelTiendas.value = data ?? []
    // "t:5" una tienda, "i:24" un independiente (dueño, 2026-11-05: "también
    // los independientes, a cada uno, porque no pertenecen a tiendas").
    const clave = t => `${t.tipo === 'independiente' ? 'i' : 't'}:${t.id}`
    if (!excelTiendas.value.some(t => clave(t) === excelTienda.value)) excelTienda.value = ''
  } catch { /* se escoge de nuevo */ }
}

async function exportarExcelTienda() {
  const [tipo, id] = String(excelTienda.value).split(':')
  const [{ data }, reglas] = await Promise.all([
    api.get('/comisiones/libro-tienda', { params: { mes: excelMesTienda.value, ...(tipo === 'i' ? { independiente_id: id } : { tienda_id: id }) } }),
    cargarReglasVigentes(excelMesTienda.value),
  ])
  if (data.es_independiente ? !data.comision_mes && !data.ordenes?.length : !data.personas?.length) {
    toast.error(`${data.es_independiente ? data.vendedor_nombre : data.tienda_nombre} no tiene bonificaciones en ${nombreMes(excelMesTienda.value)}.`)
    return false
  }
  const { exportarTiendaExcel } = await import('@/utils/excelTienda')
  await exportarTiendaExcel({ libro: data, reglas, generadoPor: auth.usuario?.nombre })
  return true
}

// Una persona, con todas las tiendas donde estuvo en el mes (dueño,
// 2026-11-05: quien cubrió media mes en otra tienda recibía dos archivos). En
// el Excel de cada tienda sigue saliendo igual.
const excelMesPersona  = ref('')
const excelPersona     = ref('')
const excelPersonasMes = ref([])

async function cargarPersonasDelMes() {
  excelPersonasMes.value = []
  if (!excelMesPersona.value) return
  try {
    const { data } = await api.get('/comisiones/vendedores', { params: { mes: excelMesPersona.value }, silencioso: true })
    excelPersonasMes.value = data ?? []
    if (!excelPersonasMes.value.some(p => p.id === excelPersona.value)) excelPersona.value = ''
  } catch { /* se escoge de nuevo */ }
}

async function exportarExcelPersona() {
  const [{ data }, reglas] = await Promise.all([
    api.get('/comisiones/libro-tienda', { params: { mes: excelMesPersona.value, persona_id: excelPersona.value } }),
    cargarReglasVigentes(excelMesPersona.value),
  ])
  const vacio = data.es_persona ? !data.tiendas?.length : (!data.comision_mes && !data.ordenes?.length)
  if (vacio) {
    toast.error(`${data.vendedor_nombre} no tiene bonificaciones en ${nombreMes(excelMesPersona.value)}.`)
    return false
  }
  const { exportarTiendaExcel } = await import('@/utils/excelTienda')
  await exportarTiendaExcel({ libro: data, reglas, generadoPor: auth.usuario?.nombre })
  return true
}

async function exportarExcelComoVa() {
  const mes = mesDeHoy()
  const [cRes, iRes, mRes, reglas] = await Promise.all([
    api.get('/comisiones', { params: { mes } }),
    api.get('/comisiones/independientes', { params: { mes } }).catch(() => ({ data: null })),
    api.get('/comisiones/metas', { params: { mes, avance: 1 } }),
    cargarReglasVigentes(mes),
  ])
  const { exportarComoVaExcel } = await import('@/utils/excelComoVa')
  await exportarComoVaExcel({
    mes,
    comisiones:  cRes.data ?? [],
    metas:       mRes.data ?? [],
    indep:       iRes.data?.independientes?.length ? iRes.data : null,
    reglas,
    generadoPor: auth.usuario?.nombre,
  })
  return true
}

// Pagos pendientes (usuario, 2026-11-23): un estado de cuenta por persona con
// meses atrasados y abonos a medias: cuánto le toca, cuánto ya se le dio y
// cuánto falta, más lo que todavía no se puede pagar (utils/excelPendientes.js).
// filtro: { tiendaId } o { vendedorId } con `para` (el nombre), para mandarle a
// una tienda, un independiente o una persona solo lo suyo (usuario, 2026-11-25).
async function exportarExcelPendientes(filtro = null) {
  // La cuenta de 12 meses tarda: se guarda mientras la hoja siga abierta, así
  // sacar el de otra tienda o persona después es inmediato.
  const todo = pendientesParaMandar.value ??= (await api.get('/comisiones/pagos-pendientes')).data
  const { exportarPendientesExcel, hayPendientes, soloDe } = await import('@/utils/excelPendientes')
  const data = filtro ? soloDe(todo, filtro) : todo
  if (!hayPendientes(data)) {
    toast.error(filtro?.para ? `${filtro.para} no tiene bonificaciones pendientes por pagar.` : 'No hay bonificaciones pendientes por pagar.')
    return false
  }
  const meses = [...new Set([
    data.por_pagar?.mes_que_toca,
    ...(data.por_pagar?.personas ?? []).flatMap(p => p.bloques.map(b => b.mes)),
    ...(data.todavia_no ?? []).map(t => t.mes),
  ].filter(Boolean))]
  const reglas = Object.fromEntries(await Promise.all(meses.map(async m => [m, await cargarReglasVigentes(m)])))
  await exportarPendientesExcel({ datos: data, reglas, generadoPor: auth.usuario?.nombre, para: filtro?.para ?? null })
  return true
}

// En "Una tienda o un independiente" y en "Una persona" se escoge qué
// mandar: la bonificación de un mes o sus pagos pendientes (todos los meses).
const excelQueTienda  = ref('mes')   // mes | pendientes
const excelQuePersona = ref('mes')
const excelTiendaPend  = ref('')     // "t:5" una tienda, "i:24" un independiente
const excelPersonaPend = ref('')
// En la opción "Pagos pendientes" misma (usuario, 2026-11-25): todos, o solo
// una tienda, un independiente o una persona, para mandárselo. '' = todos;
// "t:5" tienda, "i:24" independiente, "p:7" persona (de todas sus tiendas).
const excelPendDe = ref('')
// Los independientes ya salen en su grupo: no se repiten entre las personas.
const personasDePendientes = computed(() => {
  const indep = new Set(opcionesPendientes.value.independientes.map(i => i.id))
  return opcionesPendientes.value.personas.filter(p => !indep.has(p.id))
})
const pendientesParaMandar = ref(null)
const cargandoPendientes   = ref(false)
const opcionesPendientes   = ref({ tiendas: [], independientes: [], personas: [] })

// La lista de "De quién" sale de una consulta liviana (2026-11-25): antes se
// pedía la cuenta entera de 12 meses solo para llenarla y se quedaba
// "Cargando…" un buen rato. La cuenta se pide al descargar, una vez por hoja.
const opcionesCargadas = ref(false)
async function cargarPendientesParaMandar() {
  if (opcionesCargadas.value || cargandoPendientes.value) return
  cargandoPendientes.value = true
  try {
    const { data } = await api.get('/comisiones/pagos-pendientes/quienes', { silencioso: true })
    opcionesPendientes.value = { tiendas: [], independientes: [], personas: [], ...(data ?? {}) }
    opcionesCargadas.value = true
  } catch {
    toast.error('No se pudieron cargar los pagos pendientes.')
  } finally {
    cargandoPendientes.value = false
  }
}

function elegirQueMandar(donde, que) {
  if (donde === 'tienda') excelQueTienda.value = que
  else excelQuePersona.value = que
  if (que === 'pendientes') cargarPendientesParaMandar()
}

function filtroDePendientes() {
  const o = opcionesPendientes.value
  if (excelOpcion.value === 'persona') {
    const id = Number(excelPersonaPend.value)
    return { vendedorId: id, para: o.personas.find(p => p.id === id)?.nombre ?? null }
  }
  const valor = excelOpcion.value === 'pendientes' ? excelPendDe.value : excelTiendaPend.value
  if (!valor) return null
  if (String(valor).startsWith('p:')) {
    const id = Number(String(valor).slice(2))
    return { vendedorId: id, para: o.personas.find(p => p.id === id)?.nombre ?? null }
  }
  const [tipo, idTexto] = String(valor).split(':')
  const id = Number(idTexto)
  return tipo === 'i'
    ? { vendedorId: id, para: o.independientes.find(p => p.id === id)?.nombre ?? null }
    : { tiendaId: id, para: o.tiendas.find(t => t.id === id)?.nombre ?? null }
}

async function descargarExcel() {
  if (excelOpcion.value === 'mes' && !excelMes.value) {
    toast.error('Escoge el mes.')
    return
  }
  const pendTienda  = excelOpcion.value === 'tienda' && excelQueTienda.value === 'pendientes'
  const pendPersona = excelOpcion.value === 'persona' && excelQuePersona.value === 'pendientes'
  if (pendTienda && !excelTiendaPend.value) {
    toast.error('Escoge la tienda o el independiente.')
    return
  }
  if (pendPersona && !excelPersonaPend.value) {
    toast.error('Escoge la persona.')
    return
  }
  if (excelOpcion.value === 'tienda' && !pendTienda && (!excelMesTienda.value || !excelTienda.value)) {
    toast.error('Escoge el mes y la tienda.')
    return
  }
  if (excelOpcion.value === 'persona' && !pendPersona && (!excelMesPersona.value || !excelPersona.value)) {
    toast.error('Escoge el mes y la persona.')
    return
  }
  exportando.value = true
  try {
    const listo = excelOpcion.value === 'listas' ? await exportarExcelListas(excelMesListas.value)
      : excelOpcion.value === 'pendientes' ? await exportarExcelPendientes(filtroDePendientes())
      : pendTienda || pendPersona ? await exportarExcelPendientes(filtroDePendientes())
      : excelOpcion.value === 'mes' ? await exportarExcelDelMes(excelMes.value, excelVendedor.value)
      : excelOpcion.value === 'tienda' ? await exportarExcelTienda()
      : excelOpcion.value === 'persona' ? await exportarExcelPersona()
      : await exportarExcelComoVa()
    if (listo) hojaExcel.value = false
  } catch {
    toast.error('No se pudo generar el Excel.')
  } finally {
    exportando.value = false
  }
}

onMounted(() => {
  // Todo a la vez (2026-11-19): antes los asesores y el estado del recálculo
  // esperaban a que terminara la lista del mes, una vuelta más al servidor
  // cada uno. Nada de esto depende de lo otro.
  cargarIndependientes()
  cargarListas()
  cargar()
  cargarTodosVendedores()
  // Si quedó un recálculo andando (se salió y volvió), se sigue esperando.
  api.get('/comisiones/recalcular/estado', { silencioso: true })
    .then(({ data }) => {
      if (data.estado === 'pedido' || data.estado === 'corriendo') {
        recalculando.value = true
        esperarRecalculo()
      }
    })
    .catch(() => { /* sin acceso o sin red: nada que esperar */ })
})
</script>

<template>
  <div class="bonificaciones-vista pantalla px-4 pt-4 pb-28">

    <!-- Encabezado: a la vista solo Excel y Metas; lo de menos uso (Recalcular,
         Reglas, Ayuda) va en el menú ⋯ (usuario, 2026-12-01: cinco botones de
         colores partidos en dos filas y no se sabía cuál era el principal). -->
    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
      <div class="flex items-center gap-2">
        <BotonAtras />
        <h1 class="text-lg font-bold text-gray-800 flex items-center gap-2 min-w-0">
          <ReceiptPercentIcon class="w-6 h-6 text-blue-600 shrink-0" />
          <span class="truncate">Bonificaciones</span>
        </h1>
      </div>
      <div class="flex items-center gap-2 shrink-0">
        <button
          v-if="auth.pagaComisiones"
          @click="abrirHojaMetas"
          class="flex items-center gap-1 text-xs font-semibold text-gray-600 border border-gray-200 bg-white rounded-lg px-2.5 py-1.5 hover:bg-gray-50"
        >
          <Cog6ToothIcon class="w-3.5 h-3.5" />
          Metas
        </button>
        <button
          @click="abrirExcel"
          :disabled="exportando"
          title="Descargar Excel: lo que se va a pagar, un mes completo o cómo va el mes"
          class="flex items-center gap-1 text-xs font-semibold text-white bg-green-600 rounded-lg px-2.5 py-1.5 hover:bg-green-700 disabled:opacity-50"
        >
          <ArrowDownTrayIcon class="w-3.5 h-3.5" />
          {{ exportando ? 'Armando…' : 'Excel' }}
        </button>
        <div class="relative">
          <button
            @click="menuMas = !menuMas"
            :aria-expanded="menuMas"
            aria-label="Más opciones"
            :class="['w-8 h-8 flex items-center justify-center rounded-lg border bg-white hover:bg-gray-50',
              recalculando ? 'border-blue-300 text-blue-600' : 'border-gray-200 text-gray-600']"
          >
            <EllipsisHorizontalIcon class="w-5 h-5" />
          </button>
          <!-- Fondo invisible: tocar afuera cierra el menú -->
          <div v-if="menuMas" class="fixed inset-0 z-30" @click="menuMas = false"></div>
          <div v-if="menuMas"
               class="menu absolute right-0 mt-1 w-56 z-40 bg-white rounded-xl shadow-lg border border-gray-100 py-1 text-sm">
            <button
              v-if="auth.pagaComisiones"
              @click="menuMas = false; recalcular()"
              :disabled="recalculando"
              class="w-full flex items-center gap-2.5 px-3 py-2.5 text-left text-gray-700 hover:bg-gray-50 disabled:opacity-60"
            >
              <ArrowPathIcon class="w-4 h-4 text-gray-400 shrink-0" />
              <span class="min-w-0">
                <span class="block font-medium">{{ recalculando ? 'Calculando…' : 'Recalcular' }}</span>
                <span v-if="recalculando && avanceRecalculo?.total" class="block text-xs text-gray-500">
                  {{ avanceRecalculo.hechas }} de {{ avanceRecalculo.total }}
                </span>
              </span>
            </button>
            <button
              @click="menuMas = false; router.push({ name: 'comisiones-reglas' })"
              class="w-full flex items-center gap-2.5 px-3 py-2.5 text-left text-gray-700 hover:bg-gray-50"
            >
              <AdjustmentsHorizontalIcon class="w-4 h-4 text-gray-400 shrink-0" />
              <span class="font-medium">Reglas</span>
            </button>
            <button
              @click="menuMas = false; router.push({ name: 'comisiones-ayuda' })"
              class="w-full flex items-center gap-2.5 px-3 py-2.5 text-left text-gray-700 hover:bg-gray-50"
            >
              <QuestionMarkCircleIcon class="w-4 h-4 text-gray-400 shrink-0" />
              <span class="font-medium">Ayuda</span>
            </button>
          </div>
        </div>
      </div>
    </div>
    <!-- Mientras recalcula se dice aquí también: antes el botón mismo lo mostraba. -->
    <p v-if="recalculando" class="-mt-2 mb-3 text-xs text-blue-600 flex items-center gap-1.5">
      <IconoS class="w-3.5 h-3.5" />
      Recalculando{{ avanceRecalculo?.total ? ` · ${avanceRecalculo.hechas} de ${avanceRecalculo.total}` : '…' }}
    </p>

    <!-- ── Pestañas: una sola barra (usuario, 2026-12-01) ───────────────────
         Antes eran tres filas apiladas con estilos distintos (Por estado /
         Por vendedor / Resumen, y debajo Pendientes / Listas / Pagadas).
         "Por vendedor" pasó a ser el filtro de persona de abajo. -->
    <div class="lg:flex lg:items-center lg:gap-4 lg:mb-4">
    <div class="flex rounded-xl bg-gray-100 p-1 mb-3 lg:mb-0 lg:flex-1 gap-1">
      <button
        v-for="t in [
          { key: 'lista',     label: 'Listas' },
          { key: 'pendiente', label: 'Pendientes' },
          { key: 'pagada',    label: 'Pagadas' },
          { key: 'resumen',   label: 'Resumen' },
        ]"
        :key="t.key"
        type="button"
        @click="irAPestana(t.key)"
        :class="[
          'flex-auto lg:flex-1 min-w-0 py-2 rounded-lg text-xs font-semibold transition-colors flex items-center justify-center gap-1',
          (t.key === 'resumen' ? vistaTab === 'resumen' : vistaTab !== 'resumen' && tab === t.key)
            ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500 hover:text-gray-700'
        ]"
      >
        <span class="truncate">{{ t.label }}</span>
        <span
          v-if="(t.key === 'lista' || t.key === 'pendiente') && badges[t.key] > 0"
          :class="['shrink-0 min-w-[18px] h-[18px] px-1 rounded-full text-[11px] font-bold leading-[18px] text-white',
            t.key === 'lista' ? 'bg-blue-600' : 'bg-gray-500']"
        >{{ badges[t.key] > 99 ? '99+' : badges[t.key] }}</span>
      </button>
    </div>

    <!-- ── Persona y mes: un solo lugar para las cuatro pestañas ──────────────
         En "Por pagar" el mes es opcional (sin mes = todo lo que hay por pagar,
         de cualquier mes); en las demás es el mes que se mira. -->
    <div class="flex items-center gap-2 mb-4 lg:mb-0 lg:w-[34rem] lg:shrink-0">
      <div v-if="vistaTab !== 'resumen'" class="relative flex-1 min-w-0">
        <UserGroupIcon class="w-4 h-4 text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
        <select
          v-model="vendedorSel"
          @change="cambiarPersona"
          aria-label="Persona"
          class="w-full text-xs border border-gray-200 rounded-lg pl-8 pr-2 py-2 bg-white focus:ring-2 focus:ring-blue-500 focus:border-transparent"
        >
          <option :value="null">Todas las personas</option>
          <option v-for="v in personasDelFiltro" :key="v.id" :value="v.id">{{ v.nombre }}</option>
        </select>
      </div>
      <p v-else class="flex-1 text-xs font-semibold text-gray-600">Mes que se mira</p>

      <select
        v-if="vistaTab !== 'resumen' && tab === 'lista'"
        :value="mesListas || ''"
        @change="e => { mesListas = e.target.value; cargarListas() }"
        aria-label="Mes"
        class="w-[44%] shrink-0 text-xs border border-gray-200 rounded-lg px-2 py-2 bg-white focus:ring-2 focus:ring-blue-500 focus:border-transparent"
      >
        <option value="">Todos los meses</option>
        <option v-for="m in mesesDelSelector(mesListas)" :key="m" :value="m">{{ mayuscula(nombreMes(m)) }}</option>
      </select>
      <select
        v-else
        :value="mesActual"
        @change="e => { mesActual = e.target.value; cambiarMes() }"
        aria-label="Mes"
        class="w-[44%] shrink-0 text-xs border border-gray-200 rounded-lg px-2 py-2 bg-white focus:ring-2 focus:ring-blue-500 focus:border-transparent"
      >
        <option v-for="m in mesesDelSelector(mesActual)" :key="m" :value="m">{{ mayuscula(nombreMes(m)) }}</option>
      </select>
    </div>
    </div>

    <!-- ── VISTA RESUMEN ────────────────────────────────────────────────────── -->
    <template v-if="vistaTab === 'resumen'">
      <!-- Independientes: porcentaje fijo, sin meta. Antes iba arriba de todo y
           había que pasarla para llegar a lo que se paga; ahora vive en Resumen,
           cerrada, con su total a la vista (usuario, 2026-12-01). -->
      <div v-if="indepData" class="bg-white rounded-xl shadow-sm border border-gray-100 mb-4 overflow-hidden">
        <button type="button" @click="verIndependientes = !verIndependientes"
                class="w-full flex items-center justify-between gap-2 p-4 text-left">
          <span class="min-w-0">
            <span class="block text-sm font-bold text-gray-800">Vendedores independientes</span>
            <span class="block text-xs text-gray-500">
              {{ indepData.independientes.length }} persona{{ indepData.independientes.length !== 1 ? 's' : '' }} ·
              {{ Math.round(indepData.porcentaje * 100) }}% fijo, sin meta
            </span>
          </span>
          <span class="flex items-center gap-2 shrink-0">
            <span class="text-base font-bold text-green-700">{{ cop(totalIndependientes) }}</span>
            <span class="w-8 h-8 flex items-center justify-center rounded-full text-gray-500 bg-gray-50">
              <ChevronUpIcon v-if="verIndependientes" class="w-4 h-4" />
              <ChevronDownIcon v-else class="w-4 h-4" />
            </span>
          </span>
        </button>
        <div v-if="verIndependientes" class="despliega px-4 pb-4 pt-3 border-t border-gray-100">
          <p class="text-[11px] text-gray-500 mb-3">
            No van por meta. Sus ventas son de cada uno, {{ Math.round(indepData.porcentaje * 100) }}%
            con el IVA descontado primero. Las restauraciones sí se reparten: se suman
            todas —las de los independientes y las que suben los almacenes— y cada uno
            cobra el {{ Math.round(indepData.porcentaje * 100) }}% de ese total completo,
            sin importar quién la hizo.
          </p>

          <div class="flex items-center justify-between text-sm py-1.5 border-b border-gray-100">
            <span class="text-gray-500">Vendido entre todos</span>
            <span class="font-bold text-gray-800">{{ cop(indepData.base) }}</span>
          </div>

          <!-- Solo el bolson de restauraciones es un numero unico para todos; las
               ventas ya no lo son, cada quien cobra la suya en su propia fila de abajo. -->
          <div v-if="(indepData.bolson_restauraciones ?? indepData.base_restauracion) > 0" class="text-[11px] text-gray-500 py-1">
            <div class="flex flex-wrap items-center justify-between gap-x-2 text-purple-600">
              <span>Bolsón de restauraciones × {{ Math.round(indepData.porcentaje * 100) }}%</span>
              <span class="font-medium ml-auto">
                {{ cop(indepData.bolson_restauraciones ?? indepData.base_restauracion) }} →
                {{ cop(indepData.comision_restauraciones) }} c/u
              </span>
            </div>
            <!-- Las que subió un almacén: cuentan como si las hubiera subido un
                 independiente compartidas con esa tienda. -->
            <template v-if="indepData.restauraciones_almacenes?.length">
              <p class="mt-1">
                de eso, {{ cop(indepData.base_restauracion_almacenes) }} lo subieron los almacenes:
              </p>
              <div v-for="r in indepData.restauraciones_almacenes" :key="r.id"
                   class="flex items-center justify-between pl-2 text-gray-400">
                <span class="truncate">{{ r.referencia }} · {{ r.almacen }} · {{ r.vendedor }}</span>
                <span class="shrink-0">{{ cop(r.valor) }}</span>
              </div>
            </template>
          </div>

          <!-- Se cobra igual que en las tiendas: el 20 del mes siguiente y con la
               mitad pagada por el cliente -->
          <div class="flex items-center justify-between text-[11px] py-1 text-gray-500">
            <span>Se paga el {{ fechaCorta(indepData.se_cobra_el) }}</span>
            <span v-if="!indepData.llego_la_fecha" class="text-amber-700 font-medium">aún no llega</span>
            <span v-else class="text-green-700 font-medium">ya se puede cobrar</span>
          </div>

          <div v-for="i in indepData.independientes" :key="i.vendedor_id"
               class="py-1.5 border-b border-gray-100">
            <div class="flex items-center justify-between text-sm">
              <div class="min-w-0">
                <p class="font-medium text-gray-700 truncate">{{ i.nombre }}</p>
                <p class="text-[11px] text-gray-400">
                  vendió {{ cop(i.vendio) }}
                  <span v-if="i.vendio_restauracion > 0" class="text-purple-600">
                    ({{ cop(i.vendio_restauracion) }} en restauraciones)
                  </span>
                </p>
              </div>
              <div class="text-right shrink-0">
                <p class="font-bold text-emerald-700">{{ cop(i.comision) }}</p>
                <p v-if="i.comision_pendiente > 0" class="text-[11px] text-amber-700">
                  {{ cop(i.comision_lista) }} listo · {{ cop(i.comision_pendiente) }} pendiente
                </p>
              </div>
            </div>
            <!-- Cuánto es solo suyo y cuánto viene del bolsón compartido. -->
            <p v-if="i.comision_restauraciones > 0" class="text-[11px] text-gray-400 mt-0.5">
              {{ cop(i.comision_ventas_propias) }} de lo suyo + {{ cop(i.comision_restauraciones) }} del bolsón compartido
            </p>
            <!-- FV2 especiales: a esas no se les quitó el IVA. -->
            <p v-for="o in indepData.ordenes.filter(x => x.vendedor_id === i.vendedor_id && x.sin_descontar_iva)"
               :key="'siniva-' + o.id" class="text-[11px] text-rose-700 mt-0.5">
              {{ o.referencia }} sin restar IVA: {{ cop(o.valor) }} × {{ Math.round(indepData.porcentaje * 100) }}% = {{ cop(o.paga) }}
            </p>
          </div>

          <template v-if="indepData.almacenes.length">
            <p class="text-[11px] font-semibold text-gray-500 uppercase mt-3 mb-1">Almacenes que ayudaron</p>
            <p class="text-[11px] text-gray-500 mb-1">
              Ese {{ num(reglasDe({}).almacen_pct) }}% no se queda en la tienda: se reparte en partes iguales entre su
              gente y les suma a su bonificación del mes.
            </p>
            <div v-for="a in indepData.almacenes" :key="a.tienda_id"
                 class="flex items-center justify-between text-sm py-1.5 border-b border-gray-100">
              <div class="min-w-0">
                <p class="font-medium text-gray-700 truncate">{{ a.nombre }}</p>
                <p class="text-[11px] text-gray-400">
                  {{ a.ordenes }} compartida(s) · {{ cop(a.compartido) }} ·
                  suma {{ cop(a.suma_a_meta) }} a su meta
                </p>
              </div>
              <span class="font-bold text-emerald-700 shrink-0">{{ cop(a.comision) }}</span>
            </div>
          </template>
        </div>
      </div>

      <div v-if="cargandoRes" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-green-500" />
      </div>

      <div v-else-if="resumenData.length === 0" class="text-center py-14">
        <ChartBarIcon class="w-12 h-12 text-gray-300 mx-auto mb-2" />
        <p class="text-gray-400 text-sm">Sin datos para {{ nombreMes(mesActual) }}</p>
      </div>

      <div v-else>
        <!-- Lo de meses anteriores que entra en el mismo pago (usuario, 2026-12-18):
             Resumen va por mes de venta y lo miran antes del día de pago para
             saber cuánto pagar; sin esto no salía (R-1132, octubre, pagada el 12 dic). -->
        <div v-if="bloquesDeAntes.length"
             class="mb-4 flex items-start gap-2 bg-white border border-red-200 rounded-xl px-4 py-3">
          <ExclamationCircleIcon class="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
          <div class="min-w-0 flex-1 text-xs text-red-700">
            <p>
              <span class="font-semibold">Este pago también lleva {{ cop(totalDeAntes(bloquesDeAntes)) }} de meses anteriores</span>
              ({{ [...new Set(bloquesDeAntes.map(b => nombreMes(b.mes)))].join(' y ') }},
              {{ new Set(bloquesDeAntes.map(b => b.vendedor_id)).size }}
              {{ new Set(bloquesDeAntes.map(b => b.vendedor_id)).size !== 1 ? 'personas' : 'persona' }}).
              No suman a {{ nombreMes(mesActual) }}: salen aparte en cada persona, en Por vendedor.
            </p>
            <p class="mt-1 text-gray-600">
              {{ nombreMes(mesActual) }} {{ cop(totalGeneral.comision) }} + de antes {{ cop(totalDeAntes(bloquesDeAntes)) }}
              = <strong class="text-gray-800">{{ cop(totalGeneral.comision + totalDeAntes(bloquesDeAntes)) }}</strong>
            </p>
          </div>
        </div>

        <!-- Selector de agrupación -->
        <div class="flex rounded-xl bg-gray-100 p-1 mb-4 gap-1">
          <button
            v-for="f in [{ key: 'general', label: 'General' }, { key: 'tienda', label: 'Por tienda' }, { key: 'vendedor', label: 'Por vendedor' }]"
            :key="f.key"
            @click="resumenFiltro = f.key"
            :class="['flex-1 py-1.5 rounded-lg text-xs font-semibold transition-colors', resumenFiltro === f.key ? 'bg-white shadow text-gray-800' : 'text-gray-500 hover:text-gray-700']"
          >{{ f.label }}</button>
        </div>

        <!-- ── GENERAL ──────────────────────────────────────────────────── -->
        <div v-if="resumenFiltro === 'general'" class="grid gap-3 lg:grid-cols-3">
          <!-- Gran total: tarjeta blanca como el resto de la app (antes era un
               degradado verde que no existe en otra pantalla ni en modo oscuro). -->
          <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5">
            <p class="text-xs font-semibold text-gray-500 mb-1">Bonificaciones de {{ nombreMes(mesActual) }}</p>
            <p class="text-3xl font-bold text-green-700 mb-1">{{ cop(totalGeneral.comision) }}</p>
            <p class="text-sm text-gray-500">{{ totalGeneral.asesores }} asesores · {{ totalGeneral.ordenes }} órdenes</p>
          </div>
          <!-- Desglose estados: un punto de color dice el estado, sin rellenos -->
          <div class="grid grid-cols-3 gap-3">
            <div v-for="e in [
                   { n: totalGeneral.pendientes, t: 'Pendientes', c: 'bg-gray-400' },
                   { n: totalGeneral.listas, t: 'Listas', c: 'bg-blue-600' },
                   { n: totalGeneral.pagadas, t: 'Pagadas', c: 'bg-gray-800' },
                 ]" :key="e.t"
                 class="bg-white rounded-xl shadow-sm border border-gray-100 p-3 text-center">
              <p class="text-xl font-bold text-gray-800">{{ e.n }}</p>
              <p class="text-[11px] text-gray-500 font-medium mt-0.5 flex items-center justify-center gap-1">
                <span :class="['w-1.5 h-1.5 rounded-full', e.c]"></span>{{ e.t }}
              </p>
            </div>
          </div>
          <!-- Ventas totales referencia -->
          <div class="bg-white shadow-sm border border-gray-100 rounded-xl p-4 flex justify-between items-center gap-3">
            <div>
              <p class="text-xs text-gray-400">Total ventas del mes</p>
              <p class="text-base font-bold text-gray-700">{{ cop(totalGeneral.ventas) }}</p>
            </div>
            <div class="text-right">
              <p class="text-xs text-gray-400">Bonificación sobre ventas</p>
              <p class="text-base font-bold text-green-700">
                {{ formatPct(totalGeneral.ventas > 0 ? totalGeneral.comision / totalGeneral.ventas * 100 : 0) }}%
              </p>
            </div>
          </div>
        </div>

        <!-- ── POR TIENDA ───────────────────────────────────────────────── -->
        <div v-else-if="resumenFiltro === 'tienda'" class="rejilla-ancha">
          <!-- Subtotal global pequeño -->
          <div class="col-span-full bg-white rounded-xl shadow-sm border border-gray-100 px-4 py-3 flex justify-between items-center">
            <p class="text-xs font-semibold text-gray-600">Total general</p>
            <p class="text-lg font-bold text-green-800">{{ cop(totalGeneral.comision) }}</p>
          </div>

          <div
            v-for="t in resumenPorTienda"
            :key="t.tienda_id"
            class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden"
          >
            <div class="p-4">
              <div class="flex items-start justify-between gap-2 mb-2">
                <div class="flex-1 min-w-0">
                  <p class="font-semibold text-gray-800 text-sm truncate">{{ t.tienda_nombre }}</p>
                  <p class="text-xs text-gray-400 mt-0.5">{{ t.vendedores.length }} asesor{{ t.vendedores.length !== 1 ? 'es' : '' }} · {{ t.total_ordenes }} órdenes</p>
                </div>
                <div class="text-right shrink-0">
                  <p class="text-lg font-bold text-green-700">{{ cop(t.comision_total) }}</p>
                  <p class="text-[11px] text-gray-400">de {{ cop(t.total_ventas) }}</p>
                  <p v-if="t.total_restauraciones > 0" class="text-[11px] text-purple-600">
                    incluye {{ cop(t.total_restauraciones) }} en restauraciones,
                    que no le suman a la meta
                  </p>
                </div>
              </div>
              <!-- Mini badges estados -->
              <div class="flex items-center justify-between">
                <div class="flex gap-2">
                  <span v-if="t.pendientes" class="text-[11px] font-semibold text-orange-600 bg-orange-50 px-2 py-0.5 rounded-full">{{ t.pendientes }} pend.</span>
                  <span v-if="t.listas"    class="text-[11px] font-semibold text-green-700 bg-green-50 px-2 py-0.5 rounded-full">{{ t.listas }} lista{{ t.listas !== 1 ? 's' : '' }}</span>
                  <span v-if="t.pagadas"   class="text-[11px] font-semibold text-gray-500 bg-gray-100 px-2 py-0.5 rounded-full">{{ t.pagadas }} pag.</span>
                </div>
                <button @click="toggleExpandTienda(t.tienda_id)" class="w-8 h-8 -mr-1.5 flex items-center justify-center rounded-full text-gray-500 hover:bg-gray-100" aria-label="Ver detalle">
                  <ChevronUpIcon v-if="expandidosTienda.has(t.tienda_id)" class="w-4 h-4" />
                  <ChevronDownIcon v-else class="w-4 h-4" />
                </button>
              </div>
            </div>

            <!-- Vendedores de esa tienda -->
            <div v-if="expandidosTienda.has(t.tienda_id)" class="despliega border-t border-gray-100 bg-gray-50 px-4 py-3 space-y-2">
              <div
                v-for="r in t.vendedores"
                :key="r.vendedor_id"
                class="flex items-center justify-between text-xs bg-white rounded-lg px-3 py-2.5 border border-gray-100"
              >
                <div>
                  <p class="font-semibold text-gray-800">{{ r.vendedor_nombre }}</p>
                  <p class="text-gray-400 mt-0.5">{{ r.total_ordenes }} órdenes</p>
                </div>
                <p class="font-bold text-green-700 text-sm">{{ cop(r.comision_total) }}</p>
              </div>
              <div class="flex items-center justify-between pt-1 border-t border-gray-200 text-xs font-bold">
                <span class="text-gray-600">Total tienda</span>
                <span class="text-green-700 text-base">{{ cop(t.comision_total) }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- ── POR VENDEDOR ─────────────────────────────────────────────── -->
        <div v-else class="rejilla-ancha">
          <!-- Subtotal global pequeño -->
          <div class="col-span-full bg-white rounded-xl shadow-sm border border-gray-100 px-4 py-3 flex justify-between items-center">
            <p class="text-xs font-semibold text-gray-600">Total general</p>
            <p class="text-lg font-bold text-green-800">{{ cop(totalGeneral.comision) }}</p>
          </div>

          <!-- La clave lleva la tienda: quien pasó parte del mes cubriendo en
               otra tiene una tarjeta por cada una, y con la misma clave se
               pisaban entre ellas. -->
          <!-- Con el diseño de Listas (usuario, 2026-12-18): borde de color por
               estado (rojo = trae algo de un mes anterior, verde = hay algo
               listo, ámbar = todo espera, gris = todo pagado), cuánto está
               pagado / listo / pendiente y las órdenes con el cliente. -->
          <div
            v-for="r in resumenData"
            :key="claveFila(r)"
            :class="['bg-white rounded-xl shadow-sm border border-gray-100 border-l-4 overflow-hidden',
              atrasadasResumen(r).length || deAntesDe(r).length ? 'border-l-red-400'
                : montosResumen(r).lista > 0 ? 'border-l-green-400'
                : montosResumen(r).pendiente > 0 ? 'border-l-amber-400' : 'border-l-gray-300']"
          >
            <div class="p-4">
              <div class="flex items-start justify-between gap-2 mb-2">
                <div class="flex-1 min-w-0">
                  <p class="font-semibold text-gray-800 text-sm truncate">{{ r.vendedor_nombre }}</p>
                  <p class="text-xs text-gray-400 mt-0.5 truncate">
                    {{ r.tienda_nombre }} · {{ r.total_ordenes }} {{ r.total_ordenes !== 1 ? 'órdenes' : 'orden' }}
                  </p>
                </div>
                <div class="text-right shrink-0">
                  <p class="text-lg font-bold text-green-700">{{ cop(r.comision_total) }}</p>
                  <p class="text-[11px] text-gray-400">de {{ cop(r.total_ventas) }} vendidos</p>
                </div>
              </div>

              <!-- Lo que viene de un mes anterior, a la vista sin abrir nada -->
              <div v-if="atrasadasResumen(r).length"
                   class="mb-2 flex items-start gap-2 rounded-lg border border-red-200 px-3 py-2">
                <ExclamationCircleIcon class="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
                <p class="text-[11px] text-red-700 leading-snug">
                  <span class="font-semibold">
                    {{ cop(atrasadasResumen(r).reduce((s, o) => s + (Number(o.monto_comision) || 0), 0)) }} viene de antes:
                  </span>
                  {{ atrasadasResumen(r).length }} {{ atrasadasResumen(r).length !== 1 ? 'órdenes' : 'orden' }}
                  que tocaba pagar el {{ diaCorto(atrasadasResumen(r)[0].fecha_disponible) }} y no se pagó.
                </p>
              </div>

              <!-- Pagado, listo y lo que espera: el total de arriba ya no es un número suelto -->
              <div class="mb-2 grid grid-cols-3 gap-1.5">
                <div v-for="e in [
                       { k: 'pagada', t: 'Pagado', c: 'text-gray-700' },
                       { k: 'lista', t: 'Listo', c: 'text-green-700' },
                       { k: 'pendiente', t: 'Espera', c: 'text-amber-700' },
                     ]" :key="e.k" class="rounded-lg bg-gray-50 px-2 py-1.5 text-center">
                  <p :class="['text-xs font-bold', montosResumen(r)[e.k] > 0 ? e.c : 'text-gray-300']">{{ cop(montosResumen(r)[e.k]) }}</p>
                  <p class="text-[11px] text-gray-500">{{ e.t }}</p>
                </div>
              </div>

              <!-- Lo de meses anteriores que entra en el mismo pago: aparte, no suma al mes -->
              <div v-if="deAntesDe(r).length" class="mb-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 space-y-2">
                <div class="flex items-baseline justify-between gap-2">
                  <p class="text-[11px] font-semibold uppercase tracking-wide text-red-700">También se paga en este pago</p>
                  <span class="text-xs font-bold text-red-700 shrink-0">{{ cop(totalDeAntes(deAntesDe(r))) }}</span>
                </div>
                <div v-for="b in deAntesDe(r)" :key="b.mes + '_' + b.tienda_id" class="space-y-1">
                  <div class="flex items-center justify-between gap-2">
                    <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-red-100 text-red-700">
                      De {{ nombreMes(b.mes) }}{{ b.atrasada ? ` · tocaba el ${diaCorto(b.se_cobra_el)}` : '' }}
                    </span>
                    <span class="text-xs font-semibold text-red-700 shrink-0">{{ cop(b.lista) }}</span>
                  </div>
                  <div
                    v-for="o in lineasDelBloque(b).ordenes"
                    :key="'antes' + o.id"
                    class="flex items-start justify-between gap-2 text-xs rounded-lg px-3 py-2 bg-white border border-red-200"
                  >
                    <div class="flex items-baseline gap-1.5 min-w-0">
                      <button
                        @click="router.push({ name: 'orden-detalle', params: { id: o.orden_id } })"
                        class="font-semibold text-blue-600 hover:text-blue-800 shrink-0"
                      >{{ o.orden_referencia ?? ('#' + o.orden_numero) }}</button>
                      <span v-if="o.cliente_nombre" class="text-gray-600 min-w-0 break-words">{{ o.cliente_nombre }}</span>
                    </div>
                    <div class="text-right shrink-0">
                      <p class="font-semibold text-green-700">{{ cop(o.monto_comision) }}</p>
                      <p v-if="Number(o.valor_orden) > 0" class="text-[11px] text-gray-400">de {{ cop(o.valor_orden) }}</p>
                    </div>
                  </div>
                  <div v-if="lineasDelBloque(b).resto"
                       class="flex justify-between gap-2 text-xs rounded-lg px-3 py-2 bg-white border border-red-200">
                    <span class="text-gray-600">{{ b.es_independiente ? 'Su parte del bolsón de restauraciones' : 'Su parte del equipo' }}</span>
                    <span class="font-semibold text-green-700 shrink-0">{{ cop(lineasDelBloque(b).resto) }}</span>
                  </div>
                </div>
                <div class="flex justify-between text-xs pt-1 border-t border-red-200">
                  <span class="text-gray-600">{{ nombreMes(mesActual) }} + lo de antes</span>
                  <span class="font-bold text-gray-800">{{ cop(r.comision_total + totalDeAntes(deAntesDe(r))) }}</span>
                </div>
              </div>

              <!-- De dónde sale cada peso, y cómo entró la plata de esas
                   ventas. Antes era un número suelto y para comprobarlo tocaba
                   abrir las órdenes una por una y sumar de cabeza. -->
              <DesgloseComision
                :desglose="r.desglose"
                :total="r.comision_total"
                :ventas="r.total_ventas"
                :reglas="reglasDe(r)"
                class="mb-2"
              />

              <!-- Lo de todo el equipo junto: sin esto había que sumar a mano
                   las tarjetas de los de la misma tienda. -->
              <TotalesTienda
                v-if="!r.es_independiente && r.resumen_tienda"
                :resumen="r.resumen_tienda"
                :tienda="r.tienda_nombre"
                :reglas="reglasDe(r)"
                class="mb-2"
              />

              <!-- Un independiente cobra sus ventas solo (nadie mas las toca) mas
                   su parte del bolson de restauraciones, que si se reparte con el
                   otro independiente. Sin esta linea la ficha parece descuadrada:
                   sus propias ordenes de venta no explican todo el total. -->
              <!-- Con el desglose (gráficas) basta la frase de cómo se reparte;
                   los dos montos ya salen en "De dónde sale". -->
              <p v-if="r.es_independiente && r.desglose" class="mb-2 -mt-1 px-1 text-[11px] text-gray-500">
                Las ventas son de quien las hizo. Las restauraciones de todos van a un bolsón común, y de ahí sale la parte de cada independiente.
              </p>
              <div v-else-if="r.es_independiente"
                   class="mb-2 rounded-lg border border-gray-200 px-3 py-2 text-xs">
                <div class="flex items-center justify-between">
                  <span class="text-gray-700">De sus ventas (solo suyas)</span>
                  <span class="font-semibold text-gray-800">{{ cop(r.de_sus_ventas) }}</span>
                </div>
                <div v-if="r.de_restauraciones_compartidas > 0" class="flex items-center justify-between mt-0.5">
                  <span class="text-gray-700">De restauraciones (compartidas)</span>
                  <span class="font-semibold text-gray-800">+ {{ cop(r.de_restauraciones_compartidas) }}</span>
                </div>
                <p class="text-[11px] text-gray-500 mt-1">
                  Las ventas son de quien las hizo. Las restauraciones se reparten entre los independientes, por igual.
                </p>
              </div>

              <!-- Trimestre en curso: el pool mira los 3 meses, asi que los que
                   faltan cuentan como cero vendido contra meta entera. Se separa
                   lo que va de verdad de lo que falta. -->
              <div v-if="r.avance_trimestre?.en_curso"
                   class="mb-2 rounded-lg border border-amber-300 border-l-4 px-2.5 py-2">
                <p class="text-[11px] font-semibold text-amber-800">
                  Trimestre en curso — faltan {{ r.avance_trimestre.meses_restantes }}
                  {{ r.avance_trimestre.meses_restantes === 1 ? 'mes' : 'meses' }}
                </p>
                <div class="flex items-center justify-between text-[11px] mt-1">
                  <span class="text-gray-600">
                    Va acumulado ({{ r.avance_trimestre.meses_cumplidos }}
                    {{ r.avance_trimestre.meses_cumplidos === 1 ? 'mes' : 'meses' }})
                  </span>
                  <span :class="['font-bold', r.avance_trimestre.acumulado >= 0 ? 'text-green-700' : 'text-red-600']">
                    {{ r.avance_trimestre.acumulado >= 0 ? '+' : '' }}{{ cop(r.avance_trimestre.acumulado) }}
                  </span>
                </div>
                <div v-if="r.avance_trimestre.falta_vender > 0"
                     class="flex items-center justify-between text-[11px] mt-0.5">
                  <span class="text-gray-600">Falta vender para cerrar en positivo</span>
                  <span class="font-bold text-amber-800">{{ cop(r.avance_trimestre.falta_vender) }}</span>
                </div>
                <p v-else class="text-[11px] text-green-700 font-semibold mt-0.5">
                  Ya cierra en positivo con lo vendido.
                </p>
                <p class="text-[11px] text-gray-500 mt-1 leading-snug">
                  La bonificación de arriba es provisional: se calcula sobre el trimestre
                  completo y se cierra al terminar.
                </p>
              </div>
              <!-- Las órdenes, como los meses de Listas: se abren tocando la fila -->
              <button type="button" @click="toggleExpandRes(claveFila(r))"
                      class="w-full flex items-center justify-between gap-2 border-t border-gray-100 pt-2.5 text-left">
                <span class="min-w-0">
                  <span class="block text-xs font-semibold text-gray-800">Órdenes</span>
                  <span class="block text-[11px] text-gray-400">
                    {{ [
                      ...gruposResumen(r).map(g => `${g.items.length} ${g.items.length === 1 ? g.uno : g.varios}`),
                      ...((r.ordenes_equipo ?? []).length ? [`${r.ordenes_equipo.length} del equipo por entrar`] : []),
                    ].join(' · ') || 'Sin órdenes' }}
                  </span>
                </span>
                <span class="w-7 h-7 flex items-center justify-center rounded-full bg-gray-100 text-gray-600 shrink-0">
                  <ChevronUpIcon v-if="expandidosRes.has(claveFila(r))" class="w-4 h-4" />
                  <ChevronDownIcon v-else class="w-4 h-4" />
                </span>
              </button>

              <!-- Las órdenes de la tarjeta, por estado y con el cliente (sin la fecha) -->
              <div v-if="expandidosRes.has(claveFila(r))" class="despliega mt-2 space-y-1.5">
                <template v-for="g in gruposResumen(r)" :key="g.estado">
                  <div class="flex items-baseline justify-between gap-2 pt-1">
                    <p :class="['text-[11px] font-semibold uppercase tracking-wide', g.clase]">{{ g.titulo }}</p>
                    <span :class="['text-xs font-semibold shrink-0', g.clase]">{{ cop(g.total) }}</span>
                  </div>
                  <div
                    v-for="o in g.items"
                    :key="o.id"
                    :class="['flex items-start justify-between gap-2 text-xs rounded-lg px-3 py-2',
                      o.estado === 'lista' && o.atrasada ? 'border border-red-200'
                        : o.estado === 'pendiente' ? 'border border-amber-200' : 'bg-gray-50']"
                  >
                    <div class="min-w-0 flex-1">
                      <div class="flex items-baseline gap-1.5 min-w-0">
                        <button
                          v-if="o.orden_id"
                          @click="router.push({ name: 'orden-detalle', params: { id: o.orden_id } })"
                          class="font-semibold text-blue-600 hover:text-blue-800 shrink-0"
                        >{{ o.orden_referencia ?? ('#' + o.orden_numero) }}</button>
                        <span v-else class="font-semibold text-gray-600 shrink-0">
                          {{ o.forma_pago === 'parte_pool' ? 'Su parte del equipo' : 'Sin orden' }}
                        </span>
                        <span v-if="o.cliente_nombre" class="text-gray-600 min-w-0 break-words">
                          {{ o.cliente_nombre }}
                        </span>
                      </div>
                      <div
                        v-if="(o.estado === 'lista' && o.atrasada) || o.estado === 'pendiente' || o.es_descuento_especial
                          || o.sin_descontar_iva || (o.forma_pago && o.forma_pago !== 'pool') || o.es_compartida || Number(o.costo_datafono) > 0"
                        class="flex flex-wrap gap-1 mt-1"
                      >
                        <span v-if="o.estado === 'lista' && o.atrasada"
                              class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-red-100 text-red-700">
                          De antes · tocaba el {{ diaCorto(o.fecha_disponible) }}
                        </span>
                        <span v-if="o.estado === 'pendiente'"
                              class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-800">
                          {{ porQueEsperaResumen(r, o) }}
                        </span>
                        <span v-if="o.es_descuento_especial"
                              class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700">Descuento</span>
                        <span v-if="o.sin_descontar_iva"
                              class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-rose-100 text-rose-700">Sin restar IVA</span>
                        <span v-if="o.forma_pago && o.forma_pago !== 'pool' && o.orden_id"
                              :class="['text-[11px] font-semibold px-1.5 py-0.5 rounded', formaPago(o).clase]">{{ formaPago(o).etiqueta }}</span>
                        <span v-if="o.es_compartida" class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-600">Compartida</span>
                        <span v-if="Number(o.costo_datafono) > 0"
                              class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-600"
                              :title="`Pagó ${cop(o.pagado_tarjeta)} con tarjeta o Addi: la franquicia se lleva ${cop(o.costo_datafono)} y sobre eso no se bonifica`"
                        >Tarjeta −{{ cop(o.costo_datafono) }}</span>
                      </div>
                      <p v-if="o.abono_de_almacen && Number(o.valor_orden_entera) > Number(o.valor_orden) + 1"
                         class="text-[11px] text-gray-500 leading-snug mt-1">
                        Le toca {{ cop(o.valor_orden) }} de una orden de {{ cop(o.valor_orden_entera) }}:
                        lo de la tienda se reparte entre su equipo.
                      </p>
                    </div>
                    <div class="text-right shrink-0">
                      <p v-if="Number(o.le_suma) > 0" class="font-semibold text-gray-500">+{{ cop(o.le_suma) }}</p>
                      <p v-else :class="['font-semibold', o.estado === 'pendiente' ? 'text-gray-400' : 'text-green-700']">{{ cop(o.monto_comision) }}</p>
                      <p v-if="Number(o.valor_orden) > 0" class="text-[11px] text-gray-400">de {{ cop(o.valor_orden) }}</p>
                    </div>
                  </div>
                </template>
                <p v-if="r.es_independiente" class="text-[11px] text-gray-600">
                  Además de sus órdenes cobra su parte del bolsón de restauraciones: el total ya lo incluye.
                </p>
                <div class="flex justify-between text-xs rounded-lg bg-gray-50 px-3 py-2">
                  <span class="text-gray-600">Total del mes</span>
                  <span class="font-bold text-gray-800">{{ cop(r.comision_total) }}</span>
                </div>
                <PorEntrarDelEquipo
                  :ordenes="r.ordenes_equipo ?? []"
                  :falta="r.falta_por_entrar"
                  :req-pct="reglasDe(r).req_pagado_pct"
                  :total="r.comision_total"
                />
              </div>

              <!-- Botón pagar todas las listas -->
              <button
                v-if="r.listas > 0 && auth.pagaComisiones"
                @click="pagarTodasListas(r)"
                :disabled="pagandoListas === claveFila(r)"
                class="mt-3 w-full flex items-center justify-between bg-green-600 hover:bg-green-700 disabled:opacity-50 text-white rounded-xl px-4 py-2.5 transition-colors"
              >
                <span class="text-xs font-semibold">
                  {{ pagandoListas === claveFila(r) ? 'Pagando…' : `Pagar ${r.listas} ${r.listas > 1 ? 'bonificaciones listas' : 'bonificación lista'}` }}
                </span>
                <span class="text-sm font-bold">{{ cop(totalListasVendedor(r) + traidoQueSePagaCon(r)) }}</span>
              </button>
              <p v-if="r.anticipos?.debe > 0" class="mt-1.5 text-[11px] text-gray-600">
                Anticipos que debe: <strong class="text-red-600">{{ cop(r.anticipos.debe) }}</strong>
                <template v-if="r.listas > 0">
                  · al pagar se descuentan {{ cop(Math.min(r.anticipos.debe, totalListasVendedor(r))) }}
                  y se entregan <strong>{{ cop(totalListasVendedor(r) - Math.min(r.anticipos.debe, totalListasVendedor(r))) }}</strong>
                </template>
              </p>
            </div>

          </div>

          <!-- Quien no tiene nada en este mes pero sí algo de antes que entra en este pago -->
          <div
            v-for="p in soloDeAntes"
            :key="'solo' + p.clave"
            class="bg-white rounded-xl shadow-sm border border-gray-100 border-l-4 border-l-red-400 overflow-hidden"
          >
            <div class="p-4">
              <div class="flex items-start justify-between gap-2 mb-2">
                <div class="flex-1 min-w-0">
                  <p class="font-semibold text-gray-800 text-sm truncate">{{ p.vendedor_nombre }}</p>
                  <p class="text-xs text-gray-400 mt-0.5 truncate">{{ p.tienda_nombre }} · nada en {{ nombreMes(mesActual) }}</p>
                </div>
                <p class="text-lg font-bold text-red-700 shrink-0">{{ cop(totalDeAntes(p.bloques)) }}</p>
              </div>
              <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 space-y-2">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-red-700">También se paga en este pago</p>
                <div v-for="b in p.bloques" :key="b.mes + '_' + b.tienda_id" class="space-y-1">
                  <div class="flex items-center justify-between gap-2">
                    <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-red-100 text-red-700">
                      De {{ nombreMes(b.mes) }}{{ b.atrasada ? ` · tocaba el ${diaCorto(b.se_cobra_el)}` : '' }}
                    </span>
                    <span class="text-xs font-semibold text-red-700 shrink-0">{{ cop(b.lista) }}</span>
                  </div>
                  <div
                    v-for="o in lineasDelBloque(b).ordenes"
                    :key="'antes' + o.id"
                    class="flex items-start justify-between gap-2 text-xs rounded-lg px-3 py-2 bg-white border border-red-200"
                  >
                    <div class="flex items-baseline gap-1.5 min-w-0">
                      <button
                        @click="router.push({ name: 'orden-detalle', params: { id: o.orden_id } })"
                        class="font-semibold text-blue-600 hover:text-blue-800 shrink-0"
                      >{{ o.orden_referencia ?? ('#' + o.orden_numero) }}</button>
                      <span v-if="o.cliente_nombre" class="text-gray-600 min-w-0 break-words">{{ o.cliente_nombre }}</span>
                    </div>
                    <div class="text-right shrink-0">
                      <p class="font-semibold text-green-700">{{ cop(o.monto_comision) }}</p>
                      <p v-if="Number(o.valor_orden) > 0" class="text-[11px] text-gray-400">de {{ cop(o.valor_orden) }}</p>
                    </div>
                  </div>
                  <div v-if="lineasDelBloque(b).resto"
                       class="flex justify-between gap-2 text-xs rounded-lg px-3 py-2 bg-white border border-red-200">
                    <span class="text-gray-600">{{ b.es_independiente ? 'Su parte del bolsón de restauraciones' : 'Su parte del equipo' }}</span>
                    <span class="font-semibold text-green-700 shrink-0">{{ cop(lineasDelBloque(b).resto) }}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </template>

    <!-- ── POR PAGAR / PENDIENTES / PAGADAS ─────────────────────────────────── -->
    <template v-else>
      <!-- ── LISTAS: todo lo que hay por pagar, una tarjeta por persona ────────
           Con un bloque por mes: si el pago se atrasó, septiembre y octubre
           salen juntos, cada uno con la fecha en que se debía pagar. Un solo
           botón paga del mes más viejo al más nuevo y deja un recibo por mes. -->
      <template v-if="tab === 'lista'">
        <div v-if="cargandoListas" class="flex justify-center py-12">
          <IconoS class="w-8 h-8 text-green-500" />
        </div>

        <div v-else-if="porPagarVisibles.length === 0" class="text-center py-14">
          <ReceiptPercentIcon class="w-12 h-12 text-gray-300 mx-auto mb-2" />
          <p class="text-gray-400 text-sm">
            {{ vendedorSel ? 'Esta persona no tiene nada listo para pagar'
              : mesListas ? `No hay nada listo para pagar de ${nombreMes(mesListas)}` : 'No hay nada listo para pagar' }}
          </p>
        </div>

        <div v-else class="rejilla-ancha">
          <!-- Lo que quedó sin pagar de un 20 que ya pasó -->
          <div
            v-for="a in listasData.atrasados"
            :key="a.mes"
            class="flex items-start gap-2 bg-white border border-red-200 rounded-xl px-4 py-3"
          >
            <ExclamationCircleIcon class="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
            <p class="text-xs text-red-700">
              <span class="font-semibold">{{ cop(faltaDelMes(a.mes)) }} de {{ nombreMes(a.mes) }} sin pagar</span>
              desde el {{ diaCorto(a.se_cobra_el) }} ({{ a.personas }} persona{{ a.personas !== 1 ? 's' : '' }}).
              Van primero en cada tarjeta.
            </p>
          </div>

          <!-- La cifra grande es lo que falta entregar: con un abono ya dado,
               mostrar la bonificación entera hacía pensar que se debía todo
               (usuario, 2026-11-23). La bonificación completa va debajo. -->
          <div class="col-span-full bg-white rounded-xl shadow-sm border border-gray-100 px-4 py-3 flex justify-between items-center gap-3">
            <div class="min-w-0">
              <p class="text-xs font-semibold text-gray-600">{{ totalesPorPagar.descuenta > 0 ? 'Falta por pagar' : 'Total por pagar' }}</p>
              <p class="text-[11px] text-gray-500">
                {{ porPagarVisibles.length }} persona{{ porPagarVisibles.length !== 1 ? 's' : '' }}
                <template v-if="totalesPorPagar.descuenta > 0"> · ya se les dio {{ cop(totalesPorPagar.descuenta) }}</template>
              </p>
            </div>
            <p class="text-xl font-bold text-green-700 shrink-0">{{ cop(totalesPorPagar.entregar) }}</p>
          </div>

          <div
            v-for="p in porPagarVisibles"
            :key="clavePersona(p)"
            :class="['bg-white rounded-xl shadow-sm border border-gray-100 border-l-4 overflow-hidden', p.atrasada ? 'border-l-red-400' : 'border-l-green-400']"
          >
            <div class="p-4">
              <div class="flex items-start justify-between gap-2">
                <div class="flex-1 min-w-0">
                  <p class="font-semibold text-gray-800 text-sm truncate">{{ p.vendedor_nombre }}</p>
                  <p class="text-xs text-gray-400 mt-0.5 truncate">
                    {{ variasTiendas(p) ? 'Varias tiendas' : p.bloques[0].tienda_nombre }}
                    <template v-if="mesesDe(p).length > 1"> · {{ mesesDe(p).length }} meses por pagar</template>
                  </p>
                  <!-- Lo que viene de un mes anterior, sin abrir los meses (usuario, 2026-12-18) -->
                  <span v-if="loQueTrae(p).length"
                        class="mt-1 inline-flex items-center gap-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-red-100 text-red-700">
                    <ExclamationCircleIcon class="w-3.5 h-3.5" />
                    Trae {{ cop(loQueTrae(p).reduce((s, t) => s + t.monto, 0)) }} de
                    {{ loQueTrae(p).map(t => nombreMes(t.mes)).join(' y ') }}
                  </span>
                </div>
                <div class="text-right shrink-0">
                  <p class="text-lg font-bold text-green-700">{{ cop(p.entregar) }}</p>
                  <p v-if="p.se_descuenta > 0" class="text-[11px] text-gray-500">a entregar</p>
                </div>
              </div>

              <!-- Un bloque por mes, del más viejo al más nuevo -->
              <div class="mt-3 divide-y divide-gray-100 border-t border-gray-100">
                <div v-for="b in p.bloques" :key="claveBloque(p, b)" class="py-2.5">
                  <button type="button" @click="toggleExpandLista(claveBloque(p, b))" class="w-full flex items-start justify-between gap-2 text-left">
                    <div class="min-w-0">
                      <div class="flex items-center gap-1.5 flex-wrap">
                        <span class="text-xs font-semibold text-gray-800 capitalize">{{ nombreMes(b.mes) }}</span>
                        <span
                          :class="['text-[11px] font-semibold px-2 py-0.5 rounded-full',
                            b.atrasada ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700']"
                        >{{ b.atrasada ? `Atrasada · tocaba el ${diaCorto(b.se_cobra_el)}` : `Toca el ${diaCorto(b.se_cobra_el)}` }}</span>
                        <span v-if="b.periodicidad === 'trimestral'" class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-gray-100 text-gray-600">Trimestral</span>
                      </div>
                      <p class="text-[11px] text-gray-400 mt-0.5">
                        <template v-if="variasTiendas(p)">{{ b.tienda_nombre }} · </template>
                        {{ cuantasOrdenes(b) }}
                        <template v-if="b.se_descuenta > 0"> · <span class="text-red-600">{{ textoDescuentoBloque(b) }}</span></template>
                      </p>
                      <!-- De qué está hecho lo que se paga ese mes, sin abrirlo: la cifra de la
                           derecha es el total; la bonificación de la tienda solo es una parte (Manuela, sep 2026). -->
                      <p v-if="desgloseDelBloque(b).length > 1" class="text-[11px] text-gray-500 mt-0.5">
                        {{ desgloseDelBloque(b).map(x => `${x.nombre} ${cop(x.monto)}`).join(' + ') }}
                      </p>
                      <p v-for="(t, i) in textoPendientes(p, b)" :key="i" class="text-[11px] text-amber-700 mt-0.5">{{ t }}</p>
                      <p v-if="b.es_independiente && b.de_restauraciones_compartidas > 0" class="text-[11px] text-gray-500 mt-0.5">
                        incluye bolsón de restauraciones
                      </p>
                    </div>
                    <div class="text-right shrink-0 flex items-center gap-1.5">
                      <span class="text-sm font-semibold text-gray-800">{{ cop(b.entregar) }}</span>
                      <!-- Flecha visible y grande: antes era gris clarito y hacía falta
                           escribir "Toca el mes para ver cuáles". -->
                      <span class="w-7 h-7 flex items-center justify-center rounded-full bg-gray-100 text-gray-600">
                        <ChevronUpIcon v-if="expandidosListas.has(claveBloque(p, b))" class="w-4 h-4" />
                        <ChevronDownIcon v-else class="w-4 h-4" />
                      </span>
                    </div>
                  </button>

                  <!-- Las órdenes que entran en el pago de ese mes -->
                  <div v-if="expandidosListas.has(claveBloque(p, b))" class="despliega mt-2 space-y-1.5">
                    <!-- De dónde sale lo de este mes: lo que hay que poder decirle a la persona -->
                    <div class="rounded-lg bg-gray-50 px-3 py-2 space-y-1.5">
                      <p class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide">De dónde sale</p>
                      <ul class="space-y-1">
                        <li v-for="(l, i) in porQueSale(p, b)" :key="i" class="text-[11px] text-gray-700 leading-snug flex gap-1.5">
                          <span class="text-gray-300 shrink-0">•</span><span>{{ l }}</span>
                        </li>
                      </ul>
                      <CuentaDeLaTienda v-if="tiendaDelBloque(b)?.pool && !b.es_independiente" :tienda="tiendaDelBloque(b)" :vendedor-id="p.vendedor_id" class="bg-white" />
                    </div>
                    <!-- Todas las de la tienda, las venda quien las venda: sumadas dan lo suyo -->
                    <OrdenesDeLaTienda
                      v-for="c in b.cuentas_tienda ?? []"
                      :key="'tienda' + c.mes"
                      :cuenta="c"
                      :mes-texto="b.cuentas_tienda.length > 1 || c.mes !== b.mes ? nombreMes(c.mes) : ''"
                      :viene-de="c.mes !== b.mes ? nombreMes(c.mes) : ''"
                    />
                    <p v-if="ordenesAparte(b).length" class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide pt-1">
                      {{ b.cuentas_tienda?.length ? 'Aparte de la bonificación de la tienda' : 'Órdenes que entran' }}
                    </p>
                    <div
                      v-for="o in ordenesAparte(b)"
                      :key="o.id"
                      :class="['flex items-start justify-between gap-2 text-xs rounded-lg px-3 py-2', b.atrasada ? 'border border-red-200' : 'bg-gray-50']"
                    >
                      <!-- Número y cliente arriba; las marcas debajo. Antes iba la fecha y,
                           en el celular, las marcas y la fecha se montaban unas encima de
                           otras (usuario, 2026-12-01). El nombre largo se recorta. -->
                      <div class="min-w-0 flex-1">
                        <div class="flex items-baseline gap-1.5 min-w-0">
                          <button
                            v-if="o.orden_id"
                            @click="router.push({ name: 'orden-detalle', params: { id: o.orden_id } })"
                            class="font-semibold text-blue-600 hover:text-blue-800 shrink-0"
                          >{{ o.orden_referencia ?? ('#' + o.orden_numero) }}</button>
                          <span v-else class="font-semibold text-gray-600 shrink-0">Sin orden</span>
                          <span class="text-gray-600 min-w-0 break-words">
                            {{ o.cliente_nombre || fmtFecha(o.fecha_venta) }}
                          </span>
                        </div>
                        <div
                          v-if="deQuienEs(p, o) || b.atrasada || o.de_mes || o.sin_descontar_iva || (o.forma_pago && o.forma_pago !== 'pool') || o.es_compartida || Number(o.costo_datafono) > 0"
                          class="flex flex-wrap gap-1 mt-1"
                        >
                          <span v-if="deQuienEs(p, o)"
                                :class="['text-[11px] font-semibold px-1.5 py-0.5 rounded', deQuienEs(p, o).startsWith('Suya') ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-600']">{{ deQuienEs(p, o) }}</span>
                          <span v-if="o.de_mes || b.atrasada"
                                class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-red-100 text-red-700">Viene de {{ mesCorto(o.de_mes || b.mes) }}</span>
                          <span
                            v-if="o.sin_descontar_iva"
                            class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-rose-100 text-rose-700"
                          >Sin restar IVA</span>
                          <span
                            v-if="o.forma_pago && o.forma_pago !== 'pool'"
                            :class="['text-[11px] font-semibold px-1.5 py-0.5 rounded', formaPago(o).clase]"
                          >{{ formaPago(o).etiqueta }}</span>
                          <!-- Por qué la base es menor que la orden: compartida o tarjeta -->
                          <span v-if="o.es_compartida" class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-600">Compartida</span>
                          <span
                            v-if="Number(o.costo_datafono) > 0"
                            class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-600"
                            :title="`Pagó ${cop(o.pagado_tarjeta)} con tarjeta o Addi: la franquicia se lleva ${cop(o.costo_datafono)} y sobre eso no se bonifica`"
                          >Tarjeta −{{ cop(o.costo_datafono) }}</span>
                        </div>
                        <!-- Una orden que otro compartió con la tienda: el "de $…" de la derecha
                             es SU parte, no el valor de la orden. Con R-1128 salía "$50.000 de
                             $1.000.000" en Paola y en Martha y parecía que la orden valía eso
                             (vale $3.000.000; la tienda cobra sobre eso y se parte entre las tres). -->
                        <p v-if="o.abono_de_almacen && Number(o.valor_orden_entera) > Number(o.valor_orden) + 1"
                           class="text-[11px] text-gray-500 leading-snug mt-1">
                          Le toca {{ cop(o.valor_orden) }} de una orden de {{ cop(o.valor_orden_entera) }}:
                          lo de la tienda se reparte entre su equipo.
                        </p>
                      </div>
                      <!-- Bonificación arriba y valor de la orden debajo, en vez de en una línea -->
                      <div class="text-right shrink-0">
                        <p class="font-semibold text-green-700">{{ cop(o.monto_comision) }}</p>
                        <p class="text-[11px] text-gray-400">de {{ cop(o.valor_orden) }}</p>
                      </div>
                    </div>
                    <!-- Lo que hay que sumar para llegar a lo del mes -->
                    <div v-if="b.cuentas_tienda?.length && b.cuentas_tienda.length + (totalAparte(b) > 0 ? 1 : 0) > 1"
                         class="flex justify-between gap-2 text-xs rounded-lg bg-gray-50 px-3 py-2">
                      <span class="text-gray-600">
                        {{ [...b.cuentas_tienda.map(c => `Tienda${b.cuentas_tienda.length > 1 ? ' ' + nombreMes(c.mes) : ''} ${cop(c.por_pagar)}`),
                            ...(totalAparte(b) > 0 ? [`aparte ${cop(totalAparte(b))}`] : [])].join(' + ') }}
                      </span>
                      <span class="font-bold text-gray-800 shrink-0">= {{ cop(b.lista) }}</span>
                    </div>
                    <!-- Lo que un independiente cobra de las restauraciones de otros, para
                         que al sumar a mano dé lo del mes (usuario, 2026-12-02). -->
                    <template v-for="c in [delBolson(p, b)]" :key="'comp' + claveBloque(p, b)">
                      <template v-if="c">
                        <div class="flex items-baseline justify-between gap-2 pt-2">
                          <p class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide">Del bolsón: restauraciones de otros</p>
                          <span class="text-xs font-semibold text-green-700 shrink-0">+ {{ cop(c.total) }}</span>
                        </div>
                        <p class="text-[11px] text-gray-500 leading-snug">Cada restauración del bolsón le paga su parte a cada independiente, la haya hecho quien la haya hecho.</p>
                        <div
                          v-for="o in c.items"
                          :key="'c' + o.referencia"
                          class="flex items-start justify-between gap-2 text-xs rounded-lg px-3 py-2 border border-gray-200"
                        >
                          <div class="min-w-0 flex-1">
                            <div class="flex items-baseline gap-1.5 min-w-0">
                              <span class="font-semibold text-gray-700 shrink-0">{{ o.referencia }}</span>
                              <span v-if="o.cliente" class="text-gray-600 min-w-0 break-words">{{ o.cliente }}</span>
                            </div>
                            <p class="text-[11px] text-gray-500">de {{ o.de }}</p>
                          </div>
                          <div class="text-right shrink-0">
                            <p class="font-semibold text-green-700">{{ cop(o.aporte) }}</p>
                            <p class="text-[11px] text-gray-400">de {{ cop(o.valor) }}</p>
                          </div>
                        </div>
                        <p v-if="!c.items.length" class="text-[11px] text-gray-500">
                          Las órdenes de donde sale no están en este pago (ya se les pagó a los demás o no están listas).
                        </p>
                        <!-- La cuenta que se puede hacer a mano -->
                        <div class="flex justify-between text-xs rounded-lg bg-gray-50 px-3 py-2">
                          <span class="text-gray-600">Sus órdenes {{ cop(c.deSusOrdenes) }} + bolsón {{ cop(c.total) }}</span>
                          <span class="font-bold text-gray-800">= {{ cop(b.lista) }}</span>
                        </div>
                      </template>
                    </template>
                    <!-- Las que todavía no cuentan, una por una: antes solo salía
                         "3 todavía pendientes" y no se sabía cuáles (usuario, 2026-11-24). -->
                    <template v-if="(b.ordenes_pendientes ?? []).length">
                      <p class="text-[11px] font-semibold text-amber-700 uppercase tracking-wide pt-1">Todavía no cuentan</p>
                      <div
                        v-for="o in b.ordenes_pendientes"
                        :key="'pend' + (o.orden_id ?? o.referencia)"
                        class="flex items-center justify-between gap-2 text-xs rounded-lg px-3 py-2 border border-amber-200"
                      >
                        <div class="flex items-center gap-2 min-w-0">
                          <button
                            v-if="o.orden_id"
                            @click="router.push({ name: 'orden-detalle', params: { id: o.orden_id } })"
                            class="font-semibold text-blue-600 hover:text-blue-800 truncate"
                          >{{ o.referencia ?? 'Orden' }}</button>
                          <span v-else class="font-semibold text-gray-600 truncate">{{ o.referencia ?? 'Orden' }}</span>
                          <span v-if="o.cliente" class="text-gray-500 min-w-0 break-words">{{ o.cliente }}</span>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                          <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800">
                            {{ porQueNoCuenta(p, b, o) }}
                          </span>
                          <span v-if="Number(o.le_suma) > 0" class="font-semibold text-gray-500">+{{ cop(o.le_suma) }}</span>
                        </div>
                      </div>
                    </template>
                    <PorEntrarDelEquipo
                      :ordenes="b.ordenes_equipo ?? []"
                      :falta="b.falta_por_entrar"
                      :req-pct="reglasListasDe(b.mes, b.tienda_id, p.vendedor_id).req_pagado_pct"
                    />
                    <p v-if="b.es_independiente && !delBolson(p, b)" class="text-[11px] text-gray-600">
                      Además de sus órdenes cobra su parte del bolsón de restauraciones:
                      el total del mes ya lo incluye.
                    </p>
                  </div>
                </div>
              </div>

              <!-- Lo que vendió en otra tienda donde no hubo bonificación: también hay que decírselo -->
              <div
                v-for="v in p.en_tiendas_sin_pago ?? []"
                :key="`${v.tienda_id}_${v.mes_de_la_cuenta}`"
                class="mt-1 mb-2 rounded-lg border border-gray-200 px-3 py-2"
              >
                <div class="flex items-start justify-between gap-2">
                  <p class="text-[11px] text-gray-700 leading-snug">
                    También vendió en <span class="font-semibold">{{ v.tienda_nombre }}</span>
                    ({{ v.meses.map(nombreMes).join(' y ') }}): {{ v.ordenes }} {{ v.ordenes !== 1 ? 'órdenes' : 'orden' }} por {{ cop(v.ventas) }}.
                  </p>
                  <span class="text-sm font-semibold text-gray-400 shrink-0">{{ cop(0) }}</span>
                </div>
                <ul class="mt-1 space-y-0.5">
                  <li v-for="(l, i) in motivoSinPago(v)" :key="i" class="text-[11px] text-gray-500 leading-snug flex gap-1.5">
                    <span class="text-gray-300 shrink-0">•</span><span>{{ l }}</span>
                  </li>
                </ul>
              </div>

              <div v-if="p.se_descuenta > 0" class="flex justify-between text-[11px] text-gray-500 border-t border-gray-100 pt-2">
                <span>Bonificación {{ cop(p.lista) }} · {{ p.bloques.some(b => b.abonos > 0) ? 'anticipos y abonos' : 'anticipos' }} − {{ cop(p.se_descuenta) }}</span>
                <span v-if="p.sigue_debiendo > 0" class="text-amber-700">sigue debiendo {{ cop(p.sigue_debiendo) }}</span>
              </div>
              <!-- Por qué se le descuenta: una venta cancelada o que bajó después de pagarse. -->
              <p v-for="(t, i) in cobrosDeMasTexto(p)" :key="'demas' + i" class="text-[11px] text-red-600 mt-1">{{ t }}</p>

              <button
                v-if="auth.pagaComisiones"
                @click="pagarPersona(p)"
                :disabled="pagandoListas === clavePersona(p)"
                class="mt-3 w-full flex items-center justify-between bg-green-600 hover:bg-green-700 disabled:opacity-50 text-white rounded-xl px-4 py-2.5 transition-colors"
              >
                <span class="text-xs font-semibold">
                  {{ pagandoListas === clavePersona(p) ? 'Pagando…'
                    : (mesesDe(p).length > 1 ? `Pagar los ${mesesDe(p).length} meses` : 'Pagar todo')
                      + (p.se_descuenta > 0 ? ' · a entregar' : '') }}
                </span>
                <span class="text-sm font-bold">{{ cop(p.entregar) }}</span>
              </button>
              <!-- Pagar un mes y después el otro: solo el más viejo, que es
                   el único que se puede pagar sin saltarse ninguno. -->
              <button
                v-if="mesesDe(p).length > 1 && auth.pagaComisiones"
                type="button"
                @click="pagarPersona(p, true)"
                :disabled="pagandoListas === clavePersona(p) + '_mes'"
                class="mt-2 w-full flex items-center justify-between border border-green-600 text-green-700 hover:bg-green-50 disabled:opacity-50 rounded-xl px-4 py-2 transition-colors"
              >
                <span class="text-xs font-semibold">
                  {{ pagandoListas === clavePersona(p) + '_mes' ? 'Pagando…' : `Pagar solo ${nombreMes(p.bloques[0].mes)}` }}
                </span>
                <span class="text-sm font-bold">{{ cop(entregarMesMasViejo(p)) }}</span>
              </button>
              <p v-if="mesesDe(p).length > 1" class="text-[11px] text-gray-400 mt-1.5 text-center">
                Se paga primero {{ nombreMes(p.bloques[0].mes) }}. Queda un recibo por mes.
              </p>
              <button
                v-if="auth.pagaComisiones && p.entregar > 0"
                type="button"
                @click="abrirAbono(p)"
                class="mt-2 w-full text-xs font-semibold text-green-700 hover:text-green-800 border border-green-200 rounded-lg py-2"
              >Registrar abono</button>
              <button
                v-if="auth.pagaComisiones"
                type="button"
                @click="comprobanteDePersona(p)"
                class="mt-2 w-full flex items-center justify-center gap-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-50 border border-blue-200 rounded-lg py-2"
              ><PrinterIcon class="w-4 h-4" /> Comprobante para firmar</button>
            </div>
          </div>
        </div>

        <!-- Las tiendas donde nadie cobra en este pago, y por qué: también hay que
             poder decírselo al vendedor (dueño, 2026-11-04) -->
        <div v-if="!cargandoListas && tiendasSinPago.length" class="mt-4 rejilla-ancha">
          <p class="col-span-full text-xs font-semibold text-gray-600">Tiendas sin bonificación en este pago</p>
          <div
            v-for="t in tiendasSinPago"
            :key="`${t.tienda_id}_${t.mes}`"
            class="bg-white rounded-xl shadow-sm border border-gray-100 border-l-4 border-l-gray-300 p-4 space-y-2"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="font-semibold text-gray-800 text-sm truncate">{{ t.tienda_nombre }}</p>
                <p class="text-xs text-gray-400 mt-0.5 capitalize">
                  {{ t.pool?.periodicidad === 'trimestral' ? `Trimestre ${t.pool?.trimestre?.trimestre ?? ''}` : nombreMes(t.mes) }}
                </p>
              </div>
              <p class="text-lg font-bold text-gray-400 shrink-0">{{ cop(0) }}</p>
            </div>
            <ul class="space-y-1">
              <li v-for="(l, i) in t.lineas" :key="i" class="text-[11px] text-gray-700 leading-snug flex gap-1.5">
                <span class="text-gray-300 shrink-0">•</span><span>{{ l }}</span>
              </li>
            </ul>
            <CuentaDeLaTienda :tienda="t" />
            <div v-if="t.vendieron?.length" class="rounded-lg border border-gray-100 px-2.5 py-1.5">
              <p class="text-[11px] text-gray-400 mb-0.5">Quién vendió aquí (a cada uno hay que decirle esto)</p>
              <div v-for="v in t.vendieron" :key="v.vendedor_id" class="flex justify-between text-[11px] text-gray-700 py-0.5">
                <span class="truncate">{{ v.nombre }} · {{ v.ordenes }} {{ v.ordenes !== 1 ? 'órdenes' : 'orden' }}</span>
                <span class="shrink-0 ml-2">{{ cop(v.ventas) }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Registrar abono: una parte de lo listo, antes de pagarlo todo -->
        <div v-if="abonoForm" class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="abonoForm = null">
          <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-4 space-y-3">
            <div class="flex items-start justify-between gap-2">
              <div>
                <h3 class="text-base font-bold text-gray-800">Registrar abono</h3>
                <p class="text-xs text-gray-500">{{ abonoForm.persona.vendedor_nombre }}</p>
              </div>
              <button type="button" @click="abonoForm = null" class="text-gray-400 hover:text-gray-600" aria-label="Cerrar">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <p class="text-[11px] text-gray-500 leading-snug">
              Lo que se le dio hoy de una bonificación que ya está lista. Sigue saliendo aquí lo que falta,
              y al pagar se descuenta el abono. La bonificación no cambia.
            </p>

            <div v-if="mesesAbonables(abonoForm.persona).length > 1">
              <p class="text-[11px] text-gray-400 mb-0.5">De la bonificación de</p>
              <select v-model="abonoForm.mes" class="w-full text-sm border border-gray-200 rounded-lg px-3 py-2 bg-white capitalize">
                <option v-for="m in mesesAbonables(abonoForm.persona)" :key="m.mes" :value="m.mes">{{ nombreMes(m.mes) }}</option>
              </select>
            </div>
            <p v-else class="text-xs text-gray-700">De la bonificación de <span class="font-semibold capitalize">{{ nombreMes(abonoForm.mes) }}</span></p>

            <div>
              <div class="flex justify-between items-baseline mb-0.5">
                <p class="text-[11px] text-gray-400">Cuánto se le dio</p>
                <p class="text-[11px] text-gray-500">Falta por entregar: <span class="font-semibold">{{ cop(faltaDelAbono) }}</span></p>
              </div>
              <InputPesos v-model="abonoForm.monto" placeholder="0" class="w-full text-sm text-right border border-gray-200 rounded-lg px-3 py-2" />
            </div>

            <div>
              <p class="text-[11px] text-gray-400 mb-0.5">Nota (opcional)</p>
              <input v-model="abonoForm.nota" maxlength="200" placeholder="Ej: abono del 18 de octubre, en efectivo" class="w-full text-sm border border-gray-200 rounded-lg px-3 py-2" />
            </div>

            <p v-if="Number(abonoForm.monto) > 0 && Number(abonoForm.monto) <= faltaDelAbono" class="text-xs text-gray-600">
              Después le falta <span class="font-semibold">{{ cop(faltaDelAbono - Number(abonoForm.monto)) }}</span>
            </p>

            <button
              type="button"
              @click="guardarAbono"
              :disabled="guardandoAbono"
              class="w-full bg-blue-600 hover:bg-blue-700 disabled:opacity-50 text-white rounded-lg py-2.5 text-xs font-semibold"
            >{{ guardandoAbono ? 'Guardando…' : 'Registrar abono' }}</button>
          </div>
        </div>

        <!-- Recibo: lo que se acaba de pagar, un renglón por mes -->
        <div v-if="recibo" class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="recibo = null">
          <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-4 space-y-3 max-h-[85vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-2">
              <div>
                <h3 class="text-base font-bold text-gray-800">{{ recibo.incompleto ? 'Pago incompleto' : 'Bonificación pagada' }}</h3>
                <p class="text-xs text-gray-500">{{ recibo.vendedor_nombre }}<template v-if="recibo.fecha_pago"> · {{ fmtFecha(recibo.fecha_pago.slice(0, 10)) }}</template></p>
              </div>
              <button type="button" @click="recibo = null" class="text-gray-400 hover:text-gray-600" aria-label="Cerrar">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div
              v-for="r in recibo.recibos"
              :key="`${r.mes}_${r.tienda_id}`"
              class="border border-gray-100 rounded-xl px-3 py-2.5"
            >
              <div class="flex justify-between items-baseline">
                <p class="text-sm font-semibold text-gray-800 capitalize">{{ nombreMes(r.mes) }}</p>
                <p class="text-sm font-bold text-green-700">{{ cop(r.neto) }}</p>
              </div>
              <p class="text-[11px] text-gray-400">
                <template v-if="r.tienda_nombre">{{ r.tienda_nombre }} · </template>se debía pagar el {{ diaCorto(r.se_cobra_el) }}
                · {{ r.pagadas }} renglón{{ r.pagadas !== 1 ? 'es' : '' }}
              </p>
              <p v-if="r.anticipos_descontados > 0" class="text-[11px] text-gray-500 mt-0.5">
                Bonificación {{ cop(r.monto) }} − anticipos y abonos {{ cop(r.anticipos_descontados) }}
              </p>
            </div>

            <div class="flex justify-between items-center border-t border-gray-100 pt-3">
              <span class="text-xs font-semibold text-gray-600">Entregar en total</span>
              <span class="text-lg font-bold text-gray-800">{{ cop(recibo.neto) }}</span>
            </div>
            <button
              v-if="recibo.recibos.some(r => r.pagadas > 0)"
              type="button"
              @click="comprobanteDelRecibo"
              class="w-full flex items-center justify-center gap-1.5 border border-blue-200 text-blue-700 hover:bg-blue-50 rounded-lg py-2.5 text-xs font-semibold"
            ><PrinterIcon class="w-4 h-4" /> Comprobante para firmar</button>
            <button type="button" @click="recibo = null" class="w-full bg-blue-600 hover:bg-blue-700 text-white rounded-lg py-2.5 text-xs font-semibold">
              Listo
            </button>
          </div>
        </div>
      </template>

      <!-- Cargando -->
      <div v-else-if="cargando" class="flex justify-center py-12">
        <IconoS class="w-8 h-8 text-green-500" />
      </div>

      <!-- Vacío -->
      <div v-else-if="filtradas.length === 0" class="text-center py-14">
        <ReceiptPercentIcon class="w-12 h-12 text-gray-300 mx-auto mb-2" />
        <p class="text-gray-400 text-sm">
          {{ tab === 'pendiente' ? 'No hay bonificaciones pendientes' : tab === 'lista' ? 'No hay bonificaciones listas' : 'No hay bonificaciones pagadas' }}
        </p>
      </div>

      <!-- Lista bonificaciones -->
      <div v-else class="rejilla-ancha">
        <div
          v-for="c in filtradas"
          :key="c.id"
          class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden"
          :class="c.atrasada ? 'border-l-4 border-l-red-400' : c.estado_calculado === 'lista' ? 'border-l-4 border-l-green-400' : ''"
        >
          <div class="p-4">
            <div class="flex items-start justify-between gap-2 mb-2">
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-1.5">
                  <p class="font-semibold text-gray-800 text-sm truncate">{{ c.vendedor_nombre }}</p>
                  <span
                    v-if="c.forma_pago && c.forma_pago !== 'pool'"
                    :class="['text-[11px] font-semibold px-1.5 py-0.5 rounded shrink-0', formaPago(c).clase]"
                  >{{ formaPago(c).etiqueta }}</span>
                </div>
                <div class="flex items-center gap-1.5 mt-0.5">
                  <p class="text-xs text-gray-400">
                    {{ c.tienda_nombre }} · Orden {{ c.orden_referencia ?? ('#' + c.orden_numero) }}
                  </p>
                  <button
                    v-if="c.orden_id"
                    @click="router.push({ name: 'orden-detalle', params: { id: c.orden_id } })"
                    class="flex items-center gap-0.5 text-[11px] font-semibold text-blue-600 hover:text-blue-800 transition-colors"
                  >
                    <ArrowTopRightOnSquareIcon class="w-3 h-3" />
                    Ver
                  </button>
                </div>
              </div>
              <div class="text-right shrink-0">
                <p class="text-lg font-bold text-green-700">{{ cop(c.monto_comision) }}</p>
                <p class="text-[11px] text-gray-400">de {{ cop(c.valor_orden) }}</p>
              </div>
            </div>

            <div class="flex items-center justify-between gap-2">
              <span :class="['inline-flex items-center gap-1 text-xs font-semibold px-2 py-0.5 rounded-full', diasLabel(c).bg, diasLabel(c).color]">
                <ExclamationCircleIcon v-if="c.atrasada" class="w-3 h-3" />
                <ClockIcon v-else-if="c.estado_calculado !== 'pagada'" class="w-3 h-3" />
                <CheckCircleIcon v-else class="w-3 h-3" />
                {{ diasLabel(c).text }}
              </span>
              <div class="flex items-center gap-2">
                <button
                  v-if="c.estado_calculado === 'lista' && auth.pagaComisiones && !['independiente_5', 'bolson_restauraciones'].includes(c.forma_pago)"
                  @click="pagar(c.id)"
                  :disabled="pagando === c.id"
                  class="flex items-center gap-1 text-xs font-bold text-white bg-green-600 hover:bg-green-700 rounded-lg px-3 py-1.5 transition-colors disabled:opacity-50"
                >
                  <CheckCircleIcon class="w-3.5 h-3.5" />
                  {{ pagando === c.id ? '…' : 'Marcar pagada' }}
                </button>
                <span v-if="c.estado_calculado === 'pagada'" class="text-xs text-gray-400">
                  Pagada {{ fmtFecha(c.fecha_pago) }}
                  <span v-if="c.pagada_por">por {{ c.pagada_por?.nombre }}</span>
                </span>
                <button
                  v-if="c.estado_calculado === 'pagada' && c.fecha_pago"
                  type="button"
                  @click="comprobanteDePagada(c)"
                  class="text-[11px] font-semibold text-blue-600 hover:text-blue-800"
                  title="Todo lo que se le pagó ese día, para imprimir y firmar"
                >Comprobante</button>
                <button
                  v-if="c.estado_calculado === 'pagada' && auth.pagaComisiones"
                  @click="deshacerPago(c)"
                  :disabled="deshaciendo === c.id"
                  class="text-[11px] font-semibold text-red-600 hover:text-red-800 disabled:opacity-50"
                  title="Marcar como no pagada (queda en el historial)"
                >{{ deshaciendo === c.id ? '…' : 'Deshacer' }}</button>
                <button @click="toggleExpand(c.id)" class="w-8 h-8 -mr-1.5 flex items-center justify-center rounded-full text-gray-500 hover:bg-gray-100" aria-label="Ver detalle">
                  <ChevronUpIcon v-if="expandidos.has(c.id)" class="w-4 h-4" />
                  <ChevronDownIcon v-else class="w-4 h-4" />
                </button>
              </div>
            </div>
          </div>

          <!-- Detalle expandido -->
          <div v-if="expandidos.has(c.id)" class="despliega border-t border-gray-100 px-4 py-3 bg-gray-50 space-y-2">
            <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-1">Requisitos</p>
            <div class="flex items-center justify-between text-xs">
              <div class="flex items-center gap-1.5">
                <CheckCircleIcon v-if="c.req_50_pct" class="w-4 h-4 text-green-500" />
                <XCircleIcon v-else class="w-4 h-4 text-red-400" />
                <span :class="c.req_50_pct ? 'text-green-700' : 'text-gray-500'">{{ num(reglasDe(c).req_pagado_pct) }}% de la orden pagado</span>
              </div>
              <span class="text-gray-400 font-medium">{{ c.pct_pagado }}%</span>
            </div>
            <!-- La meta solo es requisito si se cobra por el pool. En una
                 restauración, o sin meta, salía un ✗ rojo que no significaba
                 nada: la bonificación se paga igual. -->
            <div v-if="dependeDeLaMeta(c)" class="flex items-center justify-between text-xs">
              <div class="flex items-center gap-1.5">
                <CheckCircleIcon v-if="c.meta_cumplida" class="w-4 h-4 text-green-500" />
                <XCircleIcon v-else class="w-4 h-4 text-red-400" />
                <span :class="c.meta_cumplida ? 'text-green-700' : 'text-gray-500'">
                  {{ c.periodicidad === 'trimestral' ? `Trimestre ${c.trimestre} en positivo` : `Meta tienda alcanzada (con lo que tiene ${partePagada(reglasDe(c).meta_req_pagado_pct)})` }}
                </span>
              </div>
              <span v-if="c.periodicidad !== 'trimestral'" class="text-gray-400 font-medium">
                {{ cop(c.total_tienda_mes) }} / {{ c.meta_tienda > 0 ? cop(c.meta_tienda) : 'Sin meta' }}
              </span>
            </div>
            <div v-else class="flex items-center gap-1.5 text-xs">
              <CheckCircleIcon class="w-4 h-4 text-green-500" />
              <span class="text-green-700">No depende de la meta</span>
            </div>
            <div class="flex items-center justify-between text-xs">
              <div class="flex items-center gap-1.5">
                <CheckCircleIcon v-if="c.req_mes_vencido" class="w-4 h-4 text-green-500" />
                <XCircleIcon v-else class="w-4 h-4 text-red-400" />
                <span :class="c.req_mes_vencido ? 'text-green-700' : 'text-gray-500'">
                  {{ c.periodicidad === 'trimestral' ? 'Pago trimestral' : 'Pago mensual' }}
                </span>
              </div>
              <span class="text-gray-400 font-medium">Disponible {{ fmtFecha(c.fecha_disponible) }}</span>
            </div>

            <!-- Fuera del pool la cuenta es de una sola línea, y antes se
                 mostraba el desglose de la bonificación de la tienda aunque no se hubiera pagado así. -->
            <div v-if="!dependeDeLaMeta(c)" class="mt-2 pt-2 border-t border-gray-100 text-xs text-gray-500 space-y-0.5">
              <p class="font-semibold text-gray-600 mb-1">Cálculo</p>
              <p>{{ formaPago(c).resumen }}</p>
              <p>{{ c.abono_de_almacen ? 'Lo que le tocó de la orden' : 'Valor de la orden' }}:
                {{ cop(c.valor_orden) }}</p>
              <p v-if="(c.forma_pago === 'sin_meta_5' || c.forma_pago === 'reemplazo_ventas' || (c.abono_de_almacen && !c.es_restauracion)) && reglasDe(c).iva_en_venta">
                Sin IVA (÷{{ divisor(reglasDe(c).iva_divisor) }}): {{ cop(c.valor_orden / reglasDe(c).iva_divisor) }}
              </p>
              <p class="font-bold text-green-700 border-t border-gray-100 pt-0.5 mt-0.5">
                {{ num(pctDeLaForma(c)) }}% = {{ cop(c.monto_comision) }}
              </p>
            </div>
            <div v-else-if="c.periodicidad === 'trimestral'" class="mt-2 pt-2 border-t border-gray-100 text-xs text-gray-500 space-y-0.5">
              <p class="font-semibold text-gray-600 mb-1">Cálculo (trimestre {{ c.trimestre }})</p>
              <p v-if="c.deficit_inicial > 0" class="text-red-500">Déficit arrastrado del trimestre anterior: − {{ cop(c.deficit_inicial) }}</p>
              <p>Bonificación trimestral de la tienda (después de déficit): {{ cop(c.comision_pool) }}</p>
              <p>{{ parteDelEquipo(c) }}: {{ cop(c.comision_asesor) }}</p>
              <p class="font-semibold text-green-700 border-t border-gray-100 pt-0.5 mt-0.5">Su parte este mes: {{ cop(c.comision_asesor) }}</p>
              <p>Ventas propias mes: {{ cop(c.total_vendedor_mes) }} ({{ c.total_vendedor_mes > 0 ? Math.round(c.valor_orden / c.total_vendedor_mes * 100) : 0 }}% esta orden)</p>
              <p class="font-bold text-green-700">Bonificación esta orden: {{ cop(c.monto_comision) }}</p>
              <p v-if="c.deficit_final > 0" class="text-red-500 font-semibold">Queda debiendo {{ cop(c.deficit_final) }} para el próximo trimestre</p>
            </div>
            <div v-else-if="c.meta_tienda > 0" class="mt-2 pt-2 border-t border-gray-100 text-xs text-gray-500 space-y-0.5">
              <p class="font-semibold text-gray-600 mb-1">Cálculo</p>
              <p>Ventas tienda mes (con el {{ num(reglasDe(c).meta_req_pagado_pct) }}% pagado): {{ cop(c.total_tienda_mes) }}</p>
              <p>Meta tienda: − {{ cop(c.meta_tienda) }}</p>
              <template v-if="poolDeSiempre(reglasDe(c))">
                <p v-if="reglasDe(c).iva_en_venta">Sin IVA (÷{{ divisor(reglasDe(c).iva_divisor) }}): {{ cop(Math.max(0, (c.total_tienda_mes - c.meta_tienda) / reglasDe(c).iva_divisor)) }}</p>
                <p>Bonificación de la tienda {{ num(reglasDe(c).pct_pool) }}%: {{ cop(c.comision_pool) }}</p>
              </template>
              <!-- Por tramos o con bono: la cuenta completa está en "Toda la tienda". -->
              <p v-else>Bonificación de la tienda {{ cuentaPool(reglasDe(c)) }}: {{ cop(c.comision_pool) }}</p>
              <p>{{ parteDelEquipo(c) }}: {{ cop(c.comision_asesor) }}</p>
              <p class="font-semibold text-green-700 border-t border-gray-100 pt-0.5 mt-0.5">Bonificación asesor: {{ cop(c.comision_asesor) }}</p>
              <p>Ventas propias mes: {{ cop(c.total_vendedor_mes) }} ({{ c.total_vendedor_mes > 0 ? Math.round(c.valor_orden / c.total_vendedor_mes * 100) : 0 }}% esta orden)</p>
              <p class="font-bold text-green-700">Bonificación esta orden: {{ cop(c.monto_comision) }}</p>
            </div>
            <div class="pt-1 text-xs text-gray-400">
              Venta: {{ fmtFecha(c.fecha_venta) }} · Mes: {{ c.mes_venta }}
            </div>
          </div>
        </div>
      </div>
    </template>

    <ComprobantePago
      v-if="comprobante"
      v-bind="comprobante"
      :puede-pagar="auth.pagaComisiones"
      :pagando="!!pagandoListas"
      @cerrar="comprobante = null"
      @pagar="pagarDesdeComprobante"
      @foto="guardarFotoListas"
    />

    <!-- Confirmar un pago: a quién, cuánto y de qué -->
    <Teleport to="body">
      <div v-if="confirmacion" class="fixed inset-0 bg-black/40 z-[70] flex items-end sm:items-center justify-center" @click.self="responderConfirmacion(false)">
        <div class="bonificaciones-vista bg-white w-full sm:max-w-sm rounded-t-2xl sm:rounded-2xl p-4 pb-[max(1rem,env(safe-area-inset-bottom))] space-y-3" role="dialog" aria-modal="true" :aria-label="confirmacion.titulo">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <h3 class="text-base font-bold text-gray-800">{{ confirmacion.titulo }}</h3>
              <p v-if="confirmacion.persona" class="text-sm text-gray-600 truncate">{{ confirmacion.persona }}</p>
            </div>
            <button type="button" @click="responderConfirmacion(false)" class="w-8 h-8 -mr-1 flex items-center justify-center rounded-full text-gray-400 hover:bg-gray-100" aria-label="Cerrar">
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>
          <div class="rounded-xl border border-gray-100 px-4 py-3 text-center">
            <p class="text-xs text-gray-500">A entregar</p>
            <p class="text-2xl font-bold text-green-700">{{ cop(confirmacion.monto) }}</p>
          </div>
          <ul v-if="confirmacion.lineas.length" class="space-y-1">
            <li v-for="(l, i) in confirmacion.lineas" :key="i" class="text-xs text-gray-600 leading-snug flex gap-1.5">
              <span class="text-gray-300 shrink-0">•</span><span>{{ l.startsWith('•') ? l.slice(1).trim() : l }}</span>
            </li>
          </ul>
          <div class="flex gap-2 pt-1">
            <button type="button" @click="responderConfirmacion(false)" class="flex-1 text-sm font-semibold py-2.5 rounded-xl border border-gray-200 text-gray-600 hover:bg-gray-50">Cancelar</button>
            <button type="button" @click="responderConfirmacion(true)" class="flex-1 text-sm font-semibold py-2.5 rounded-xl bg-green-600 text-white hover:bg-green-700">{{ confirmacion.boton }}</button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Descargar Excel: qué libro y de qué mes -->
    <div v-if="hojaExcel" class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center" @click.self="hojaExcel = false">
      <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-4 space-y-3 max-h-[85vh] overflow-y-auto">
        <div class="flex items-start justify-between gap-2">
          <div>
            <h3 class="text-base font-bold text-gray-800">Descargar Excel</h3>
            <p class="text-xs text-gray-500">Escoge qué quieres ver</p>
          </div>
          <button type="button" @click="hojaExcel = false" class="text-gray-400 hover:text-gray-600" aria-label="Cerrar">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <!-- 1. Lo que se va a pagar -->
        <label class="block rounded-xl border p-3 cursor-pointer"
          :class="excelOpcion === 'listas' ? 'border-green-500 ring-1 ring-green-500' : 'border-gray-200'">
          <div class="flex items-start gap-2">
            <input type="radio" value="listas" v-model="excelOpcion" class="mt-0.5 accent-green-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">Lo que se va a pagar</p>
              <p class="text-[11px] text-gray-500 leading-snug">Lo mismo que Listas: por persona y tienda, orden por orden, con anticipos y totales.</p>
              <div v-if="excelOpcion === 'listas'" class="mt-2 flex items-center justify-between gap-2">
                <p class="text-[11px] text-gray-600">{{ excelMesListas ? `Solo ${nombreMes(excelMesListas)}` : 'Todo lo que hay por pagar' }}</p>
                <div class="flex items-center gap-2">
                  <button v-if="excelMesListas" type="button" @click.prevent="excelMesListas = ''" class="text-[11px] text-blue-600 font-semibold">Todo</button>
                  <input type="month" v-model="excelMesListas" class="text-xs border border-gray-200 rounded-lg px-2 py-1" />
                </div>
              </div>
            </div>
          </div>
        </label>

        <!-- 1b. Pagos pendientes: estado de cuenta por persona -->
        <label class="block rounded-xl border p-3 cursor-pointer"
          :class="excelOpcion === 'pendientes' ? 'border-green-500 ring-1 ring-green-500' : 'border-gray-200'">
          <div class="flex items-start gap-2">
            <input type="radio" value="pendientes" v-model="excelOpcion" @change="cargarPendientesParaMandar" class="mt-0.5 accent-green-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">Pagos pendientes</p>
              <p class="text-[11px] text-gray-500 leading-snug">Por persona, mes por mes: cuánto le toca, cuánto ya se le dio en abonos y anticipos, cuánto falta y desde cuándo está atrasado. También lo que todavía no se puede pagar y por qué. De todos, o solo de una tienda, un independiente o una persona para mandárselo.</p>
              <div v-if="excelOpcion === 'pendientes'" class="mt-2 space-y-1">
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600 shrink-0">De quién</p>
                  <p v-if="cargandoPendientes" class="text-[11px] text-gray-500">Cargando…</p>
                  <select v-else v-model="excelPendDe" class="min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white">
                    <option value="">Todos</option>
                    <optgroup v-if="opcionesPendientes.tiendas.length" label="Una tienda">
                      <option v-for="t in opcionesPendientes.tiendas" :key="'t' + t.id" :value="'t:' + t.id">{{ t.nombre }}</option>
                    </optgroup>
                    <optgroup v-if="opcionesPendientes.independientes.length" label="Un independiente">
                      <option v-for="t in opcionesPendientes.independientes" :key="'i' + t.id" :value="'i:' + t.id">{{ t.nombre }}</option>
                    </optgroup>
                    <optgroup v-if="personasDePendientes.length" label="Una persona (todas sus tiendas)">
                      <option v-for="p in personasDePendientes" :key="'p' + p.id" :value="'p:' + p.id">{{ p.nombre }}</option>
                    </optgroup>
                  </select>
                </div>
                <p v-if="excelPendDe.startsWith('t:')" class="text-[11px] text-gray-500 leading-snug">Solo lo de esa tienda: cada persona con lo que se le debe allá y lo que se le descuenta de eso.</p>
                <p v-else-if="excelPendDe.startsWith('p:') || excelPendDe.startsWith('i:')" class="text-[11px] text-gray-500 leading-snug">Solo lo de esa persona: todos sus meses pendientes, sus anticipos y abonos, y lo que todavía no se puede pagar.</p>
              </div>
            </div>
          </div>
        </label>

        <!-- 2. Un mes completo -->
        <label class="block rounded-xl border p-3 cursor-pointer"
          :class="excelOpcion === 'mes' ? 'border-green-500 ring-1 ring-green-500' : 'border-gray-200'">
          <div class="flex items-start gap-2">
            <input type="radio" value="mes" v-model="excelOpcion" class="mt-0.5 accent-green-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">Un mes completo</p>
              <p class="text-[11px] text-gray-500 leading-snug">Cualquier mes, entero: cada tienda contra su meta, cada persona, cada orden con su cuenta, independientes y reemplazos.</p>
              <div v-if="excelOpcion === 'mes'" class="mt-2 space-y-2">
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600">Mes</p>
                  <input type="month" v-model="excelMes" @change="cargarPersonasExcel" class="text-xs border border-gray-200 rounded-lg px-2 py-1" />
                </div>
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600 shrink-0">Persona</p>
                  <select v-model="excelVendedor" class="min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white">
                    <option value="">Todas</option>
                    <option v-for="p in excelPersonas" :key="p.id" :value="p.id">{{ p.nombre }}</option>
                  </select>
                </div>
                <p v-if="excelMes === mesDeHoy()" class="text-[11px] text-amber-700">Es el mes en curso: las cifras todavía cambian.</p>
              </div>
            </div>
          </div>
        </label>

        <!-- 3. Una tienda, para mandárselo a sus vendedores -->
        <label class="block rounded-xl border p-3 cursor-pointer"
          :class="excelOpcion === 'tienda' ? 'border-green-500 ring-1 ring-green-500' : 'border-gray-200'">
          <div class="flex items-start gap-2">
            <input type="radio" value="tienda" v-model="excelOpcion" @change="cargarTiendasExcel" class="mt-0.5 accent-green-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">Una tienda o un independiente, para mandárselo</p>
              <p class="text-[11px] text-gray-500 leading-snug">Una tienda en un mes, para mandárselo al equipo: qué se le paga a cada uno, si ya está listo o ya se pagó, y por qué (días, reemplazos, órdenes sin la mitad, tarjeta, la cuenta del pool). Una hoja por persona. Los independientes no son de ninguna tienda: cada uno sale solo, con sus ventas y el bolsón de restauraciones. O, en vez del mes, todos sus pagos pendientes.</p>
              <div v-if="excelOpcion === 'tienda'" class="mt-2 space-y-2">
                <div class="flex bg-gray-100 rounded-xl p-1">
                  <button v-for="q in [{ k: 'mes', t: 'Bonificación del mes' }, { k: 'pendientes', t: 'Pagos pendientes' }]" :key="q.k" type="button"
                    @click.prevent="elegirQueMandar('tienda', q.k)"
                    class="flex-1 text-[11px] font-semibold py-1 rounded-lg"
                    :class="excelQueTienda === q.k ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500'">{{ q.t }}</button>
                </div>
                <template v-if="excelQueTienda === 'pendientes'">
                  <p class="text-[11px] text-gray-500 leading-snug">Todo lo que se le debe: los meses atrasados, cuánto le toca a cada uno, lo que ya se le dio en anticipos y abonos, lo que falta y lo que todavía no se puede pagar, con el porqué. Solo lo de esa tienda o ese independiente.</p>
                  <div class="flex items-center justify-between gap-2">
                    <p class="text-[11px] text-gray-600 shrink-0">De quién</p>
                    <p v-if="cargandoPendientes" class="text-[11px] text-gray-500">Cargando…</p>
                    <select v-else v-model="excelTiendaPend" class="min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white">
                      <option value="">{{ opcionesPendientes.tiendas.length || opcionesPendientes.independientes.length ? 'Escoge' : 'Nadie tiene pagos pendientes' }}</option>
                      <optgroup v-if="opcionesPendientes.tiendas.length" label="Tiendas">
                        <option v-for="t in opcionesPendientes.tiendas" :key="'t' + t.id" :value="'t:' + t.id">{{ t.nombre }}</option>
                      </optgroup>
                      <optgroup v-if="opcionesPendientes.independientes.length" label="Independientes">
                        <option v-for="t in opcionesPendientes.independientes" :key="'i' + t.id" :value="'i:' + t.id">{{ t.nombre }}</option>
                      </optgroup>
                    </select>
                  </div>
                </template>
                <template v-else>
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600">Mes</p>
                  <input type="month" v-model="excelMesTienda" @change="cargarTiendasExcel" class="text-xs border border-gray-200 rounded-lg px-2 py-1" />
                </div>
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600 shrink-0">De quién</p>
                  <select v-model="excelTienda" class="min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white">
                    <option value="">{{ excelTiendas.length ? 'Escoge' : 'Sin bonificaciones ese mes' }}</option>
                    <optgroup v-if="excelTiendas.some(t => t.tipo !== 'independiente')" label="Tiendas">
                      <option v-for="t in excelTiendas.filter(t => t.tipo !== 'independiente')" :key="'t' + t.id" :value="'t:' + t.id">{{ t.nombre }}</option>
                    </optgroup>
                    <optgroup v-if="excelTiendas.some(t => t.tipo === 'independiente')" label="Independientes">
                      <option v-for="t in excelTiendas.filter(t => t.tipo === 'independiente')" :key="'i' + t.id" :value="'i:' + t.id">{{ t.nombre }}</option>
                    </optgroup>
                  </select>
                </div>
                <p class="text-[11px] text-gray-500">Trae los anticipos y abonos de cada uno.</p>
                </template>
              </div>
            </div>
          </div>
        </label>

        <!-- 4. Una persona, con todas las tiendas donde estuvo -->
        <label class="block rounded-xl border p-3 cursor-pointer"
          :class="excelOpcion === 'persona' ? 'border-green-500 ring-1 ring-green-500' : 'border-gray-200'">
          <div class="flex items-start gap-2">
            <input type="radio" value="persona" v-model="excelOpcion" @change="cargarPersonasDelMes" class="mt-0.5 accent-green-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">Una persona, para mandárselo</p>
              <p class="text-[11px] text-gray-500 leading-snug">Solo lo de una persona en el mes, en un archivo: si estuvo en dos tiendas (cubrió a alguien en otra), un resumen con el total y una hoja por cada tienda. En el Excel de cada tienda sigue saliendo igual. O, en vez del mes, todos sus pagos pendientes.</p>
              <div v-if="excelOpcion === 'persona'" class="mt-2 space-y-2">
                <div class="flex bg-gray-100 rounded-xl p-1">
                  <button v-for="q in [{ k: 'mes', t: 'Bonificación del mes' }, { k: 'pendientes', t: 'Pagos pendientes' }]" :key="q.k" type="button"
                    @click.prevent="elegirQueMandar('persona', q.k)"
                    class="flex-1 text-[11px] font-semibold py-1 rounded-lg"
                    :class="excelQuePersona === q.k ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500'">{{ q.t }}</button>
                </div>
                <template v-if="excelQuePersona === 'pendientes'">
                  <p class="text-[11px] text-gray-500 leading-snug">Todo lo que se le debe a esa persona, de todas las tiendas donde estuvo: meses atrasados, lo que ya se le dio en anticipos y abonos, lo que falta y lo que todavía no se puede pagar, con el porqué.</p>
                  <div class="flex items-center justify-between gap-2">
                    <p class="text-[11px] text-gray-600 shrink-0">Persona</p>
                    <p v-if="cargandoPendientes" class="text-[11px] text-gray-500">Cargando…</p>
                    <select v-else v-model="excelPersonaPend" class="min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white">
                      <option value="">{{ opcionesPendientes.personas.length ? 'Escoge' : 'Nadie tiene pagos pendientes' }}</option>
                      <option v-for="p in opcionesPendientes.personas" :key="p.id" :value="p.id">{{ p.nombre }}</option>
                    </select>
                  </div>
                </template>
                <template v-else>
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600">Mes</p>
                  <input type="month" v-model="excelMesPersona" @change="cargarPersonasDelMes" class="text-xs border border-gray-200 rounded-lg px-2 py-1" />
                </div>
                <div class="flex items-center justify-between gap-2">
                  <p class="text-[11px] text-gray-600 shrink-0">Persona</p>
                  <select v-model="excelPersona" class="min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white">
                    <option value="">{{ excelPersonasMes.length ? 'Escoge' : 'Sin bonificaciones ese mes' }}</option>
                    <option v-for="p in excelPersonasMes" :key="p.id" :value="p.id">{{ p.nombre }}</option>
                  </select>
                </div>
                </template>
              </div>
            </div>
          </div>
        </label>

        <!-- 5. Cómo va el mes -->
        <label class="block rounded-xl border p-3 cursor-pointer"
          :class="excelOpcion === 'como_va' ? 'border-green-500 ring-1 ring-green-500' : 'border-gray-200'">
          <div class="flex items-start gap-2">
            <input type="radio" value="como_va" v-model="excelOpcion" class="mt-0.5 accent-green-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">Cómo va el mes <span class="text-[11px] font-semibold text-amber-700 border border-amber-300 rounded-full px-1.5 py-0.5 ml-1">estimado</span></p>
              <p class="text-[11px] text-gray-500 leading-snug">
                <span class="capitalize">{{ nombreMes(mesDeHoy()) }}</span> a hoy: cuánto le falta a cada tienda para la meta, cuánto hay que
                vender por día, qué órdenes faltan por cobrar para que cuenten y cuánto daría si cerrara hoy.
              </p>
            </div>
          </div>
        </label>

        <button
          type="button"
          @click="descargarExcel"
          :disabled="exportando"
          class="w-full flex items-center justify-center gap-1.5 bg-green-600 hover:bg-green-700 disabled:opacity-50 text-white rounded-lg py-2.5 text-xs font-semibold"
        >
          <ArrowDownTrayIcon class="w-4 h-4" />
          {{ !exportando ? 'Descargar'
            : !pendientesParaMandar && (excelOpcion === 'pendientes' || (excelOpcion === 'tienda' && excelQueTienda === 'pendientes') || (excelOpcion === 'persona' && excelQuePersona === 'pendientes'))
              ? 'Calculando los pagos pendientes… puede tardar un minuto'
              : 'Armando el Excel…' }}
        </button>
      </div>
    </div>


    <!-- ── Hoja de Metas ─────────────────────────────────────────────────────
         Metas, equipos, reemplazos, anticipos e historial en una hoja aparte
         (usuario, 2026-12-01). Antes se abrían en medio de la página, debajo de
         los independientes, y había que bajar a buscar si se habían abierto.
         Va en un Teleport para que el botón del asistente no quede encima. -->
    <Teleport to="body">
      <Transition name="hoja-metas">
        <div
          v-if="mostrarMetas"
          class="fixed inset-0 bg-black/40 z-[60] flex items-end sm:items-center justify-center sm:p-4"
          @click.self="cerrarHojaMetas"
        >
          <div class="bonificaciones-vista hoja-metas-panel bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl h-[88vh] sm:h-[80vh] flex flex-col shadow-xl overflow-hidden"
               role="dialog" aria-modal="true" aria-label="Metas y equipos">
            <!-- Encabezado fijo: título, mes, cerrar y pestañas -->
            <div class="shrink-0 bg-white px-4 pt-2 pb-3 border-b border-gray-100">
              <div class="sm:hidden mx-auto mb-2 h-1 w-10 rounded-full bg-gray-200"></div>
              <div class="flex items-center justify-between gap-2">
                <h3 class="text-base font-bold text-gray-800 flex items-center gap-1.5 min-w-0">
                  <Cog6ToothIcon class="w-4 h-4 text-gray-400 shrink-0" />
                  <span class="truncate">Metas y equipos</span>
                </h3>
                <button type="button" @click="cerrarHojaMetas"
                        class="w-8 h-8 -mr-1 shrink-0 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-600 hover:bg-gray-100"
                        aria-label="Cerrar">
                  <XMarkIcon class="w-5 h-5" />
                </button>
              </div>
              <label class="mt-1 flex items-center gap-2 text-xs text-gray-500">
                Mes
                <input
                  type="month"
                  v-model="mesActual"
                  @change="cambiarMesEnMetas"
                  class="text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                />
              </label>

              <div class="mt-3 flex bg-gray-100 rounded-xl p-1">
                <button
                  v-for="p in [{ v: 'tiendas', t: 'Tiendas' }, { v: 'anticipos', t: 'Anticipos' }, { v: 'historial', t: 'Historial' }]"
                  :key="p.v"
                  type="button"
                  @click="irAPestanaMetas(p.v)"
                  :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors',
                    pestanaMetas === p.v ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500 hover:text-gray-700']"
                >
                  {{ p.t }}
                  <span v-if="p.v === 'tiendas' && metas.length" class="ml-0.5 text-[11px] font-semibold text-gray-400">{{ metas.length }}</span>
                </button>
              </div>
            </div>

            <!-- Contenido: lo único que se desplaza -->
            <div class="flex-1 overflow-y-auto overscroll-contain px-4 pt-4 pb-8">
              <!-- Tiendas: meta, si se comparte, periodicidad, equipo y reemplazos -->
              <div v-if="pestanaMetas === 'tiendas'" class="space-y-4">
                <p v-if="!metas.length" class="text-xs text-gray-400 text-center py-8">No hay tiendas para {{ nombreMes(mesActual) }}.</p>
                <div v-for="m in metas" :key="m.tienda_id" class="border border-gray-100 rounded-xl p-3">
                  <!-- Nombre tienda + divisor -->
                  <div class="flex items-center justify-between mb-2">
                    <p class="text-xs font-semibold text-gray-700 truncate">{{ m.nombre }}</p>
                    <span class="text-[11px] font-semibold bg-gray-100 text-gray-500 rounded-full px-2 py-0.5">
                      ÷{{ m.divisor_asesores }} asesor{{ m.divisor_asesores !== 1 ? 'es' : '' }}
                    </span>
                  </div>

                  <!-- Meta mensual -->
                  <div class="flex items-center gap-2 mb-3">
                    <div class="flex-1">
                      <p class="text-[11px] text-gray-400 mb-0.5">Meta mensual</p>
                      <InputPesos
                        v-model="metaEdits[m.tienda_id]"
                        placeholder="0"
                        class="w-full text-xs text-right border border-gray-200 rounded-lg px-2 py-1.5 focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                      />
                    </div>
                    <div class="pt-4">
                      <button
                        @click="guardarMeta(m.tienda_id)"
                        :disabled="guardandoMeta === m.tienda_id"
                        class="text-xs font-semibold text-green-700 bg-green-50 border border-green-200 rounded-lg px-2.5 py-1.5 hover:bg-green-100 disabled:opacity-50"
                      >{{ guardandoMeta === m.tienda_id ? '…' : 'OK' }}</button>
                    </div>
                  </div>

                  <!-- ── Si aquí la bonificación es del equipo o de cada quien ──────────
                       Lo dice la tienda, no su meta: son dos cosas distintas y antes
                       una se deducía de la otra. -->
                  <label
                    class="flex items-start gap-2.5 mb-3 p-2.5 rounded-lg cursor-pointer transition-colors"
                    :class="m.comisiones_compartidas ? 'bg-gray-50 ring-1 ring-indigo-200' : 'bg-gray-50'"
                  >
                    <input
                      type="checkbox"
                      :checked="m.comisiones_compartidas"
                      :disabled="guardandoCompartidas === m.tienda_id"
                      @change="cambiarCompartidas(m, $event.target.checked)"
                      class="mt-0.5 w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-40"
                    />
                    <span class="min-w-0">
                      <span class="block text-xs font-semibold text-gray-700">
                        Bonificaciones compartidas
                        <span v-if="guardandoCompartidas === m.tienda_id" class="text-gray-400 font-normal">· guardando…</span>
                      </span>
                      <span class="block text-[11px] text-gray-500 leading-snug">
                        <template v-if="m.comisiones_compartidas">
                          La bonificación es del equipo: la bonificación de la tienda ({{ num(reglasDe(m).pct_pool) }}%) se parte entre todos, las restauraciones también,
                          y quien no vendió cobra su parte igual.
                        </template>
                        <template v-else>
                          Cada uno cobra el {{ num(reglasDe(m).pct_individual) }}% de lo suyo y las restauraciones enteras. No se reparte nada.
                        </template>
                      </span>
                    </span>
                  </label>

                  <!-- ── Cada cuánto se liquida el pool: guardado en la tienda ────────
                       Antes salía del nombre de la tienda escrito en el código. -->
                  <div class="flex items-center gap-2 mb-3">
                    <p class="text-[11px] font-semibold text-gray-700 shrink-0">Se liquida</p>
                    <select
                      :value="m.periodicidad || 'mensual'"
                      :disabled="guardandoPeriodicidad === m.tienda_id || !auth.pagaComisiones"
                      @change="cambiarPeriodicidad(m, $event.target.value)"
                      class="text-xs border border-gray-200 rounded-lg px-2 py-1 bg-white focus:ring-2 focus:ring-indigo-400 disabled:opacity-50"
                    >
                      <option value="mensual">Cada mes ({{ cuandoSePaga(reglasDe(m)) }})</option>
                      <option value="trimestral">Cada trimestre (el {{ reglasDe(m).dia_pago }} después del cierre)</option>
                    </select>
                  </div>
                  <p v-if="m.periodicidad_por_regla" class="-mt-2 mb-3 text-[11px] text-amber-700 leading-snug">
                    En {{ nombreMes(mesActual) }} manda la regla «Cada cuánto se liquida» de
                    <button type="button" @click="router.push({ name: 'comisiones-reglas' })" class="underline font-semibold">Reglas</button>:
                    cambiar esto solo vale para los meses sin regla.
                  </p>

                  <!-- Asesores asignados -->
                  <div>
                    <p class="text-[11px] text-gray-400 mb-1.5 font-medium uppercase tracking-wide">Equipo bonificaciones</p>
                    <div v-if="m.asesores && m.asesores.length > 0" class="flex flex-wrap gap-1.5 mb-2">
                      <span
                        v-for="a in m.asesores"
                        :key="a.id"
                        class="inline-flex items-center gap-1 text-[11px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-100 rounded-full pl-2.5 pr-1 py-0.5"
                      >
                        {{ a.nombre }}
                        <button
                          @click="quitarAsesor(a.id)"
                          :disabled="removiendoAsesor === a.id"
                          class="w-3.5 h-3.5 flex items-center justify-center rounded-full hover:bg-indigo-200 transition-colors disabled:opacity-40"
                        >
                          <XMarkIcon class="w-2.5 h-2.5" />
                        </button>
                      </span>
                    </div>
                    <p v-else class="text-[11px] text-gray-400 italic mb-2">Sin equipo asignado — divisor manual activo</p>

                    <!-- Agregar asesor -->
                    <div class="flex items-center gap-2">
                      <select
                        v-model="agregandoAsesor[m.tienda_id]"
                        class="flex-1 text-xs border border-gray-200 rounded-lg px-2 py-1.5 focus:ring-2 focus:ring-indigo-400 focus:border-transparent bg-white"
                      >
                        <option :value="null">+ Agregar asesor…</option>
                        <option
                          v-for="v in vendedoresDisponibles(m.tienda_id)"
                          :key="v.id"
                          :value="v.id"
                        >{{ v.nombre }} ({{ v.tienda }})</option>
                      </select>
                      <button
                        @click="agregarAsesor(m.tienda_id)"
                        :disabled="!agregandoAsesor[m.tienda_id] || guardandoAsesor === m.tienda_id"
                        class="flex items-center gap-0.5 text-xs font-semibold text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-lg px-2.5 py-1.5 hover:bg-indigo-100 disabled:opacity-40 disabled:cursor-not-allowed"
                      >
                        <PlusIcon class="w-3.5 h-3.5" />
                        {{ guardandoAsesor === m.tienda_id ? '…' : 'Agregar' }}
                      </button>
                    </div>
                  </div>

                  <!-- ── Reemplazos ────────────────────────────────────────────────
                       Quien va a cubrir reparte la bonificación de la tienda por los días que estuvo, y a
                       quien cubre se le descuentan esos mismos días. -->
                  <div class="mt-3 pt-3 border-t border-gray-100">
                    <p class="text-[11px] text-gray-400 mb-1.5 font-medium uppercase tracking-wide">
                      Reemplazos del mes
                    </p>

                    <div v-if="reemplazosDe(m.tienda_id).length" class="space-y-1.5 mb-2">
                      <div
                        v-for="r in reemplazosDe(m.tienda_id)"
                        :key="r.id"
                        class="border border-amber-200 border-l-4 border-l-amber-400 rounded-lg px-2.5 py-1.5"
                      >
                        <div v-if="editandoReemplazo !== r.id" class="flex items-center gap-2 text-[11px]">
                          <span class="flex-1 min-w-0 text-amber-800">
                            <span class="font-semibold">{{ r.usuario_nombre }}</span>
                            <template v-if="r.tipo === 'traslado'">se trasladó aquí</template>
                            <template v-else>cubre a <span class="font-semibold">{{ r.reemplaza_a }}</span></template>
                            <span class="text-amber-600">
                              · {{ fechaCorta(r.desde) }}{{ r.hasta ? ' a ' + fechaCorta(r.hasta) : ' (sin fecha de regreso)' }}
                            </span>
                          </span>
                          <button
                            @click="empezarEdicionReemplazo(r)"
                            title="Cambiar fechas"
                            class="w-4 h-4 flex items-center justify-center rounded-full text-amber-600 hover:bg-amber-200"
                          >
                            <PencilIcon class="w-3 h-3" />
                          </button>
                          <button
                            @click="quitarReemplazo(r.id)"
                            title="Quitar reemplazo"
                            class="w-4 h-4 flex items-center justify-center rounded-full text-amber-600 hover:bg-amber-200"
                          >
                            <XMarkIcon class="w-3 h-3" />
                          </button>
                        </div>

                        <!-- Cambiar las fechas: la de vuelta casi nunca es la que se
                             anotó al principio —llega antes, o se corre—. -->
                        <div v-else class="space-y-1.5">
                          <p class="text-[11px] text-amber-800">
                            <span class="font-semibold">{{ r.usuario_nombre }}</span>
                            <template v-if="r.tipo === 'traslado'"> se trasladó aquí</template>
                            <template v-else> cubre a <span class="font-semibold">{{ r.reemplaza_a }}</span></template>
                          </p>
                          <div class="grid grid-cols-2 gap-1.5">
                            <div class="min-w-0">
                              <p class="text-[11px] text-amber-600 mb-0.5">Desde</p>
                              <input type="date" v-model="edicionReemplazo.desde"
                                class="w-full min-w-0 text-xs border border-amber-200 rounded-lg px-2 py-1.5 bg-white" />
                            </div>
                            <div class="min-w-0">
                              <p class="text-[11px] text-amber-600 mb-0.5">Hasta <span class="text-amber-300">— opcional</span></p>
                              <input type="date" v-model="edicionReemplazo.hasta"
                                class="w-full min-w-0 text-xs border border-amber-200 rounded-lg px-2 py-1.5 bg-white" />
                            </div>
                          </div>
                          <div class="flex gap-1.5">
                            <button
                              @click="cancelarEdicionReemplazo"
                              class="flex-1 text-xs py-1.5 rounded-lg bg-white border border-gray-200 text-gray-600"
                            >Cancelar</button>
                            <button
                              @click="guardarEdicionReemplazo(r.id)"
                              :disabled="guardandoReemp === r.id"
                              class="flex-1 text-xs font-semibold py-1.5 rounded-lg bg-amber-600 text-white hover:bg-amber-700 disabled:opacity-40"
                            >{{ guardandoReemp === r.id ? '…' : 'Guardar' }}</button>
                          </div>
                        </div>
                      </div>
                    </div>

                    <!-- Cómo queda el reparto con esos días puestos -->
                    <div
                      v-if="repartoPorTienda[m.tienda_id]?.partes?.length"
                      class="flex flex-wrap gap-1.5 mb-2"
                    >
                      <span
                        v-for="p in repartoPorTienda[m.tienda_id].partes"
                        :key="p.usuario_id"
                        class="text-[11px] bg-gray-50 border border-gray-200 rounded-full px-2 py-0.5 text-gray-600"
                      >
                        {{ p.nombre }} · {{ p.dias }}d · {{ p.porcentaje }}%
                      </span>
                    </div>

                    <button
                      v-if="!abrirReemplazo[m.tienda_id]"
                      @click="empezarReemplazo(m.tienda_id)"
                      class="text-[11px] font-medium text-amber-700 hover:text-amber-900"
                    >+ Registrar un reemplazo</button>

                    <div v-else class="space-y-1.5 bg-gray-50 border border-amber-200 rounded-lg p-2">
                      <!-- Dos cosas distintas: cubrir a alguien no cambia el tamaño
                           del reparto; trasladarse sí, porque el equipo crece. -->
                      <div class="flex rounded-lg border border-gray-200 overflow-hidden">
                        <button
                          v-for="t in [{ v: 'reemplazo', t: 'Cubre a alguien' }, { v: 'traslado', t: 'Se trasladó' }]"
                          :key="t.v" type="button"
                          @click="nuevoReemplazo[m.tienda_id].tipo = t.v"
                          :class="['flex-1 py-1.5 text-[11px] font-medium transition-colors',
                            nuevoReemplazo[m.tienda_id].tipo === t.v ? 'bg-amber-600 text-white' : 'bg-white text-gray-500']"
                        >{{ t.t }}</button>
                      </div>

                      <select
                        v-model="nuevoReemplazo[m.tienda_id].usuario_id"
                        class="w-full text-xs border border-gray-200 rounded-lg px-2 py-1.5 bg-white"
                      >
                        <option :value="null">¿Quién va a la tienda?</option>
                        <option v-for="v in todosVendedores" :key="v.id" :value="v.id">
                          {{ v.nombre }} ({{ v.tienda }})
                        </option>
                      </select>

                      <select
                        v-if="nuevoReemplazo[m.tienda_id].tipo === 'reemplazo'"
                        v-model="nuevoReemplazo[m.tienda_id].reemplaza_a_id"
                        class="w-full text-xs border border-gray-200 rounded-lg px-2 py-1.5 bg-white"
                      >
                        <option :value="null">¿A quién cubre?</option>
                        <option v-for="a in (m.asesores ?? [])" :key="a.id" :value="a.vendedor_id ?? a.id">
                          {{ a.nombre }}
                        </option>
                      </select>

                      <div class="grid grid-cols-2 gap-1.5">
                        <div class="min-w-0">
                          <p class="text-[11px] text-gray-400 mb-0.5">Desde</p>
                          <input type="date" v-model="nuevoReemplazo[m.tienda_id].desde"
                            class="w-full min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1.5" />
                        </div>
                        <div class="min-w-0">
                          <p class="text-[11px] text-gray-400 mb-0.5">Hasta <span class="text-gray-300">— opcional</span></p>
                          <input type="date" v-model="nuevoReemplazo[m.tienda_id].hasta"
                            class="w-full min-w-0 text-xs border border-gray-200 rounded-lg px-2 py-1.5" />
                        </div>
                      </div>

                      <p v-if="nuevoReemplazo[m.tienda_id].tipo === 'reemplazo'" class="text-[11px] text-gray-400 leading-snug">
                        El que llega ocupa el puesto del que no está: se lleva su parte
                        por los días que lo cubre. Al resto del equipo no le cambia
                        nada. Si viene solo a ayudar, sin cubrir a nadie, no hace falta
                        registrarlo.
                      </p>
                      <p v-else class="text-[11px] text-gray-400 leading-snug">
                        Se cambió de tienda: desde ese día es uno más del equipo y el
                        bonificación de la tienda se parte entre más gente. Si además viene de otra tienda
                        con meta, allá deja de contar esos mismos días.
                      </p>

                      <div class="flex gap-1.5">
                        <button
                          @click="abrirReemplazo[m.tienda_id] = false"
                          class="flex-1 text-xs py-1.5 rounded-lg bg-white border border-gray-200 text-gray-600"
                        >Cancelar</button>
                        <button
                          @click="agregarReemplazo(m.tienda_id)"
                          :disabled="guardandoReemp === m.tienda_id"
                          class="flex-1 text-xs font-semibold py-1.5 rounded-lg bg-amber-600 text-white hover:bg-amber-700 disabled:opacity-40"
                        >{{ guardandoReemp === m.tienda_id ? '…' : 'Guardar' }}</button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Anticipos: lo que algunos se llevan cada mes por adelantado y se
                   les descuenta al pagarles la bonificación. -->
              <div v-else-if="pestanaMetas === 'anticipos'" class="space-y-3">
                <p class="text-[11px] text-gray-500 leading-snug">
                  Cada mes queda anotado lo que se lleva. Al pagarle la bonificación se le resta lo que debe hasta ese mes
                  (en Pereira, los tres meses del trimestre). Si la bonificación no alcanza, lo que falte lo sigue debiendo.
                </p>

                <!-- Activar / cambiar / apagar -->
                <div v-if="auth.pagaComisiones" class="flex flex-wrap items-end gap-2 p-2.5 rounded-lg bg-gray-50">
                  <div class="flex-1 min-w-[140px]">
                    <p class="text-[11px] text-gray-400 mb-0.5">Vendedor</p>
                    <select v-model="formAnticipo.vendedor_id" class="w-full text-xs border border-gray-200 rounded-lg px-2 py-1.5 bg-white">
                      <option :value="null">Escoge…</option>
                      <option v-for="v in todosVendedores" :key="v.id" :value="v.id">{{ v.nombre }}{{ v.tienda ? ` (${v.tienda})` : '' }}</option>
                    </select>
                  </div>
                  <div class="w-32">
                    <p class="text-[11px] text-gray-400 mb-0.5">Cada mes</p>
                    <InputPesos v-model="formAnticipo.monto" placeholder="0" class="w-full text-xs text-right border border-gray-200 rounded-lg px-2 py-1.5" />
                  </div>
                  <div>
                    <p class="text-[11px] text-gray-400 mb-0.5">Desde</p>
                    <input type="month" v-model="formAnticipo.desde_mes" :min="mesDeHoy()" class="text-xs border border-gray-200 rounded-lg px-2 py-1" />
                  </div>
                  <label class="flex items-center gap-1.5 text-xs text-gray-700 pb-1.5">
                    <input type="checkbox" v-model="formAnticipo.activo" class="w-4 h-4 rounded border-gray-300 text-indigo-600" />
                    Activo
                  </label>
                  <button
                    @click="guardarAnticipo"
                    :disabled="!formAnticipo.vendedor_id || guardandoAnticipo"
                    class="text-xs font-semibold text-white bg-indigo-600 hover:bg-indigo-700 rounded-lg px-3 py-1.5 disabled:opacity-40"
                  >{{ guardandoAnticipo ? '…' : 'Guardar' }}</button>
                </div>

                <div v-if="cargandoAnticipos" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>
                <p v-else-if="!anticipos.length" class="text-xs text-gray-400">Nadie tiene anticipo de bonificación.</p>

                <div v-for="a in anticipos" :key="a.vendedor_id" class="border border-gray-100 rounded-xl p-3">
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                      <p class="text-sm font-semibold text-gray-800">{{ a.nombre }} <span class="text-xs font-normal text-gray-400">{{ a.tienda }}</span></p>
                      <p class="text-[11px] text-gray-500">
                        <template v-if="a.activo">{{ cop(a.monto) }} cada mes desde {{ a.desde_mes }}</template>
                        <template v-else>Sin anticipo fijo</template>
                        <span v-if="a.proximo"> · desde {{ a.proximo.desde_mes }}: {{ a.proximo.activo ? cop(a.proximo.monto) : 'apagado' }}</span>
                      </p>
                    </div>
                    <div class="text-right shrink-0">
                      <p class="text-[11px] text-gray-400">Debe</p>
                      <p :class="['text-sm font-bold tabular-nums', a.debe > 0 ? 'text-red-600' : 'text-gray-400']">{{ cop(a.debe) }}</p>
                      <button
                        v-if="auth.pagaComisiones"
                        @click="editarConfigAnticipo(a)"
                        class="text-[11px] font-semibold text-indigo-600 hover:text-indigo-800"
                      >Cambiar</button>
                    </div>
                  </div>

                  <div v-if="a.movimientos?.length" class="mt-2 border-t border-gray-100 pt-2 space-y-0.5">
                    <div v-for="m in a.movimientos" :key="m.id" class="flex items-center justify-between text-[11px] tabular-nums">
                      <span class="text-gray-600">
                        {{ m.mes }} ·
                        <template v-if="m.es_abono">abono a esa bonificación <span class="text-gray-400">({{ diaDelAbono(m.created_at) }})</span></template>
                        <template v-else-if="m.es_cobro_de_mas">cobrado de más, se descuenta</template>
                        <template v-else-if="m.tipo === 'anticipo'">se llevó<span v-if="m.editado_a_mano" class="text-amber-600"> (corregido)</span></template>
                        <template v-else>descontado de su bonificación</template>
                        <span v-if="m.nota" class="text-gray-400"> — {{ m.nota }}</span>
                      </span>
                      <span class="flex items-center gap-2">
                        <span :class="m.tipo === 'anticipo' ? 'text-red-600' : 'text-green-700'">
                          {{ m.tipo === 'anticipo' ? '+' : '−' }}{{ cop(m.monto) }}
                        </span>
                        <button
                          v-if="m.es_abono && auth.pagaComisiones"
                          @click="quitarAbono(a, m)"
                          class="text-[11px] font-semibold text-red-600 hover:text-red-800"
                        >Quitar</button>
                        <button
                          v-else-if="m.tipo === 'anticipo' && !m.es_cobro_de_mas && auth.pagaComisiones"
                          @click="corregirAnticipoMes(a, m.mes, m.monto)"
                          class="text-[11px] font-semibold text-indigo-600 hover:text-indigo-800"
                        >Editar</button>
                      </span>
                    </div>
                  </div>
                  <button
                    v-if="auth.pagaComisiones"
                    @click="corregirAnticipoMes(a, null, 0)"
                    class="mt-1.5 text-[11px] font-semibold text-gray-500 hover:text-gray-700"
                  >+ Anotar un mes distinto</button>
                </div>
              </div>

              <!-- Historial: quién cambió qué (metas, equipos, reemplazos, pagos) -->
              <div v-else>
                <p class="text-[11px] text-gray-500 mb-3">Quién cambió qué en {{ nombreMes(mesActual) }}: metas, equipos, reemplazos y pagos.</p>
                <div class="border border-gray-100 rounded-xl p-3">
                  <div v-if="cargandoBitacora" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>
                  <p v-else-if="!bitacora.length" class="text-xs text-gray-400">Sin cambios registrados en {{ mesActual }}.</p>
                  <ul v-else class="space-y-1.5">
                    <li v-for="b in bitacora" :key="b.id" class="text-[11px] text-gray-600 leading-snug">
                      <span class="text-gray-400">{{ fmtFecha(b.created_at) }}</span> ·
                      <span class="font-semibold text-gray-700">{{ b.usuario || 'Sistema' }}</span> ·
                      {{ ACCIONES_BITACORA[b.accion] || b.accion }}
                      <span v-if="b.tienda"> en {{ b.tienda }}</span>
                      <span v-if="detalleBitacora(b)" class="text-gray-500"> — {{ detalleBitacora(b) }}</span>
                    </li>
                  </ul>
                </div>
              </div>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Lo que alguien se llevó en un mes (va encima de la hoja de anticipos) -->
    <Teleport to="body">
      <div v-if="anticipoMes" class="fixed inset-0 bg-black/40 z-[70] flex items-end sm:items-center justify-center" @click.self="anticipoMes = null">
        <form @submit.prevent="guardarAnticipoMes" class="bg-white w-full sm:max-w-sm rounded-t-2xl sm:rounded-2xl p-5 space-y-3">
          <h3 class="text-base font-bold text-gray-800">Anticipo de {{ anticipoMes.a.nombre }}</h3>
          <label class="block text-xs font-semibold text-gray-600">Mes
            <input v-model="anticipoMes.mes" type="month" required placeholder="AAAA-MM" :disabled="anticipoMes.mesFijo"
              class="mt-0.5 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm bg-white disabled:opacity-60" />
          </label>
          <label class="block text-xs font-semibold text-gray-600">Cuánto se llevó (0 si no tomó)
            <InputPesos v-model="anticipoMes.monto" placeholder="0" class="mt-0.5 w-full text-sm text-right border border-gray-200 rounded-lg px-3 py-2" />
          </label>
          <label class="block text-xs font-semibold text-gray-600">Motivo (opcional)
            <input v-model="anticipoMes.nota" maxlength="200" class="mt-0.5 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm" />
          </label>
          <div class="flex gap-2 pt-1">
            <button type="button" @click="anticipoMes = null" class="flex-1 py-2.5 rounded-xl border border-gray-300 text-sm text-gray-600">Cancelar</button>
            <button type="submit" :disabled="guardandoAnticipo" class="flex-1 py-2.5 rounded-xl bg-blue-600 text-white text-sm font-semibold disabled:opacity-50">Guardar</button>
          </div>
        </form>
      </div>
    </Teleport>

  </div>
</template>

<style scoped>
/* Hoja de Metas: sube desde abajo en el celular; en el PC aparece al centro. */
.hoja-metas-enter-active,
.hoja-metas-leave-active { transition: opacity .2s ease; }
.hoja-metas-enter-active .hoja-metas-panel,
.hoja-metas-leave-active .hoja-metas-panel { transition: transform .25s cubic-bezier(.32, .72, 0, 1); }
.hoja-metas-enter-from,
.hoja-metas-leave-to { opacity: 0; }
.hoja-metas-enter-from .hoja-metas-panel,
.hoja-metas-leave-to .hoja-metas-panel { transform: translateY(100%); }
@media (min-width: 640px) {
  .hoja-metas-enter-from .hoja-metas-panel,
  .hoja-metas-leave-to .hoja-metas-panel { transform: translateY(16px) scale(.98); }
}
@media (prefers-reduced-motion: reduce) {
  .hoja-metas-enter-active .hoja-metas-panel,
  .hoja-metas-leave-active .hoja-metas-panel { transition: none; }
}
</style>
