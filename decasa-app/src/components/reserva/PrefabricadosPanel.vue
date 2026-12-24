<script setup>
/**
 * Prefabricados (pestaña de Reserva): el inventario interno de piezas a medio
 * hacer. Usuario, 2026-12-11: "usa los mismos productos de inventario y de
 * reserva, solo es agregarle el stock y la función de poder pasarlo a
 * producción… el stock se agrega desde cada card de cada producto, como en
 * reserva aparecen todos".
 *
 * Salen todos los productos activos; cada tarjeta tiene su stock prefabricado
 * (por medida, opcional), Agregar / Quitar / Contar, Historial y "A
 * producción". Desde Producción también se sacan al arrancar una pieza
 * (UsarPrefabricado). No se venden ni se ven como plata.
 *
 * Lo que no está en el inventario se crea con "Nuevo", que pide lo mismo que
 * "Nuevo producto" de Inventario y crea el producto de una vez (2026-12-21).
 * Los sueltos de antes (un modelo viejo que no está en el
 * catálogo, sin producto) siguen saliendo arriba. Al pasar a Terminados o
 * a producción, el sistema les crea el producto apagado y "por completar";
 * con "Completar producto" se le pone precio y lo demás y queda a la venta.
 */
import Buscador from '@/components/common/Buscador.vue'
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import { PlusIcon, XMarkIcon, PhotoIcon, CameraIcon, ArchiveBoxIcon, CubeTransparentIcon, PencilSquareIcon, TrashIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { confirmar } from '@/composables/useConfirmar'
import EmptyState from '@/components/common/EmptyState.vue'
import ProducirModal from '@/components/produccion/ProducirModal.vue'
import CompletarProductoHoja from '@/components/reserva/CompletarProductoHoja.vue'
import ApartadosBarra from '@/components/reserva/ApartadosBarra.vue'
import EtiquetasApartado from '@/components/reserva/EtiquetasApartado.vue'
import PasarAProductoHoja from '@/components/reserva/PasarAProductoHoja.vue'
import UbicarHoja from '@/components/reserva/UbicarHoja.vue'
import SelectorApartado from '@/components/reserva/SelectorApartado.vue'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'
import api from '@/api'
import {
  getPrefabricadosPorProducto, moverStockPrefabricado, getMovimientosPrefabricadoProducto, pasarATerminados, minimoPrefabricado,
  moverPrefabricado, getMovimientosPrefabricado, asegurarProductoPrefabricado, terminarPrefabricadoSuelto,
  crearProductoPrefabricado, getDatosProductoPrefabricado, editarDatosProductoPrefabricado, eliminarProductoPrefabricado,
  editarPrefabricadoSuelto, eliminarPrefabricadoSuelto,
} from '@/api/prefabricados'
import { comprimirImagen, comprimirAlTomar } from '@/utils/comprimirImagen'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useCargarAlFinal } from '@/composables/useCargarAlFinal'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const toast = useToast()
const auth  = useAuthStore()
const primerError = (e) => e.response?.data?.message || Object.values(e.response?.data?.errors || {})[0]?.[0]

// ── Apartados (usuario, 2026-12-24) ─────────────────────────────────────
const { secciones, sin, filtro: apartado, cargar: cargarSecciones, unidadesAqui } = useSeccionesReserva()
/** Cuántas hay en lo que se está mirando (todo o un apartado). */
const aqui = (filas) => filas.reduce((s, f) => s + unidadesAqui(f.cantidad, f.secciones), 0)
const apartadoMirado = () => (typeof apartado.value === 'number' ? apartado.value : 0)
const unidadesMiradas = computed(() => apartado.value === '' ? resumen.value.unidades
  : apartado.value === 'sin' ? sin.value.prefabricados
  : secciones.value.find(s => s.id === apartado.value)?.prefabricados ?? 0)
const nombreMirado = computed(() => apartado.value === 'sin' ? 'sin apartado'
  : 'en ' + (secciones.value.find(s => s.id === apartado.value)?.nombre ?? ''))

const ubicarAbierto = ref(false)
const ubicarDe      = ref({ nombre: '', grupos: [] })
const gruposDe = (filas) => filas.filter(f => f.cantidad > 0)
  .map(f => ({ id: f.id, etiqueta: f.medida, total: f.cantidad, secciones: f.secciones ?? [] }))
function abrirUbicar(nombre, filas) {
  ubicarDe.value = { nombre, grupos: gruposDe(filas) }
  ubicarAbierto.value = true
}
function ubicado(resultado) {
  if (apartado.value !== '') return cargar()
  // En "Todos" solo cambian las etiquetas: no se pierde el sitio en la lista.
  for (const f of [...lista.value.flatMap(p => p.filas), ...sueltos.value]) {
    if (resultado[f.id]) f.secciones = resultado[f.id]
  }
  cargarSecciones()
}

// ── Lista ───────────────────────────────────────────────────────────────
const lista      = ref([])
const sueltos    = ref([])        // los que no están en el inventario

// Una sola lista de más a menos prefabricados, también en "Todos" (usuario,
// 2026-12-22: "que se acomoden por cantidad en stock en todas las categorías,
// como en Reserva e Inventario"). Antes los que no están en el inventario iban
// en un bloque aparte arriba, aunque tuvieran 0, y empujaban hacia abajo a los
// productos con más unidades. Los sueltos llegan todos en la primera página y
// los productos página por página (ya ordenados): cada suelto se mete antes del
// primer producto con menos unidades; si ninguno de los cargados tiene menos y
// faltan páginas, espera a que lleguen (si no, quedaría fuera de su sitio).
const elementos = computed(() => {
  const out = []
  // Mirando un apartado se ordena por lo que hay allí, como lo manda el servidor.
  const enSitio = (x) => unidadesAqui(x.cantidad, x.secciones)
  const pend = [...sueltos.value].sort((a, b) => enSitio(b) - enSitio(a))
  for (const p of lista.value) {
    while (pend.length && enSitio(pend[0]) > aqui(p.filas)) {
      const x = pend.shift(); out.push({ clave: 's' + x.id, suelto: x })
    }
    out.push({ clave: 'p' + p.id, producto: p })
  }
  if (!hayMas.value) for (const x of pend) out.push({ clave: 's' + x.id, suelto: x })
  return out
})
const resumen    = ref({ productos: 0, unidades: 0 })
const etapas     = ref([])
const categorias = ref([])
const pagina     = ref(1)
const hayMas     = ref(false)
const cargando   = ref(true)
const cargandoMas = ref(false)
const busqueda   = ref('')
const categoria  = ref('')
// El aviso de "bajo el mínimo" llega con ?existencia=bajo.
const existencia = ref(['con', 'sin', 'bajo', 'quieto'].includes(useRoute().query.existencia) ? useRoute().query.existencia : '')

const EXISTENCIAS = [
  { valor: '',    texto: 'Todos' },
  { valor: 'con', texto: 'Con prefabricados' },
  { valor: 'sin', texto: 'Sin prefabricados' },
  { valor: 'bajo', texto: 'Bajo el mínimo' },
  // 2026-12-14: con unidades y nada movido en 90 días (olvidados).
  { valor: 'quieto', texto: 'Sin movimiento en 90 días' },
]

let pedido = 0
async function cargar(mas = false) {
  const mio = ++pedido
  if (mas) cargandoMas.value = true
  else { cargando.value = true; pagina.value = 1; cargarSecciones() }
  try {
    const { data } = await getPrefabricadosPorProducto({
      search: busqueda.value.trim(), categoria: categoria.value, existencia: existencia.value, page: pagina.value,
      seccion: apartado.value,
    })
    if (mio !== pedido) return // respuesta vieja: se bota
    lista.value   = mas ? [...lista.value, ...data.lista.data] : data.lista.data
    if (!mas) sueltos.value = data.sueltos ?? []
    hayMas.value  = data.lista.current_page < data.lista.last_page
    resumen.value = data.resumen
    etapas.value  = data.etapas
  } catch (e) {
    if (mio === pedido) {
      toast.error(primerError(e) || 'No se pudieron cargar los prefabricados.')
      // Una página de más que falla no se vuelve a pedir sola (el marcador
      // sigue a la vista y pediría sin fin); el próximo filtro la reabre.
      if (mas) hayMas.value = false
    }
  } finally {
    if (mio === pedido) { cargando.value = false; cargandoMas.value = false }
  }
}
function verMas() {
  if (cargando.value || cargandoMas.value || !hayMas.value) return
  pagina.value++
  cargar(true)
}

// Al llegar al final se carga la siguiente página sola, como en Inventario y
// Terminados (usuario, 2026-12-18; antes era un botón "Ver más").
const finalLista = ref(null)
useCargarAlFinal(finalLista, {
  hayMas:    () => hayMas.value && !cargando.value,
  cargando:  () => cargando.value || cargandoMas.value,
  cargarMas: verMas,
})

watch([categoria, existencia, apartado], () => cargar())
onMounted(() => {
  cargar()
  api.get('/productos/categorias', { silencioso: true }).then(({ data }) => { categorias.value = data.filter(Boolean) }).catch(() => {})
})

const nombreEtapa = (clave) => etapas.value.find(e => e.clave === clave)?.nombre || clave
const filasConStock = (p) => p.filas.filter(f => f.cantidad > 0)

// ── Agregar / quitar / contar ───────────────────────────────────────────
const movAbierto   = ref(false)
const movProd      = ref(null)
const movSuelto    = ref(null)      // si es uno que no está en el inventario
const movTipo      = ref('entrada')
const movMedida    = ref('')        // '' = sin medida
const movEtapa     = ref('')
const movCant      = ref(1)
const movMotivo    = ref('')
const movSeccion   = ref(null)      // entrada: dónde quedan; salida: de dónde salen
const movMedidas   = ref([])        // las del producto en el inventario + las que ya tiene
const movGuardando = ref(false)
const movError     = ref('')

const TIPOS_MOV = [
  { valor: 'entrada', label: 'Agregar', ayuda: 'Llegaron o se hicieron piezas.' },
  { valor: 'salida',  label: 'Quitar',  ayuda: 'Se dañaron o salieron por otra razón (lo que va al taller sale solo con "A producción").' },
  { valor: 'ajuste',  label: 'Contar',  ayuda: 'Escribe cuántas hay de verdad; el sistema anota la diferencia.' },
  // 2026-12-14: si baja de ahí, llega un aviso y la tarjeta ofrece Reponer.
  { valor: 'minimo',  label: 'Mínimo',  ayuda: 'Cuántas deberían haber siempre. Si baja de ahí, avisa y ofrece Reponer. 0 = sin mínimo.' },
]
// A un suelto (no está en el inventario) no se le pone mínimo: no se puede reponer.
const tiposMov = computed(() => movSuelto.value ? TIPOS_MOV.filter(t => t.valor !== 'minimo') : TIPOS_MOV)

const normal = (m) => String(m ?? '').trim().toLowerCase().replace(',', '.').replace(/\s+|m(ts?)?\.?$/g, '')
const filaActual = computed(() => movSuelto.value
  ?? movProd.value?.filas.find(f => normal(f.medida) === normal(movMedida.value)) ?? null)
const hayAhora   = computed(() => filaActual.value?.cantidad ?? 0)
const quedan     = computed(() => {
  const c = Number(movCant.value) || 0
  return movTipo.value === 'entrada' ? hayAhora.value + c : movTipo.value === 'salida' ? hayAhora.value - c : c
})

function abrirMovSuelto(x, tipo) {
  movSuelto.value = x
  movProd.value   = { nombre: x.nombre, filas: [] }
  movTipo.value   = tipo
  movMedida.value = ''
  movCant.value   = tipo === 'ajuste' ? x.cantidad : 1
  movMotivo.value = ''
  movError.value  = ''
  movMedidas.value = []
  movAbierto.value = true
}

async function abrirMov(p, tipo) {
  movSuelto.value = null
  movProd.value  = p
  movTipo.value  = tipo
  // Con una sola medida con stock (o ninguna), esa queda escogida.
  const conStock = filasConStock(p)
  movMedida.value = (conStock.length === 1 ? conStock[0].medida : (p.filas[0]?.medida)) ?? ''
  movEtapa.value  = filaActual.value?.etapa ?? ''
  movCant.value   = tipo === 'ajuste' ? hayAhora.value : 1
  movMotivo.value = ''
  movError.value  = ''
  movMedidas.value = [...new Set(p.filas.map(f => f.medida).filter(Boolean))]
  movAbierto.value = true
  try {
    const { data } = await api.get(`/productos/${p.id}/variante-configs`, { silencioso: true })
    const delInventario = (data ?? []).flatMap(g => (g.items ?? []).map(i => i.opcion_nombre)).filter(Boolean)
    const todas = [...movMedidas.value]
    for (const m of delInventario) if (!todas.some(x => normal(x) === normal(m))) todas.push(m)
    movMedidas.value = todas
  } catch {}
}
function escogerMedida(m) {
  movMedida.value = m
  movEtapa.value  = filaActual.value?.etapa ?? movEtapa.value
  if (movTipo.value === 'ajuste') movCant.value = hayAhora.value
  if (movTipo.value === 'minimo') movCant.value = filaActual.value?.stock_minimo ?? 0
}
// Al agregar arranca en el apartado que se está mirando; al quitar, en el que
// se mira si tiene, o en el único sitio que haya.
const filaUbicada = computed(() => (filaActual.value?.secciones?.length ?? 0) > 0)
watch([movAbierto, movTipo, filaActual], () => {
  if (!movAbierto.value) return
  if (movTipo.value === 'entrada') { movSeccion.value = apartadoMirado(); return }
  const donde = filaActual.value?.secciones ?? []
  const sueltas = hayAhora.value - donde.reduce((s, d) => s + d.cantidad, 0)
  const sitios = [...donde.map(d => d.seccion_id), ...(sueltas > 0 ? [0] : [])]
  const mirado = apartado.value === 'sin' ? 0 : apartado.value
  movSeccion.value = sitios.includes(mirado) ? mirado : (sitios.length === 1 ? sitios[0] : null)
})
function cambiarTipo(t) {
  movTipo.value = t
  movCant.value = t === 'ajuste' ? hayAhora.value : t === 'minimo' ? (filaActual.value?.stock_minimo ?? 0) : 1
}

async function guardarMov() {
  const c = Number(movCant.value)
  if (!Number.isInteger(c) || c < 0 || (movTipo.value !== 'ajuste' && c === 0)) { movError.value = 'Escribe una cantidad válida.'; return }
  if (movTipo.value === 'minimo') return guardarMinimo(c)
  if (movTipo.value !== 'entrada' && !movMotivo.value.trim()) { movError.value = 'Escribe el motivo.'; return }
  if (quedan.value < 0) { movError.value = `Solo hay ${hayAhora.value}.`; return }
  if (movTipo.value === 'salida' && filaUbicada.value && movSeccion.value === null) { movError.value = 'Escoge de dónde salen.'; return }
  const seccion_id = movTipo.value === 'entrada' ? (movSeccion.value || null)
    : movTipo.value === 'salida' && filaUbicada.value ? movSeccion.value : null
  movGuardando.value = true
  movError.value = ''
  try {
    if (movSuelto.value) {
      await moverPrefabricado(movSuelto.value.id, { tipo: movTipo.value, cantidad: c, motivo: movMotivo.value.trim() || null, seccion_id })
    } else {
      await moverStockPrefabricado(movProd.value.id, {
        tipo: movTipo.value, cantidad: c, medida: movMedida.value || null,
        etapa: movEtapa.value || null, motivo: movMotivo.value.trim() || null, seccion_id,
      })
    }
    toast.success('Listo.')
    movAbierto.value = false
    cargar()
  } catch (e) {
    movError.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    movGuardando.value = false
  }
}

async function guardarMinimo(c) {
  movGuardando.value = true
  movError.value = ''
  try {
    await minimoPrefabricado(movProd.value.id, { medida: movMedida.value || null, minimo: c })
    toast.success(c ? `Mínimo: ${c}.` : 'Sin mínimo.')
    movAbierto.value = false
    cargar()
  } catch (e) {
    movError.value = primerError(e) || 'No se pudo guardar.'
  } finally {
    movGuardando.value = false
  }
}

// "Quieto": con unidades y sin movimiento en 90 días.
const quietaDesde = (f) => f.ultimo_movimiento
  ? 'sin mover desde ' + new Date(f.ultimo_movimiento.replace(' ', 'T') + (f.ultimo_movimiento.includes('Z') ? '' : 'Z'))
      .toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'America/Bogota' })
  : 'sin movimientos'

// ── Reponer (2026-12-14) ──
// Abre Producir con lo que falta para llegar al mínimo, los pasos de Gestión →
// Taller hasta el paso donde se guarda la pieza, y la fila a la que vuelve.
const filasVisibles = (p) => p.filas.filter(f => f.cantidad > 0 || f.stock_minimo > 0)
function reponer(p, f) {
  producirInicial.value = {
    productos: [{ id: p.id, nombre: p.nombre, categoria: p.categoria }],
    cantidad: Math.max(1, f.stock_minimo - f.cantidad),
    hastaEtapa: f.etapa || null,
    paraPrefabricadoId: f.id,
    medidaTexto: f.medida || null,
  }
  producirAbierto.value = true
}

// ── Historial ───────────────────────────────────────────────────────────
const histAbierto  = ref(false)
const histProd     = ref(null)
const histMovs     = ref([])
const histCargando = ref(false)
const ETIQUETA_MOV = {
  entrada:    { label: 'Agregado',     cls: 'bg-green-100 text-green-700' },
  taller:     { label: 'Del taller',   cls: 'bg-blue-100 text-blue-700' },
  salida:     { label: 'Quitado',      cls: 'bg-red-100 text-red-700' },
  ajuste:     { label: 'Conteo',       cls: 'bg-amber-100 text-amber-700' },
  produccion: { label: 'A producción', cls: 'bg-purple-100 text-purple-700' },
  devuelto:   { label: 'Volvió',       cls: 'bg-blue-100 text-blue-700' },
  terminado:  { label: 'A Terminados', cls: 'bg-green-100 text-green-700' },
  pasado:     { label: 'Otro producto', cls: 'bg-purple-100 text-purple-700' },
}
const fechaCorta = (iso) => iso
  ? new Date(iso).toLocaleString('es-CO', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'America/Bogota' })
  : ''

async function abrirHistorial(p, suelto = false) {
  histProd.value = p
  histMovs.value = []
  histAbierto.value = true
  histCargando.value = true
  try {
    const { data } = suelto ? await getMovimientosPrefabricado(p.id) : await getMovimientosPrefabricadoProducto(p.id)
    histMovs.value = data
  } catch (e) {
    toast.error(primerError(e) || 'No se pudo cargar el historial.')
  } finally {
    histCargando.value = false
  }
}

// ── Pasar directo a Terminados ──────────────────────────────────────────
// Atajo (usuario, 2026-12-12): si se les pasó mandarlo a producción y ya está
// terminado, sale de aquí y entra al stock de Terminados de la Reserva. Mueve
// inventario vendible: supervisor o quien maneja la Reserva.
const puedeTerminar = computed(() => auth.isSupervisor || auth.puedeReserva)
const termAbierto   = ref(false)
const termProd      = ref(null)
const termFilaId    = ref(null)
const termCant      = ref(1)
const termNota      = ref('')
const termGuardando = ref(false)
const termError     = ref('')
const termSuelto    = ref(false)
const termFila = computed(() => termProd.value?.filas.find(f => f.id === termFilaId.value) ?? null)

function abrirTerminarSuelto(x) {
  abrirTerminar({ id: x.id, nombre: x.nombre, filas: [{ id: x.id, medida: x.medida, cantidad: x.cantidad }] })
  termSuelto.value = true
}

function abrirTerminar(p) {
  termSuelto.value = false
  termProd.value   = p
  termFilaId.value = filasConStock(p)[0]?.id ?? null
  termCant.value   = 1
  termNota.value   = ''
  termError.value  = ''
  termAbierto.value = true
}

async function guardarTerminar() {
  const c = Number(termCant.value)
  if (!termFila.value) { termError.value = 'Escoge la medida.'; return }
  if (!Number.isInteger(c) || c < 1) { termError.value = 'Escribe una cantidad válida.'; return }
  if (c > termFila.value.cantidad) { termError.value = `Solo hay ${termFila.value.cantidad}.`; return }
  termGuardando.value = true
  termError.value = ''
  try {
    if (termSuelto.value) {
      await terminarPrefabricadoSuelto(termProd.value.id, { cantidad: c, motivo: termNota.value.trim() || null })
      toast.success(`${c} pasaron a Terminados. Falta completar el producto (precio y datos) para venderlo.`)
    } else {
      await pasarATerminados(termProd.value.id, { cantidad: c, medida: termFila.value.medida || null, motivo: termNota.value.trim() || null })
      toast.success(`${c} pasaron a Terminados de la Reserva.`)
    }
    termAbierto.value = false
    cargar()
  } catch (e) {
    termError.value = primerError(e) || 'No se pudo pasar.'
  } finally {
    termGuardando.value = false
  }
}

// ── A producción ────────────────────────────────────────────────────────
// Abre "Producir" con el producto escogido y, si tiene una sola medida con
// stock, ese prefabricado ya marcado (con varias, la persona escoge).
const puedeMandar     = computed(() => auth.isSupervisor || auth.gestionaProduccion)
const producirAbierto = ref(false)
const producirInicial = ref(null)
function mandarAProduccion(p) {
  const conStock = filasConStock(p)
  producirInicial.value = {
    productos: [{ id: p.id, nombre: p.nombre, categoria: p.categoria }],
    prefabricadoId: conStock.length === 1 ? conStock[0].id : null,
    cantidad: 1,
  }
  producirAbierto.value = true
}

// Uno que no está en el inventario: el taller necesita un producto, así que
// se le crea (apagado, por completar) y se abre Producir con él.
const preparando = ref(null)
async function mandarSueltoAProduccion(x) {
  preparando.value = x.id
  try {
    const { data } = await asegurarProductoPrefabricado(x.id)
    mandarAProduccion({ ...data.producto, filas: [{ id: x.id, cantidad: x.cantidad }] })
    cargar()
  } catch (e) {
    toast.error(primerError(e) || 'No se pudo preparar.')
  } finally {
    preparando.value = null
  }
}

// ── Nuevo y Editar ──────────────────────────────────────────────────────
// "Nuevo" pide los datos de "Nuevo producto" de Inventario (usuario,
// 2026-12-21: "no me aparece para poner la categoría y todo eso") y crea el
// producto de una vez, con su stock prefabricado. Sin precio ni tiendas (mismo
// día: "son cosas que aún no están listas… está en la fábrica"): queda por
// completar y el precio se pone con "Completar producto" cuando haya algo
// terminado para vender. "Editar" (la misma hoja, sin lo del prefabricado)
// cambia después nombre, categoría, foto y lo demás, como Gestionar de
// Inventario.
const TAPIZADAS = /sofa|sofá|silla|modular|butaco|poltrona/i
const nuevoAbierto   = ref(false)
const nuevoEditando  = ref(null)      // el producto que se edita; null = crear
const nuevo          = ref({})
const nuevoFoto      = ref(null)
const nuevoVista     = ref('')
const nuevoGuardando = ref(false)
const nuevoCargando  = ref(false)
const nuevoError     = ref('')
const nuevoCatNueva  = ref(false)
function abrirNuevo() {
  const nombre = busqueda.value.trim()
  nuevoEditando.value = null
  nuevo.value = {
    nombre, categoria: categoria.value || '', medidas: '', material: '', descripcion: '',
    personalizable: false, es_tapizado: TAPIZADAS.test(nombre) || TAPIZADAS.test(categoria.value || ''),
    medida: '', etapa: '', cantidad: 1,
    seccion: apartadoMirado(),   // si se está mirando un apartado, quedan ahí
  }
  nuevoCatNueva.value = false
  nuevoFoto.value = null
  nuevoVista.value = ''
  nuevoError.value = ''
  nuevoAbierto.value = true
}
// Lo que no se vende todavía: "Editar productos de Prefabricados". Uno que ya
// está a la venta cambia lo que Elena le dice al cliente: solo supervisor o
// quien edita los de Inventario (el servidor lo vuelve a revisar).
const puedeEditar = (p) => p.por_completar ? auth.puedeEditarPrefabricados : puedeCompletar.value
async function abrirEditar(p) {
  nuevoEditando.value = p
  nuevo.value = {
    nombre: p.nombre ?? '', categoria: p.categoria ?? '', medidas: '', material: '', descripcion: '',
    personalizable: false, es_tapizado: false,
  }
  nuevoCatNueva.value = false
  nuevoFoto.value = null
  nuevoVista.value = p.foto_url ? cloudinaryOpt(p.foto_url, 200) : ''
  nuevoError.value = ''
  nuevoAbierto.value = true
  nuevoCargando.value = true
  try {
    const { data } = await getDatosProductoPrefabricado(p.id)
    if (nuevoEditando.value?.id !== p.id) return
    nuevo.value = {
      nombre: data.nombre ?? '', categoria: data.categoria ?? '', medidas: data.medidas ?? '',
      material: data.material ?? '', descripcion: data.descripcion ?? '',
      personalizable: !!data.personalizable, es_tapizado: !!data.es_tapizado,
    }
    if (nuevo.value.categoria && categorias.value.length && !categorias.value.includes(nuevo.value.categoria)) nuevoCatNueva.value = true
  } catch (e) {
    nuevoError.value = primerError(e) || 'No se pudieron cargar los datos del producto.'
  } finally {
    nuevoCargando.value = false
  }
}
// Un suelto de antes (sin producto) también se edita: al guardar se le crea
// su producto por completar con estos datos (usuario, 2026-12-21: "no me
// aparece el de gestionar").
function abrirEditarSuelto(x) {
  nuevoEditando.value = { ...x, suelto: true, por_completar: true, filas: [{ cantidad: x.cantidad }] }
  nuevo.value = {
    nombre: x.nombre ?? '', categoria: '', medidas: x.medida ?? '', material: '', descripcion: x.notas ?? '',
    personalizable: false, es_tapizado: TAPIZADAS.test(x.nombre ?? ''),
  }
  nuevoCatNueva.value = false
  nuevoFoto.value = null
  nuevoVista.value = x.foto_url ? cloudinaryOpt(x.foto_url, 200) : ''
  nuevoError.value = ''
  nuevoCargando.value = false
  nuevoAbierto.value = true
}
function escogerCategoriaNuevo(e) {
  const v = e.target.value
  if (v === '__nueva__') { nuevoCatNueva.value = true; nuevo.value.categoria = '' }
  else {
    nuevoCatNueva.value = false
    nuevo.value.categoria = v
    if (TAPIZADAS.test(v)) nuevo.value.es_tapizado = true
  }
}
function alEscribirNombreNuevo() {
  if (!nuevoEditando.value && TAPIZADAS.test(nuevo.value.nombre)) nuevo.value.es_tapizado = true
}
async function escogerFotoNuevo(e) {
  const f = e.target.files?.[0]
  e.target.value = ''
  if (!f) return
  nuevoVista.value = URL.createObjectURL(f)
  // La foto de la cámara queda en una carpeta temporal que Android limpia: se
  // copia a memoria ya, no al guardar (ver comprimirAlTomar).
  nuevoFoto.value = await comprimirAlTomar(f)
}
// Eliminar lo creado aquí que todavía no se vende. Si ya se usó (órdenes,
// taller, inventario), el servidor lo archiva en vez de borrarlo.
const eliminando = ref(false)
async function eliminarEditando() {
  const p = nuevoEditando.value
  if (!p) return
  const unidades = (p.filas ?? []).reduce((s, f) => s + (Number(f.cantidad) || 0), 0)
  const texto = `¿Eliminar "${p.nombre}"?\n\n`
    + (unidades ? `También se borran sus ${unidades} prefabricado${unidades === 1 ? '' : 's'}. ` : '')
    + 'Si ya se usó en una orden o en el taller, no se borra: queda archivado y deja de salir.'
  if (!await confirmar(texto, { boton: 'Eliminar', tono: 'peligro' })) return
  eliminando.value = true
  try {
    const { data } = p.suelto ? await eliminarPrefabricadoSuelto(p.id) : await eliminarProductoPrefabricado(p.id)
    toast.success(data.message ?? 'Eliminado.')
    nuevoAbierto.value = false
    cargar()
  } catch (e) {
    nuevoError.value = primerError(e) || 'No se pudo eliminar.'
  } finally {
    eliminando.value = false
  }
}

async function guardarNuevo() {
  nuevoError.value = ''
  if (!String(nuevo.value.nombre ?? '').trim()) { nuevoError.value = 'Escribe el nombre.'; return }
  const editando = nuevoEditando.value
  const c = Number(nuevo.value.cantidad)
  if (!editando && (!Number.isInteger(c) || c < 0)) { nuevoError.value = 'Escribe una cantidad válida.'; return }
  if (nuevoCatNueva.value && !String(nuevo.value.categoria ?? '').trim()) { nuevoError.value = 'Escribe el nombre de la categoría nueva.'; return }
  nuevoGuardando.value = true
  try {
    let foto_url = null
    if (nuevoFoto.value) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(nuevoFoto.value), 'producto.jpg')
      const { data } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      foto_url = data.url
    }
    const n = nuevo.value
    const datos = {
      nombre: n.nombre.trim(),
      categoria: String(n.categoria ?? '').trim() || null,
      medidas: String(n.medidas ?? '').trim() || null,
      material: String(n.material ?? '').trim() || null,
      descripcion: String(n.descripcion ?? '').trim() || null,
      personalizable: !!n.personalizable,
      es_tapizado: !!n.es_tapizado,
      ...(foto_url ? { foto_url } : {}),
    }
    if (editando) {
      if (editando.suelto) await editarPrefabricadoSuelto(editando.id, datos)
      else await editarDatosProductoPrefabricado(editando.id, datos)
      toast.success('Cambios guardados.')
    } else {
      const { data } = await crearProductoPrefabricado({
        ...datos,
        medida: String(n.medida ?? '').trim() || null,
        etapa: n.etapa || null,
        cantidad_inicial: c,
        seccion_id: n.seccion || null,
      })
      toast.success(`"${data.nombre}" creado. Cuando esté listo para vender se le pone el precio.`)
    }
    nuevoAbierto.value = false
    cargar()
    // Una categoría nueva tiene que salir en las pastillas.
    if (datos.categoria && !categorias.value.includes(datos.categoria)) {
      api.get('/productos/categorias', { silencioso: true }).then(({ data }) => { categorias.value = data.filter(Boolean) }).catch(() => {})
    }
  } catch (e) {
    nuevoError.value = primerError(e) || (editando ? 'No se pudo guardar.' : 'No se pudo crear.')
  } finally {
    nuevoGuardando.value = false
  }
}

// ── Era otro producto ───────────────────────────────────────────────────
// Solo en los creados aquí (por completar o sueltos): uno a la venta es de verdad.
const pasarAbierto = ref(false)
const pasarOrigen  = ref(null)
function abrirPasar(p) { pasarOrigen.value = p; pasarAbierto.value = true }
const abrirPasarSuelto = (x) => abrirPasar({ ...x, suelto: true, filas: [x] })

// ── Completar producto (lo creó el sistema y le falta precio) ───────────
const puedeCompletar   = computed(() => auth.isSupervisor || auth.puedeEditarCatalogo || (auth.puedeReserva && auth.puedeEditarReserva))
const completarAbierto = ref(false)
const completarProd    = ref(null)
function abrirCompletar(p) { completarProd.value = p; completarAbierto.value = true }
</script>

<template>
  <div class="space-y-3">
    <div class="flex items-start gap-2 rounded-xl bg-purple-50 px-3 py-2 text-xs text-purple-700">
      <CubeTransparentIcon class="w-4 h-4 flex-shrink-0 mt-0.5" />
      <p>Piezas a medio hacer de los productos del inventario (esqueletos, asientos sin tapizar…). No se venden: se cuentan y se mandan a producción.</p>
    </div>

    <ApartadosBarra tipo="prefabricados" />

    <!-- Resumen -->
    <div class="bg-white rounded-xl shadow-sm p-3 flex items-center gap-3">
      <div class="flex-1 min-w-0">
        <p class="text-2xl font-bold text-gray-800 leading-none">{{ unidadesMiradas }}</p>
        <p v-if="apartado !== ''" class="text-xs text-gray-500 mt-1 line-clamp-2">prefabricado{{ unidadesMiradas === 1 ? '' : 's' }} {{ nombreMirado }}</p>
        <p v-else class="text-xs text-gray-500 mt-1">prefabricados en {{ resumen.productos }} producto{{ resumen.productos === 1 ? '' : 's' }}</p>
      </div>
      <button v-if="auth.puedeEditarPrefabricados" type="button" @click="abrirNuevo"
        class="flex-shrink-0 flex items-center gap-1 bg-purple-600 text-white rounded-lg px-3 py-2 text-xs font-semibold hover:bg-purple-700">
        <PlusIcon class="w-4 h-4" /> Nuevo
      </button>
    </div>
    <p v-if="auth.puedeEditarPrefabricados" class="text-xs text-gray-400 -mt-1 px-1">"Nuevo" es para lo que no está en el inventario (un modelo viejo que no está en el catálogo). Lo que sí está se carga en su tarjeta.</p>

    <!-- Buscador -->
    <Buscador
      v-model="busqueda"
      placeholder="Buscar por nombre o categoría..."
      fuente="prefabricados" :sin-resultados="!cargando && !elementos.length" @buscar="if (busqueda.trim()) apartado = ''; cargar()"
    />

    <!-- Categorías -->
    <FilaDesliza v-if="categorias.length" class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide">
      <button type="button" @click="categoria = ''"
        :class="['shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoria === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400']">
        Todas
      </button>
      <button v-for="c in categorias" :key="c" type="button" @click="categoria = c"
        :class="['shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoria === c ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400']">
        {{ c }}
      </button>
    </FilaDesliza>

    <!-- Con / sin -->
    <FilaDesliza class="flex gap-1.5 overflow-x-auto scrollbar-hide">
      <button v-for="e in EXISTENCIAS" :key="e.valor" type="button" @click="existencia = e.valor"
        :class="['shrink-0 rounded-full border px-2.5 py-1.5 text-xs font-semibold transition-colors',
          existencia === e.valor ? 'border-purple-500 text-purple-600 bg-white' : 'border-gray-200 text-gray-500 bg-white hover:border-gray-300']">
        {{ e.texto }}
      </button>
    </FilaDesliza>


    <!-- Lista -->
    <div v-if="cargando && !elementos.length" class="flex justify-center py-12"><IconoS class="w-8 h-8 text-purple-500" /></div>
    <EmptyState v-else-if="!elementos.length"
      :message="(busqueda || categoria || existencia) ? 'Ningún producto coincide con el filtro.' : apartado === 'sin' ? 'Todo está ubicado en algún apartado.' : apartado !== '' ? 'Aquí todavía no hay prefabricados. En &quot;Sin apartado&quot;, toca &quot;Ubicar&quot; en cada uno.' : 'No hay productos en el inventario.'" />
    <ul v-else class="rejilla" :class="{ 'opacity-60': cargando }">
      <template v-for="e in elementos" :key="e.clave">
      <li v-if="e.suelto" :key="'s' + e.suelto.id" class="bg-white rounded-xl shadow-sm p-4 space-y-3 border-l-4 border-purple-300">
        <div class="flex items-start gap-3">
          <div class="flex-shrink-0 w-12 h-12 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center">
            <img v-if="e.suelto.foto_url" :src="cloudinaryOpt(e.suelto.foto_url, 160)" :alt="e.suelto.nombre" class="w-full h-full object-cover" />
            <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
          </div>
          <div class="flex-1 min-w-0">
            <p class="font-medium text-sm text-gray-800 line-clamp-2">{{ e.suelto.nombre }}</p>
            <p class="text-xs text-gray-400">Sin producto en el inventario</p>
          </div>
          <div class="flex flex-col items-end gap-1.5 flex-shrink-0">
            <button v-if="auth.puedeEditarPrefabricados" type="button" @click="abrirEditarSuelto(e.suelto)" class="text-purple-600 text-xs font-semibold flex items-center gap-1">
              <PencilSquareIcon class="w-4 h-4" /> Editar
            </button>
            <button type="button" @click="abrirHistorial(e.suelto, true)" class="text-gray-500 text-xs font-medium flex items-center gap-1">
              <ArchiveBoxIcon class="w-4 h-4" /> Historial
            </button>
          </div>
        </div>
        <div class="flex items-center gap-3 rounded-lg bg-gray-50 px-3 py-2">
          <div class="text-center flex-shrink-0">
            <p :class="['text-lg font-bold leading-none', e.suelto.cantidad > 0 ? 'text-purple-700' : 'text-gray-300']">{{ e.suelto.cantidad }}</p>
            <p class="text-xs text-gray-400 mt-0.5">Prefabricados</p>
          </div>
          <div class="flex flex-wrap gap-1 min-w-0">
            <span v-if="e.suelto.medida" class="rounded-full bg-white border border-gray-200 text-xs font-semibold text-gray-600 px-2 py-0.5">{{ e.suelto.medida }}</span>
            <span v-if="e.suelto.etapa" class="rounded-full bg-white border border-gray-200 text-xs font-semibold text-gray-600 px-2 py-0.5">hasta {{ nombreEtapa(e.suelto.etapa) }}</span>
          </div>
        </div>
        <EtiquetasApartado :grupos="[{ total: e.suelto.cantidad, secciones: e.suelto.secciones }]"
          @ubicar="abrirUbicar(e.suelto.nombre, [e.suelto])" />
        <div class="flex gap-2">
          <button type="button" @click="abrirMovSuelto(e.suelto, 'entrada')"
            class="flex-1 flex items-center justify-center gap-1.5 bg-green-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-green-700">
            <PlusIcon class="w-4 h-4" /> Agregar
          </button>
          <button type="button" @click="abrirMovSuelto(e.suelto, 'salida')" :disabled="!e.suelto.cantidad"
            class="flex-1 flex items-center justify-center gap-1.5 bg-red-50 text-red-600 rounded-lg py-2 text-sm font-semibold hover:bg-red-100 disabled:opacity-40">
            <XMarkIcon class="w-4 h-4" /> Quitar
          </button>
          <button type="button" @click="abrirMovSuelto(e.suelto, 'ajuste')"
            class="flex-shrink-0 bg-gray-100 text-gray-700 rounded-lg px-3 py-2 text-sm font-semibold">
            Contar
          </button>
        </div>
        <div v-if="e.suelto.cantidad > 0 && (puedeMandar || puedeTerminar)" class="flex gap-2">
          <button v-if="puedeMandar" type="button" @click="mandarSueltoAProduccion(e.suelto)" :disabled="preparando === e.suelto.id"
            class="flex-1 bg-purple-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-purple-700 disabled:opacity-50 flex items-center justify-center gap-2">
            <IconoS v-if="preparando === e.suelto.id" class="w-4 h-4" /> Mandar a producción
          </button>
          <button v-if="puedeTerminar" type="button" @click="abrirTerminarSuelto(e.suelto)"
            class="flex-1 bg-white border border-green-600 text-green-700 rounded-lg py-2 text-sm font-semibold hover:bg-green-50">
            Pasar a terminados
          </button>
        </div>
        <button v-if="auth.puedeEditarPrefabricados" type="button" @click="abrirPasarSuelto(e.suelto)"
          class="w-full rounded-lg border border-purple-200 bg-purple-50 text-purple-700 py-2 text-sm font-semibold hover:bg-purple-100">
          ¿Ya existe? Pasarlo a otro producto
        </button>
        <p v-if="e.suelto.cantidad > 0" class="text-xs text-gray-400">Al pasar a terminados o a producción se crea su producto con este nombre; después se completa con precio y datos.</p>
      </li>
      <template v-else>
      <li v-for="p in [e.producto]" :key="p.id" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-start gap-3">
          <div class="flex-shrink-0 w-12 h-12 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center">
            <img v-if="p.foto_url" :src="cloudinaryOpt(p.foto_url, 160)" :alt="p.nombre" class="w-full h-full object-cover" />
            <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
          </div>
          <div class="flex-1 min-w-0">
            <p class="font-medium text-sm text-gray-800 truncate">{{ p.nombre }}</p>
            <p class="text-xs text-gray-400">{{ p.categoria }}</p>
            <span v-if="p.por_completar" class="inline-block mt-1 rounded-full bg-amber-100 text-amber-700 text-xs font-semibold px-2 py-0.5">Por completar · no se vende aún</span>
          </div>
          <div class="flex flex-col items-end gap-1.5 flex-shrink-0">
            <button v-if="puedeEditar(p)" type="button" @click="abrirEditar(p)" class="text-purple-600 text-xs font-semibold flex items-center gap-1">
              <PencilSquareIcon class="w-4 h-4" /> Editar
            </button>
            <button type="button" @click="abrirHistorial(p)" class="text-gray-500 text-xs font-medium flex items-center gap-1">
              <ArchiveBoxIcon class="w-4 h-4" /> Historial
            </button>
          </div>
        </div>

        <!-- Stock prefabricado -->
        <div class="flex items-center gap-3 rounded-lg bg-gray-50 px-3 py-2">
          <div class="text-center flex-shrink-0">
            <p :class="['text-lg font-bold leading-none', p.prefabricados > 0 ? 'text-purple-700' : 'text-gray-300']">{{ p.prefabricados }}</p>
            <p class="text-xs text-gray-400 mt-0.5">Prefabricados</p>
          </div>
          <div v-if="filasVisibles(p).length" class="flex flex-wrap gap-1 min-w-0">
            <span v-for="f in filasVisibles(p)" :key="f.id"
              :class="['rounded-full border text-xs font-semibold px-2 py-0.5', f.bajo_minimo ? 'bg-red-50 border-red-200 text-red-700' : 'bg-white border-gray-200 text-gray-600']">
              {{ f.medida || 'Sin medida' }} · {{ f.cantidad }}<template v-if="f.stock_minimo"> de {{ f.stock_minimo }}</template><template v-if="f.etapa"> · hasta {{ nombreEtapa(f.etapa) }}</template><template v-if="f.quieta"> · 💤 {{ quietaDesde(f) }}</template>
            </span>
          </div>
        </div>

        <EtiquetasApartado :grupos="gruposDe(p.filas)" @ubicar="abrirUbicar(p.nombre, p.filas)" />

        <!-- Bajo el mínimo: reponer lo que falta -->
        <template v-if="puedeMandar">
          <button
            v-for="f in p.filas.filter(x => x.bajo_minimo)" :key="'rep' + f.id" type="button" @click="reponer(p, f)"
            class="w-full flex items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-left"
          >
            <span class="text-xs text-red-700 min-w-0">
              <span class="font-semibold">Faltan {{ f.stock_minimo - f.cantidad }}</span>{{ f.medida ? ' de ' + f.medida : '' }} para el mínimo ({{ f.stock_minimo }})
            </span>
            <span class="shrink-0 rounded-lg bg-red-600 text-white text-xs font-semibold px-2.5 py-1">Reponer</span>
          </button>
        </template>

        <div class="flex gap-2">
          <button type="button" @click="abrirMov(p, 'entrada')"
            class="flex-1 flex items-center justify-center gap-1.5 bg-green-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-green-700">
            <PlusIcon class="w-4 h-4" /> Agregar
          </button>
          <button type="button" @click="abrirMov(p, 'salida')" :disabled="!p.prefabricados"
            class="flex-1 flex items-center justify-center gap-1.5 bg-red-50 text-red-600 rounded-lg py-2 text-sm font-semibold hover:bg-red-100 disabled:opacity-40">
            <XMarkIcon class="w-4 h-4" /> Quitar
          </button>
          <button type="button" @click="abrirMov(p, 'ajuste')"
            class="flex-shrink-0 bg-gray-100 text-gray-700 rounded-lg px-3 py-2 text-sm font-semibold">
            Contar
          </button>
        </div>
        <button v-if="p.por_completar && auth.puedeEditarPrefabricados" type="button" @click="abrirPasar(p)"
          class="w-full rounded-lg border border-purple-200 bg-purple-50 text-purple-700 py-2 text-sm font-semibold hover:bg-purple-100">
          ¿Ya existe? Pasarlo a otro producto
        </button>
        <button v-if="p.por_completar && puedeCompletar" type="button" @click="abrirCompletar(p)"
          class="w-full bg-amber-500 text-white rounded-lg py-2 text-sm font-semibold hover:bg-amber-600">
          Completar producto (precio y datos)
        </button>
        <div v-if="p.prefabricados > 0 && (puedeMandar || puedeTerminar)" class="flex gap-2">
          <button v-if="puedeMandar" type="button" @click="mandarAProduccion(p)"
            class="flex-1 bg-purple-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-purple-700">
            Mandar a producción
          </button>
          <button v-if="puedeTerminar" type="button" @click="abrirTerminar(p)"
            class="flex-1 bg-white border border-green-600 text-green-700 rounded-lg py-2 text-sm font-semibold hover:bg-green-50">
            Pasar a terminados
          </button>
        </div>
      </li>
      </template>
      </template>
    </ul>

    <!-- Marcador del final: al acercarse a la pantalla pide la página siguiente. -->
    <div v-if="lista.length" ref="finalLista" class="py-4 text-center">
      <div v-if="cargandoMas" class="flex items-center justify-center gap-2 text-sm text-gray-400"><IconoS class="w-4 h-4" />Cargando más...</div>
      <div v-else-if="!hayMas" class="text-xs text-gray-300">{{ elementos.length }} productos</div>
    </div>

    <UbicarHoja :show="ubicarAbierto" tipo="prefabricado" :nombre="ubicarDe.nombre" :grupos="ubicarDe.grupos"
      @close="ubicarAbierto = false" @guardado="ubicado" />

    <!-- Hoja: agregar / quitar / contar -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="movAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="movAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="movAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm max-h-[90vh] overflow-y-auto p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Prefabricados</h3>
                <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ movProd?.nombre }}</p>
              </div>
              <button type="button" @click="movAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="flex bg-gray-100 rounded-xl p-1">
              <button v-for="t in tiposMov" :key="t.valor" type="button" @click="cambiarTipo(t.valor)"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold', movTipo === t.valor ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                {{ t.label }}
              </button>
            </div>
            <p class="text-xs text-gray-500">{{ TIPOS_MOV.find(t => t.valor === movTipo)?.ayuda }}</p>

            <!-- Medida (opcional) -->
            <div v-if="!movSuelto">
              <p class="text-sm font-medium text-gray-700 mb-1">Medida <span class="font-normal text-gray-400">(opcional)</span></p>
              <div class="flex flex-wrap gap-1.5">
                <button type="button" @click="escogerMedida('')"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', movMedida === '' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                  Sin medida
                </button>
                <button v-for="m in movMedidas" :key="m" type="button" @click="escogerMedida(m)"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', normal(movMedida) === normal(m) ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                  {{ m }}
                </button>
              </div>
            </div>

            <!-- Hasta qué paso llega (al agregar o contar) -->
            <div v-if="!movSuelto && movTipo !== 'salida' && movTipo !== 'minimo' && etapas.length">
              <p class="text-sm font-medium text-gray-700 mb-1">Hasta qué paso del taller llega <span class="font-normal text-gray-400">(opcional)</span></p>
              <div class="flex flex-wrap gap-1.5">
                <button type="button" @click="movEtapa = ''"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', movEtapa === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                  Sin decir
                </button>
                <button v-for="e in etapas" :key="e.clave" type="button" @click="movEtapa = e.clave"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', movEtapa === e.clave ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                  {{ e.nombre }}
                </button>
              </div>
              <p class="text-xs text-gray-400 mt-1">Al mandarlo a producción, esos pasos se saltan.</p>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="pref-cant">{{ movTipo === 'ajuste' ? 'Cuántas hay' : movTipo === 'minimo' ? 'Mínimo' : 'Cantidad' }}</label>
              <input v-numero="'entero'" id="pref-cant" v-model.number="movCant" type="number" min="0"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              <p v-if="movTipo === 'minimo'" class="text-xs mt-1 text-gray-500">Hay {{ hayAhora }}</p>
              <p v-else class="text-xs mt-1" :class="quedan < 0 ? 'text-red-600' : 'text-gray-500'">Hay {{ hayAhora }} · quedan {{ quedan }}</p>
            </div>
            <SelectorApartado v-if="secciones.length && movTipo === 'entrada'" v-model="movSeccion" titulo="¿En qué apartado quedan?" />
            <SelectorApartado v-else-if="movTipo === 'salida' && filaUbicada" v-model="movSeccion" titulo="¿De dónde salen?"
              :donde="filaActual.secciones" :total="hayAhora" />
            <div v-if="movTipo !== 'minimo'">
              <label class="block text-sm font-medium text-gray-700 mb-1" for="pref-motivo">Motivo{{ movTipo === 'entrada' ? ' (opcional)' : '' }}</label>
              <input id="pref-motivo" v-model="movMotivo" type="text" maxlength="200"
                :placeholder="movTipo === 'salida' ? 'Ej: Se dañó' : movTipo === 'ajuste' ? 'Ej: Conteo del sábado' : 'Ej: Las hizo Jorge'"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>

            <p v-if="movError" class="text-xs text-red-600">{{ movError }}</p>
            <div class="flex gap-3">
              <button type="button" @click="movAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarMov" :disabled="movGuardando"
                class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="movGuardando" class="w-4 h-4" />
                {{ movGuardando ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: pasar a terminados -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="termAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="termAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="termAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm max-h-[90vh] overflow-y-auto p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Pasar a terminados</h3>
                <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ termProd?.nombre }}</p>
              </div>
              <button type="button" @click="termAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <p class="text-xs text-gray-500">
              Para cuando ya está terminado y no se mandó a producción: sale de Prefabricados y entra al stock de
              Terminados de la Reserva, listo para vender. La tela o medida se reparte allá, como cualquier entrada.
            </p>

            <fieldset v-if="filasConStock(termProd).length > 1" class="min-w-0">
              <legend class="text-sm font-medium text-gray-700 mb-1">Medida</legend>
              <div class="flex flex-wrap gap-1.5">
                <button v-for="f in filasConStock(termProd)" :key="f.id" type="button" @click="termFilaId = f.id"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', termFilaId === f.id ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300']">
                  {{ f.medida || 'Sin medida' }} · {{ f.cantidad }}
                </button>
              </div>
            </fieldset>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="term-cant">Cuántas</label>
              <input v-numero="'entero'" id="term-cant" v-model.number="termCant" type="number" min="1" :max="termFila?.cantidad"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500" />
              <p class="text-xs mt-1 text-gray-500">Hay {{ termFila?.cantidad ?? 0 }}{{ termFila?.medida ? ' de ' + termFila.medida : '' }} en Prefabricados</p>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="term-nota">Nota (opcional)</label>
              <input id="term-nota" v-model="termNota" type="text" maxlength="200" placeholder="Ej: Se tapizaron sin pasar por producción"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-500" />
            </div>

            <p v-if="termError" class="text-xs text-red-600">{{ termError }}</p>
            <div class="flex gap-3">
              <button type="button" @click="termAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarTerminar" :disabled="termGuardando"
                class="flex-1 bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="termGuardando" class="w-4 h-4" />
                {{ termGuardando ? 'Pasando…' : 'Pasar' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: historial -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="histAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="histAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="histAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[85vh] flex flex-col">
            <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-3 border-b border-gray-100">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">Historial de prefabricados</h3>
                <p class="text-xs text-gray-500 mt-0.5 line-clamp-2">{{ histProd?.nombre }}</p>
              </div>
              <button type="button" @click="histAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>
            <div class="flex-1 overflow-y-auto px-5 py-3">
              <div v-if="histCargando" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-purple-500" /></div>
              <p v-else-if="!histMovs.length" class="text-sm text-gray-500 text-center py-8">Todavía no hay movimientos.</p>
              <ul v-else class="divide-y divide-gray-100">
                <li v-for="m in histMovs" :key="m.id" class="py-2.5 flex items-start gap-3">
                  <span :class="['mt-0.5 text-xs font-semibold px-2 py-0.5 rounded-full shrink-0', (ETIQUETA_MOV[m.tipo] || ETIQUETA_MOV.ajuste).cls]">
                    {{ (ETIQUETA_MOV[m.tipo] || { label: m.tipo }).label }}
                  </span>
                  <div class="flex-1 min-w-0">
                    <p class="text-sm text-gray-800">
                      <span class="font-semibold">{{ m.cantidad > 0 ? '+' : '' }}{{ m.cantidad }}</span>
                      <span class="text-gray-500"> · quedan {{ m.saldo }}</span>
                      <span v-if="m.medida" class="text-gray-500"> · {{ m.medida }}</span>
                    </p>
                    <p v-if="m.motivo" class="text-xs text-gray-500 break-words">{{ m.motivo }}</p>
                    <p class="text-xs text-gray-400">{{ m.usuario || 'Sistema' }} · {{ fechaCorta(m.fecha) }}</p>
                  </div>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Hoja: nuevo (no está en el inventario) -->
    <Teleport to="body">
      <Transition name="fade">
        <div v-if="nuevoAbierto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="nuevoAbierto = false">
          <div class="absolute inset-0 bg-black/40" @click="nuevoAbierto = false" />
          <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto p-5 space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h3 class="text-base font-bold text-gray-800">{{ nuevoEditando ? 'Editar producto' : 'Nuevo producto' }}</h3>
                <p class="text-xs text-gray-500 mt-0.5">{{ nuevoEditando
                  ? 'Nombre, categoría, foto y lo demás. El precio se pone cuando esté listo para vender.'
                  : 'Para lo que no está en el inventario. Todavía no se vende: el precio y las tiendas se ponen cuando haya algo terminado.' }}</p>
              </div>
              <button type="button" @click="nuevoAbierto = false" class="text-gray-400" aria-label="Cerrar"><XMarkIcon class="w-6 h-6" /></button>
            </div>

            <div class="flex items-center gap-3">
              <div class="w-14 h-14 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center flex-shrink-0">
                <img v-if="nuevoVista" :src="nuevoVista" alt="" class="w-full h-full object-cover" data-sin-visor />
                <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
              </div>
              <!-- Tomarla ahí mismo con la cámara o escoger una que ya está en el
                   celular (usuario, 2026-12-21: "poder tomar la foto desde ahí"). -->
              <div class="min-w-0 space-y-1.5">
                <p class="text-xs text-gray-500">{{ nuevoVista ? 'Cambiar la foto' : 'Foto (opcional)' }}</p>
                <div class="flex flex-wrap gap-2">
                  <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-purple-600 text-white text-xs font-semibold cursor-pointer">
                    <CameraIcon class="w-4 h-4" /> Tomar foto
                    <input type="file" accept="image/*" capture="environment" class="hidden" @change="escogerFotoNuevo" />
                  </label>
                  <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-gray-300 text-gray-700 text-xs font-semibold cursor-pointer">
                    <PhotoIcon class="w-4 h-4" /> Galería
                    <input type="file" accept="image/*" class="hidden" @change="escogerFotoNuevo" />
                  </label>
                </div>
              </div>
            </div>

            <!-- Lo mismo que "Nuevo producto" de Inventario -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-nombre">Nombre <span class="text-red-500">*</span></label>
              <input id="nv-nombre" v-model="nuevo.nombre" @input="alEscribirNombreNuevo" type="text" maxlength="150" placeholder="Ej: Silla Toscana"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-cat">Categoría</label>
              <select id="nv-cat" :value="nuevoCatNueva ? '__nueva__' : nuevo.categoria" @change="escogerCategoriaNuevo"
                class="w-full rounded-lg border border-gray-300 px-2 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-purple-500">
                <option value="">Sin categoría</option>
                <option v-for="c in categorias" :key="c" :value="c">{{ c }}</option>
                <option value="__nueva__">＋ Nueva categoría…</option>
              </select>
              <input v-if="nuevoCatNueva" v-model="nuevo.categoria" type="text" maxlength="80" placeholder="Escribe la nueva categoría"
                class="mt-1.5 w-full rounded-lg border border-purple-400 px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div class="min-w-0">
                <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-medidas">Medidas</label>
                <input id="nv-medidas" v-model="nuevo.medidas" type="text" maxlength="200" placeholder="Ej: 200x90x80 cm"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>
              <div class="min-w-0">
                <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-mat">Material</label>
                <input id="nv-mat" v-model="nuevo.material" type="text" maxlength="200" placeholder="Ej: Cuero, tela…"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-desc">Descripción</label>
              <textarea id="nv-desc" v-model="nuevo.descripcion" rows="2" placeholder="Descripción del producto…"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500 resize-none" />
            </div>

            <div class="space-y-2">
              <label class="flex items-start gap-2 cursor-pointer select-none">
                <input v-model="nuevo.personalizable" type="checkbox" class="mt-0.5 rounded w-4 h-4" />
                <span class="text-sm text-gray-700">Producto personalizable <span class="text-gray-400">(permite specs al vender)</span></span>
              </label>
              <label class="flex items-start gap-2 cursor-pointer select-none">
                <input v-model="nuevo.es_tapizado" type="checkbox" class="mt-0.5 rounded w-4 h-4" />
                <span class="text-sm text-gray-700">Lleva tapizado <span class="text-gray-400">(activa tela/color en inventario y surtir)</span></span>
              </label>
            </div>

            <template v-if="!nuevoEditando">
            <div class="border-t border-gray-100" />
            <p class="text-sm font-semibold text-gray-800">Prefabricados que hay hoy</p>

            <div class="grid grid-cols-2 gap-3">
              <div class="min-w-0">
                <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-med">En qué medida <span class="font-normal text-gray-400">(opc.)</span></label>
                <input id="nv-med" v-model="nuevo.medida" type="text" maxlength="50" placeholder="Ej: 1.40"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>
              <div class="min-w-0">
                <label class="block text-sm font-medium text-gray-700 mb-1" for="nv-cant">Cuántas hay</label>
                <input v-numero="'entero'" id="nv-cant" v-model.number="nuevo.cantidad" type="number" min="0"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
              </div>
            </div>
            <SelectorApartado v-if="secciones.length" v-model="nuevo.seccion" titulo="¿En qué apartado quedan?" />
            <div v-if="etapas.length">
              <p class="text-sm font-medium text-gray-700 mb-1">Hasta qué paso del taller llega <span class="font-normal text-gray-400">(opcional)</span></p>
              <div class="flex flex-wrap gap-1.5">
                <button type="button" @click="nuevo.etapa = ''"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', nuevo.etapa === '' ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                  Sin decir
                </button>
                <button v-for="e in etapas" :key="e.clave" type="button" @click="nuevo.etapa = e.clave"
                  :class="['px-3 py-1 rounded-full text-xs font-semibold border', nuevo.etapa === e.clave ? 'bg-purple-600 text-white border-purple-600' : 'bg-white text-gray-600 border-gray-300']">
                  {{ e.nombre }}
                </button>
              </div>
            </div>
            </template>

            <p v-if="nuevoError" class="text-xs text-red-600">{{ nuevoError }}</p>
            <!-- Eliminar: solo lo creado aquí que todavía no se vende (2026-12-21) -->
            <button v-if="nuevoEditando?.por_completar" type="button" @click="eliminarEditando" :disabled="nuevoGuardando || eliminando"
              class="w-full flex items-center justify-center gap-1.5 rounded-lg border border-red-200 text-red-600 py-2 text-sm font-semibold hover:bg-red-50 disabled:opacity-50">
              <IconoS v-if="eliminando" class="w-4 h-4" /><TrashIcon v-else class="w-4 h-4" />
              {{ eliminando ? 'Eliminando…' : 'Eliminar producto' }}
            </button>
            <div class="flex gap-3">
              <button type="button" @click="nuevoAbierto = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
              <button type="button" @click="guardarNuevo" :disabled="nuevoGuardando"
                class="flex-1 bg-purple-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-purple-700 disabled:opacity-50 flex items-center justify-center gap-2">
                <IconoS v-if="nuevoGuardando" class="w-4 h-4" />
                {{ nuevoGuardando ? 'Guardando…' : (nuevoEditando ? 'Guardar' : 'Crear') }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <PasarAProductoHoja :show="pasarAbierto" :origen="pasarOrigen" :nombre-etapa="nombreEtapa"
      @close="pasarAbierto = false" @pasado="cargar()" />
    <CompletarProductoHoja :show="completarAbierto" :producto="completarProd" @close="completarAbierto = false" @completado="cargar()" />

    <!-- Mandar a producción: "Producir" con el producto y el prefabricado ya puestos -->
    <ProducirModal :show="producirAbierto" :inicial="producirInicial" @close="producirAbierto = false" @creada="cargar()" />
  </div>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
