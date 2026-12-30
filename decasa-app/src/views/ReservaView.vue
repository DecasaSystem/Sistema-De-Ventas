<script setup>
import Buscador from '@/components/common/Buscador.vue'
import AvisoFiltrosBusqueda from '@/components/common/AvisoFiltrosBusqueda.vue'
import { useBusquedaAmpliada } from '@/composables/useBusquedaAmpliada'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, onMounted, nextTick, watch } from 'vue'
import {
  MagnifyingGlassIcon, PlusIcon, ArchiveBoxIcon,
  PhotoIcon, XMarkIcon, ArrowsUpDownIcon, ChevronDownIcon, CheckIcon, PencilSquareIcon,
} from '@heroicons/vue/24/outline'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useCargarAlFinal } from '@/composables/useCargarAlFinal'
import { getReservaInventario, addReservaStock, addReservaVarianteStock, removeReservaStock, getReservaMovimientos, getReservaInfo, getReservaResumen } from '@/api/reserva'
import { getVariantes, getDetalleTarjetas, crearVariante, getReservas } from '@/api/inventario'
import FilasApartado from '@/components/inventario/FilasApartado.vue'
import { tiposTelaDeM, coloresDeTela } from '@/data/telasCatalogo'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useVisorFoto } from '@/composables/useVisorFoto'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import EmptyState from '@/components/common/EmptyState.vue'
import EscogerTela from '@/components/common/EscogerTela.vue'
import { useTelaFotos } from '@/composables/useTelaFotos'
import api from '@/api'
import { pesos } from '@/utils/pesos'
import InputPesos from '@/components/common/InputPesos.vue'
import PrefabricadosPanel from '@/components/reserva/PrefabricadosPanel.vue'
import CompletarProductoHoja from '@/components/reserva/CompletarProductoHoja.vue'
import ApartadosBarra from '@/components/reserva/ApartadosBarra.vue'
import EtiquetasApartado from '@/components/reserva/EtiquetasApartado.vue'
import UbicarHoja from '@/components/reserva/UbicarHoja.vue'
import SelectorApartado from '@/components/reserva/SelectorApartado.vue'
import { useSeccionesReserva } from '@/composables/useSeccionesReserva'
import { useRoute, useRouter } from 'vue-router'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

const toast      = useToast()
const auth       = useAuthStore()
// Quien tiene el módulo Reserva la maneja (usuario, 2026-12-04). Antes solo el
// supervisor: a los demás les salía "solo lectura" aunque el servidor ya les
// dejaba agregar y quitar stock.
const soloLectura = computed(() => !auth.isSupervisor && !auth.puedeReserva)

// Fotos de tela (cargadas una sola vez, cacheadas y optimizadas)
const { cargarFotosTela } = useTelaFotos()
cargarFotosTela()

const fabricaId             = ref(null)
const inventario            = ref([])
const busqueda              = ref('')
const categoriaFiltro       = ref('')
const categoriasDisponibles = ref([])
const loading               = ref(true)
const ordenRes              = ref('stock_desc')
const existenciaRes         = ref('')
useFiltrosRecordados('reserva', { busqueda, categoriaFiltro, ordenRes, existenciaRes })

// ── Ordenar y filtrar por existencias (igual que Inventario) ─────────────────
// Van al servidor: la lista llega paginada y ordenar aquí solo ordenaría lo
// cargado. En la fábrica no hay "bajo mínimo".
const ORDENES_RES = [
  { valor: 'stock_desc',  corto: 'Más stock',      largo: 'Más stock primero' },
  { valor: 'stock_asc',   corto: 'Menos stock',    largo: 'Menos stock primero' },
  { valor: 'libre_desc',  corto: 'Más libre',      largo: 'Más libre (sin reservados)' },
  { valor: 'nombre_asc',  corto: 'A → Z',          largo: 'Nombre A → Z' },
  { valor: 'nombre_desc', corto: 'Z → A',          largo: 'Nombre Z → A' },
  { valor: 'precio_desc', corto: 'Mayor precio',   largo: 'Precio: mayor a menor' },
  { valor: 'precio_asc',  corto: 'Menor precio',   largo: 'Precio: menor a mayor' },
]
const EXISTENCIAS_RES = [
  { valor: '',          texto: 'Todo' },
  { valor: 'con_stock', texto: 'Con stock' },
  { valor: 'agotados',  texto: 'Agotados' },
]
const ordenAbierto = ref(false)
const ordenActual  = computed(() => ORDENES_RES.find(o => o.valor === ordenRes.value) ?? ORDENES_RES[0])

function elegirOrden(valor) {
  ordenAbierto.value = false
  if (ordenRes.value === valor) return
  ordenRes.value = valor
  cargarInventario(true)
}

function elegirExistencia(valor) {
  if (existenciaRes.value === valor) return
  existenciaRes.value = valor
  cargarInventario(true)
}

// ── Apartados (usuario, 2026-12-24): ver todo o solo una sala, y ubicar ──────
const { secciones, filtro: apartado, cargar: cargarSecciones } = useSeccionesReserva()
watch(apartado, () => { if (vista.value === 'terminados') cargarInventario(true) })

const ubicarAbierto = ref(false)
const ubicarItem    = ref(null)
const ubicarGrupos  = computed(() => ubicarItem.value
  ? [{ id: ubicarItem.value.producto_id, total: ubicarItem.value.cantidad_disponible, secciones: ubicarItem.value.secciones ?? [] }]
  : [])
function abrirUbicar(item) { ubicarItem.value = item; ubicarAbierto.value = true }
function ubicado(resultado) {
  // Mirando un apartado, el producto puede haber salido de él: se recarga.
  // En "Todos" se cambia solo su etiqueta y no se pierde el sitio en la lista.
  if (apartado.value !== '') return cargarInventario(true)
  ubicarItem.value.secciones = resultado[ubicarItem.value.producto_id] ?? []
  cargarSecciones()
}

/** En qué apartado arranca escogido: el que se está mirando. */
const apartadoMirado = () => (typeof apartado.value === 'number' ? apartado.value : 0)
const seccionEntrada = ref(0)
const seccionSalida  = ref(null)

function limpiarFiltros() {
  apartado.value      = ''
  ordenRes.value      = 'stock_desc'
  existenciaRes.value = ''
  categoriaFiltro.value = ''
  busqueda.value      = ''
  cargarInventario(true)
}

// Si con la categoría, la existencia o el apartado no está, se busca en toda la Reserva.
const filtrosPuestos = computed(() => [
  apartado.value === 'sin' ? 'Sin apartado' : apartado.value && (secciones.value.find(s => s.id === apartado.value)?.nombre ?? 'Apartado'),
  categoriaFiltro.value,
  existenciaRes.value && EXISTENCIAS_RES.find(e => e.valor === existenciaRes.value)?.texto,
].filter(Boolean))
const { ampliada, pedir } = useBusquedaAmpliada(busqueda, filtrosPuestos)

/** Quita los filtros y deja lo que se está buscando. */
function buscarEnTodo() {
  apartado.value        = ''
  categoriaFiltro.value = ''
  existenciaRes.value   = ''
  cargarInventario(true)
}

const hayFiltros = computed(() =>
  ordenRes.value !== 'stock_desc' || existenciaRes.value || categoriaFiltro.value || busqueda.value.trim() || apartado.value !== '')

const currentPage    = ref(1)
const tieneMas       = ref(false)
const loadingMore    = ref(false)
const sentinel       = ref(null)
// Cada pedido de la lista lleva su número: si cambian el filtro o la búsqueda
// mientras llega una página, la respuesta vieja se bota (antes se podía pegar
// la página 2 de la búsqueda anterior a la lista nueva).
let pedidoLista      = 0

// Modal agregar stock
const mostrarEntrada  = ref(false)
const itemEntrada     = ref(null)
const cantEntrada     = ref(1)
const motivoEntrada   = ref('')
const loadEntrada     = ref(false)
const errEntrada      = ref('')

// Modal quitar stock
const mostrarSalida   = ref(false)
const itemSalida      = ref(null)
const cantSalida      = ref(1)
const motivoSalida    = ref('')
const loadSalida      = ref(false)
const errSalida       = ref('')

// Modal historial
const mostrarHistorial  = ref(false)

// ── Quién tiene apartado cada producto (como en Inventario, usuario 2026-12-22) ──
// Las órdenes que lo esperan y los surtidos que todavía no recibe la tienda.
const mostrarApartado   = ref(false)
const apartadoDe        = ref(null)   // { producto_id, nombre, en_pantalla }
const apartadoOrdenes   = ref([])
const apartadoSurtidos  = ref([])
const apartadoActual    = ref(0)
const apartadoCargando  = ref(false)
const apartadoError     = ref(false)
// Cuánto del contador no lo sostiene ni una orden ni un surtido.
const apartadoSinDueno = computed(() => {
  const sostenido = [...apartadoOrdenes.value, ...apartadoSurtidos.value]
    .reduce((t, r) => t + (Number(r.cantidad) || 0), 0)
  return Math.max(0, apartadoActual.value - sostenido)
})

async function abrirApartado(item) {
  apartadoDe.value = { producto_id: item.producto_id, nombre: item.producto?.nombre, en_pantalla: Number(item.cantidad_reservada) || 0 }
  apartadoOrdenes.value = []
  apartadoSurtidos.value = []
  apartadoActual.value = 0
  apartadoError.value = false
  apartadoCargando.value = true
  mostrarApartado.value = true
  try {
    const { data } = await getReservas(item.producto_id, fabricaId.value)
    apartadoOrdenes.value  = data.ordenes ?? []
    apartadoSurtidos.value = data.surtidos ?? []
    apartadoActual.value   = Number(data.reservado_actual) || 0
  } catch {
    apartadoError.value = true
  } finally {
    apartadoCargando.value = false
  }
}

function irAOrdenApartada(r) {
  mostrarApartado.value = false
  router.push({ name: 'orden-detalle', params: { id: r.orden_id } })
}
const itemHistorial     = ref(null)
const movimientos       = ref([])
const loadMovimientos   = ref(false)

// Foto modal
const { abrirFoto } = useVisorFoto()

// Variantes tapizado / talla
const variantesReserva    = ref({})   // { producto_id: variante[] }
const varianteCargando    = ref({})

// Variantes personalizadas (configs)
const varianteConfigsReserva = ref({})   // { producto_id: grupos[] }
const vcConfigsCargando      = ref({})
const vcStockModal  = ref(false)
const vcStockItem   = ref(null)  // { config, grupo, productoItem }
const vcStockCant   = ref(1)
const vcStockMotivo = ref('')
const vcStockLoad   = ref(false)
const vcStockError  = ref('')
const vcStockModo   = ref('agregar')  // 'agregar' | 'quitar'
const vcStockSinAsignar = computed(() => {
  if (!vcStockItem.value) return 0
  const { grupo, productoItem } = vcStockItem.value
  const baseStock = productoItem?.cantidad_disponible ?? 0
  const totalTipo = grupo.items.reduce((s, it) => s + (it.stock_disponible ?? 0), 0)
  return Math.max(0, baseStock - totalTipo)
})

// Nueva variante (crear + agregar stock en un paso)
const mostrarNuevaVariante  = ref(false)
const nuevaVarianteProdId   = ref(null)
const nuevaVarianteCant     = ref(1)
const formVariante          = ref({ marca: '', marcaManual: '', marca_tela: '', telaManual: '', nombre_color: '', colorManual: '' })
const varianteTipoTalla     = ref(false)
const formVarianteTalla     = ref({ medida: '', precio_variante: '' })
const varianteCreandoLoad   = ref(false)
const varianteCreandoError  = ref('')

const tiposTelaOpciones = computed(() =>
  formVariante.value.marca && formVariante.value.marca !== 'Otro' ? tiposTelaDeM(formVariante.value.marca) : []
)
const coloresOpciones = computed(() =>
  formVariante.value.marca && formVariante.value.marca !== 'Otro' &&
  formVariante.value.marca_tela && formVariante.value.marca_tela !== 'Otro'
    ? coloresDeTela(formVariante.value.marca, formVariante.value.marca_tela) : []
)
const marcaFinal  = computed(() => formVariante.value.marca === 'Otro'      ? formVariante.value.marcaManual  : formVariante.value.marca)
const telaFinal   = computed(() => formVariante.value.marca_tela === 'Otro' || !tiposTelaOpciones.value.length ? formVariante.value.telaManual  : formVariante.value.marca_tela)
const colorFinal  = computed(() => formVariante.value.nombre_color === 'Otro' || !coloresOpciones.value.length ? formVariante.value.colorManual : formVariante.value.nombre_color)

function abrirNuevaVariante(productoId, esTalla = false) {
  nuevaVarianteProdId.value  = productoId
  varianteTipoTalla.value    = !!esTalla
  nuevaVarianteCant.value    = 1
  formVariante.value         = { marca: '', marcaManual: '', marca_tela: '', telaManual: '', nombre_color: '', colorManual: '' }
  formVarianteTalla.value    = { medida: '', precio_variante: '' }
  varianteCreandoError.value = ''
  mostrarNuevaVariante.value = true
}

async function guardarNuevaVariante() {
  varianteCreandoError.value = ''
  if (!nuevaVarianteCant.value || nuevaVarianteCant.value < 1) {
    varianteCreandoError.value = 'Ingresa una cantidad válida.'
    return
  }

  if (varianteTipoTalla.value) {
    if (!formVarianteTalla.value.medida.trim()) {
      varianteCreandoError.value = 'Ingresa la talla o medida.'
      return
    }
    varianteCreandoLoad.value = true
    try {
      const { data: nuevaVariante } = await crearVariante(nuevaVarianteProdId.value, {
        medida: formVarianteTalla.value.medida.trim(),
        precio_variante: formVarianteTalla.value.precio_variante || null,
      })
      await addReservaVarianteStock({ variante_id: nuevaVariante.id, cantidad: nuevaVarianteCant.value })
      toast.success('Variante de talla creada y stock agregado.')
      mostrarNuevaVariante.value = false
      const { data } = await getVariantes(nuevaVarianteProdId.value, fabricaId.value)
      variantesReserva.value[nuevaVarianteProdId.value] = data
      await cargarInventario(true)
    } catch (e) {
      varianteCreandoError.value = e.response?.data?.message ?? 'Error al crear la variante.'
    } finally {
      varianteCreandoLoad.value = false
    }
    return
  }

  if (!marcaFinal.value || !telaFinal.value || !colorFinal.value) {
    varianteCreandoError.value = 'Completa todos los campos: marca, tipo de tela y color.'
    return
  }
  varianteCreandoLoad.value = true
  try {
    const { data: nuevaVariante } = await crearVariante(nuevaVarianteProdId.value, {
      marca: marcaFinal.value, marca_tela: telaFinal.value, nombre_color: colorFinal.value,
    })
    await addReservaVarianteStock({ variante_id: nuevaVariante.id, cantidad: nuevaVarianteCant.value })
    toast.success('Variante creada y stock agregado a fábrica.')
    mostrarNuevaVariante.value = false
    const { data } = await getVariantes(nuevaVarianteProdId.value, fabricaId.value)
    variantesReserva.value[nuevaVarianteProdId.value] = data
    await cargarInventario(true)
  } catch (e) {
    varianteCreandoError.value = e.response?.data?.message ?? 'Error al crear la variante.'
  } finally {
    varianteCreandoLoad.value = false
  }
}

// Modal stock variante
const mostrarStockVariante   = ref(false)
const varianteStockItem      = ref(null)  // { variante, productoId }
const varianteStockCant      = ref(1)
const varianteStockMotivo    = ref('')
const varianteStockLoading   = ref(false)
const varianteStockError     = ref('')
const varianteStockModo      = ref('agregar')  // 'agregar' | 'quitar'

async function cargarVariantes(item) {
  const pid = item.producto_id
  if (variantesReserva.value[pid] !== undefined) return
  varianteCargando.value[pid] = true
  try {
    // silencioso: relleno de una tarjeta ya pintada, avisa por su cuenta
    const { data } = await getVariantes(pid, fabricaId.value, true)
    variantesReserva.value[pid] = data
  } finally {
    varianteCargando.value[pid] = false
  }
}

// ── Variantes en la tarjeta (igual que Inventario) ───────────────────────────
// Colapsada, solo las primeras N (las de más stock) y un "+N más": un tapizado
// puede tener decenas de telas × colores y pintarlas todas convierte la
// tarjeta en un muro de pastillas. Abierta, agrupadas por tipo de tela.
const PREVIEW_VARIANTES      = 6
const variantesCardAbiertas  = ref({})   // { producto_id: bool }

function toggleVariantesCard(pid) {
  variantesCardAbiertas.value[pid] = !variantesCardAbiertas.value[pid]
}

// Con stock primero y de más a menos; se desempata por tela y color para que
// el orden no baile entre recargas.
const _ordenVariante = (a, b) =>
  (b.stock_libre ?? 0) - (a.stock_libre ?? 0)
  || (a.marca_tela ?? '').localeCompare(b.marca_tela ?? '', 'es')
  || (a.nombre_color ?? a.medida ?? '').localeCompare(b.nombre_color ?? b.medida ?? '', 'es')

function variantesOrdenadas(item) {
  return [...(variantesReserva.value[item.producto_id] ?? [])].sort(_ordenVariante)
}

function variantesConStock(item) {
  return (variantesReserva.value[item.producto_id] ?? []).filter(v => (v.stock_libre ?? 0) > 0).length
}

/**
 * Agrupadas por tipo de tela (Chenille, Lino…), el grupo con más stock
 * primero. Las tallas no se agrupan. Con un solo tipo no se pone encabezado:
 * no distingue nada.
 */
function gruposVariante(item) {
  const lista = variantesOrdenadas(item)
  if (item.producto?.tiene_tallas) return [{ nombre: '', items: lista }]
  const mapa = new Map()
  for (const v of lista) {
    const clave = v.marca_tela || v.marca || 'Otras'
    if (!mapa.has(clave)) mapa.set(clave, [])
    mapa.get(clave).push(v)
  }
  const grupos = [...mapa.entries()]
    .map(([nombre, items]) => ({
      nombre,
      items,
      libre: items.reduce((s, v) => s + Math.max(0, v.stock_libre ?? 0), 0),
    }))
    .sort((a, b) => b.libre - a.libre || a.nombre.localeCompare(b.nombre, 'es'))
  if (grupos.length === 1) grupos[0].nombre = ''
  return grupos
}

function variantesTarjeta(item) {
  const lista = variantesOrdenadas(item)
  if (!variantesCardAbiertas.value[item.producto_id] && lista.length > PREVIEW_VARIANTES) {
    return [{ nombre: '', items: lista.slice(0, PREVIEW_VARIANTES), resto: lista.length - PREVIEW_VARIANTES }]
  }
  return gruposVariante(item)
}

// Opciones de variante personalizada (medidas, mecanismo…) también de más a
// menos stock.
function opcionesOrdenadas(grupo) {
  return [...grupo.items].sort((a, b) =>
    (b.stock_disponible ?? 0) - (a.stock_disponible ?? 0)
    || (a.opcion_nombre ?? '').localeCompare(b.opcion_nombre ?? '', 'es'))
}

// Las telas y medidas de toda la página en una petición, como en Inventario. Si
// falla, cada tarjeta pide lo suyo.
async function cargarDetalleTarjetas(items) {
  const conTelas = (i) => i.producto?.es_tapizado || i.producto?.tiene_tallas
  const faltan   = items.filter(i => varianteConfigsReserva.value[i.producto_id] === undefined)
  const telas    = items.filter(i => conTelas(i) && variantesReserva.value[i.producto_id] === undefined)
  const ids      = [...new Set([...faltan, ...telas].map(i => i.producto_id))]
  if (!ids.length) return
  const bolsaTelas = variantesReserva.value
  const bolsaVc    = varianteConfigsReserva.value
  const marcar = (si) => {
    faltan.forEach(i => { vcConfigsCargando.value[i.producto_id] = si })
    telas.forEach(i => { varianteCargando.value[i.producto_id] = si })
  }
  marcar(true)
  try {
    await infoFabrica
    // De a 60, el tope del servidor.
    for (let n = 0; n < ids.length; n += 60) {
      const grupo = ids.slice(n, n + 60)
      const { data } = await getDetalleTarjetas(
        grupo, telas.map(i => i.producto_id).filter(id => grupo.includes(id)), fabricaId.value)
      if (bolsaTelas !== variantesReserva.value || bolsaVc !== varianteConfigsReserva.value) return
      for (const [pid, filas] of Object.entries(data.variantes)) variantesReserva.value[pid] ??= filas
      for (const [pid, grupos] of Object.entries(data.configs)) varianteConfigsReserva.value[pid] ??= grupos.filter(g => g.items.length > 0)
    }
    marcar(false)
  } catch {
    marcar(false)
    if (bolsaTelas !== variantesReserva.value || bolsaVc !== varianteConfigsReserva.value) return
    telas.forEach(cargarVariantes)
    faltan.forEach(cargarVarConfigsReserva)
  }
}

async function cargarVarConfigsReserva(item) {
  const pid = item.producto_id
  if (varianteConfigsReserva.value[pid] !== undefined) return
  vcConfigsCargando.value[pid] = true
  try {
    const params = fabricaId.value ? { tienda_id: fabricaId.value } : {}
    // silencioso: igual que cargarVariantes, es relleno de tarjeta
    const { data } = await api.get(`/productos/${pid}/variante-configs`, { params, silencioso: true })
    varianteConfigsReserva.value[pid] = data.filter(g => g.items.length > 0)
  } catch {
    varianteConfigsReserva.value[pid] = []
  } finally {
    vcConfigsCargando.value[pid] = false
  }
}

function abrirVcStock(configItem, grupo, productoItem) {
  vcStockItem.value   = { config: configItem, grupo, productoItem }
  vcStockCant.value   = 1
  vcStockMotivo.value = ''
  vcStockError.value  = ''
  vcStockModo.value   = 'agregar'
  vcStockModal.value  = true
}

async function guardarVcStock() {
  vcStockError.value = ''
  if (vcStockCant.value < 1) { vcStockError.value = 'Cantidad inválida.'; return }
  vcStockLoad.value = true
  try {
    const endpoint = vcStockModo.value === 'quitar'
      ? '/inventario/variante-configs/salida'
      : '/inventario/variante-configs/entrada'
    await api.post(endpoint, {
      config_id: vcStockItem.value.config.id,
      tienda_id: fabricaId.value,
      cantidad:  vcStockCant.value,
      motivo:    vcStockMotivo.value || undefined,
    })
    toast.success(vcStockModo.value === 'quitar' ? 'Stock reducido.' : 'Stock agregado.')
    vcStockModal.value = false
    const pid = vcStockItem.value.productoItem.producto_id
    delete varianteConfigsReserva.value[pid]
    await cargarVarConfigsReserva(vcStockItem.value.productoItem)
  } catch (e) {
    vcStockError.value = e.response?.data?.message ?? 'Error al actualizar stock.'
  } finally {
    vcStockLoad.value = false
  }
}

async function cargarCategorias() {
  try {
    const { data } = await api.get('/productos/categorias')
    categoriasDisponibles.value = data.filter(c => c)
  } catch {}
}

function seleccionarCategoria(cat) {
  categoriaFiltro.value = cat
  cargarInventario(true)
}

// ── Total de la fábrica, arriba de la lista ──────────────────────────────────
// La lista llega paginada: el total sale aparte, de toda la categoría (o de
// todo, en "Todas", con el reparto por categoría). Quien gestiona la Reserva
// ve además cuánta plata es a precio de venta, cada variante a su precio.
const resumenReserva  = ref(null)
const cargandoResumen = ref(false)

async function cargarResumen() {
  const cat = categoriaFiltro.value
  // Si ya se mostraba esta misma categoría, se recalcula sin borrar la tarjeta
  // (agregar o quitar stock no debe hacerla parpadear).
  const misma = resumenReserva.value && (resumenReserva.value.categoria ?? '') === cat
  if (!misma) { resumenReserva.value = null; cargandoResumen.value = true }
  try {
    const { data } = await getReservaResumen(cat, { silencioso: misma })
    if (categoriaFiltro.value === cat) resumenReserva.value = data
  } catch {
    if (!misma) resumenReserva.value = null
  } finally {
    cargandoResumen.value = false
  }
}

// El interruptor esconde o muestra todo el resumen de arriba (cuántos hay,
// apartado, disponible, la plata y el reparto por categoría). Lo tiene todo el
// que entra a la Reserva, no solo el supervisor (usuario, 2026-12-18: "tiene
// que estar para todas las personas que se les active el módulo, cualquier
// rol"); antes solo salía con la plata y apagado dejaba los conteos. Va aparte
// del de Inventario y se guarda en la cuenta: vale en el celular, en el
// computador y al recargar. La plata la sigue mandando el servidor solo a
// supervisores.
const puedeVerPlata = computed(() => resumenReserva.value?.valor != null)
const mostrarPlata  = computed(() => auth.usuario?.ver_valor_reserva !== false)
const verPlata      = computed(() => puedeVerPlata.value && mostrarPlata.value)
const verDesgloseCategorias = computed(() => mostrarPlata.value)
const guardandoVerPlata = ref(false)
async function alternarVerPlata() {
  if (guardandoVerPlata.value) return
  const antes = mostrarPlata.value
  auth.setVerValorReserva(!antes)   // se ve el cambio de una vez
  guardandoVerPlata.value = true
  try {
    await api.patch('/auth/mi-inventario', { ver_valor_reserva: !antes })
  } catch (e) {
    auth.setVerValorReserva(antes)
    toast.error(e.response?.data?.message ?? 'No se pudo guardar. Revisa tu conexión.')
  } finally {
    guardandoVerPlata.value = false
  }
}

/** "$ 31 M", "$ 1,5 M", "$ 850 mil": para la lista por categoría. */
function pesosCortos(v) {
  const n = Number(v) || 0
  if (Math.abs(n) >= 1e6) {
    const m = n / 1e6
    return `$ ${m.toLocaleString('es-CO', { maximumFractionDigits: m >= 100 ? 0 : 1 })} M`
  }
  if (Math.abs(n) >= 1e3) return `$ ${Math.round(n / 1e3).toLocaleString('es-CO')} mil`
  return pesos(n)
}

async function cargarInventario(reset = false) {
  const mio = ++pedidoLista
  if (reset) { cargarResumen(); cargarSecciones() }
  if (reset) { loading.value = true; loadingMore.value = false }
  try {
    const page = reset ? 1 : currentPage.value + 1
    const { data } = await pedir(
      (sinFiltros) => getReservaInventario(busqueda.value.trim(), page, sinFiltros ? '' : categoriaFiltro.value,
        { orden: ordenRes.value, ...(sinFiltros ? {} : { existencia: existenciaRes.value, seccion: apartado.value }) }),
      { sigue: !reset, vigente: () => mio === pedidoLista },
    )
    if (mio !== pedidoLista) return // respuesta vieja: se bota
    if (reset) {
      inventario.value = data.data
      variantesReserva.value = {}
      varianteConfigsReserva.value = {}
    } else {
      inventario.value.push(...data.data)
    }
    currentPage.value = data.current_page
    tieneMas.value = data.current_page < data.last_page
    // Cargar variantes para tapizados
    nextTick(() => cargarDetalleTarjetas(data.data))
  } catch {
    if (reset && mio === pedidoLista) inventario.value = []
    // Si falló una página de más, se deja de pedir hasta el próximo cambio
    // (el marcador sigue a la vista y pediría sin fin).
    if (!reset && mio === pedidoLista) tieneMas.value = false
  } finally {
    if (mio === pedidoLista) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

function abrirStockVariante(variante, productoId) {
  // Si el producto tiene variantes personalizadas → combo modal
  if (varianteConfigsReserva.value[productoId]?.length > 0) {
    abrirCombModal(variante, productoId)
    return
  }
  varianteStockItem.value = { variante, productoId }
  varianteStockCant.value = 1
  varianteStockMotivo.value = ''
  varianteStockError.value = ''
  varianteStockModo.value = 'agregar'
  mostrarStockVariante.value = true
}

// ── Modal combinación tela × variante personalizada (fábrica) ─────────────────
const combModal             = ref(false)
const combModalProdId       = ref(null)
const combModalVarianteId   = ref(null)
const combModalConfigId     = ref(null)
const combModalCant         = ref(1)
const combModalMotivo       = ref('')
const combModalError        = ref('')
const combModalLoad         = ref(false)
const combModalRawVariantes = ref([])
const combModalModo         = ref('agregar')  // 'agregar' | 'quitar'

const combModalQuitarMax = computed(() => {
  if (!combModalVarianteId.value || !combModalConfigId.value || !combModalProdId.value) return 0
  const entry = (variantesReserva.value[combModalProdId.value] ?? []).find(
    c => c.id === combModalVarianteId.value && c._config_id === combModalConfigId.value
  )
  return entry?.stock_libre ?? 0
})

const combModalMaxCant = computed(() => {
  if (!combModalConfigId.value || !combModalProdId.value) return 0
  const vcGroups = varianteConfigsReserva.value[combModalProdId.value] ?? []
  let customTotal = 0
  for (const g of vcGroups) {
    const optItem = g.items.find(i => i.id === combModalConfigId.value)
    if (optItem) { customTotal = optItem.stock_disponible ?? 0; break }
  }
  const usadoPorCombos = (variantesReserva.value[combModalProdId.value] ?? [])
    .filter(c => c._config_id === combModalConfigId.value)
    .reduce((s, c) => s + (c.stock_disponible ?? 0), 0)
  return Math.max(0, customTotal - usadoPorCombos)
})

async function abrirCombModal(variante, productoId) {
  combModalProdId.value     = productoId
  combModalVarianteId.value = variante.id
  combModalConfigId.value   = variante._config_id ?? null
  combModalCant.value       = 1
  combModalMotivo.value     = ''
  combModalError.value      = ''
  combModalModo.value       = 'agregar'
  combModalRawVariantes.value = []
  combModal.value           = true
  try {
    const { data } = await api.get(`/productos/${productoId}/variantes`, {
      params: { tienda_id: fabricaId.value, skip_combos: 1 }
    })
    combModalRawVariantes.value = data
  } catch { combModalRawVariantes.value = [] }
}

async function guardarCombinacion() {
  combModalError.value = ''
  if (!combModalVarianteId.value) { combModalError.value = 'Selecciona un tipo de tela.'; return }
  if (!combModalConfigId.value)   { combModalError.value = 'Selecciona la variante.'; return }
  if (combModalCant.value < 1)    { combModalError.value = 'Cantidad inválida.'; return }
  combModalLoad.value = true
  try {
    const endpoint = combModalModo.value === 'quitar'
      ? '/inventario/variante-combinaciones/salida'
      : '/inventario/variante-combinaciones/entrada'
    await api.post(endpoint, {
      variante_id: combModalVarianteId.value,
      config_id:   combModalConfigId.value,
      tienda_id:   fabricaId.value,
      cantidad:    combModalCant.value,
      motivo:      combModalMotivo.value || undefined,
    })
    toast.success(combModalModo.value === 'quitar' ? 'Stock de combinación reducido.' : 'Combinación asignada.')
    combModal.value = false
    const pid = combModalProdId.value
    delete variantesReserva.value[pid]
    delete varianteConfigsReserva.value[pid]
    const invItem = inventario.value.find(i => i.producto_id === pid)
    if (invItem) {
      await cargarVariantes(invItem)
      await cargarVarConfigsReserva(invItem)
    }
  } catch (e) {
    combModalError.value = e.response?.data?.message ?? 'Error al guardar.'
  } finally {
    combModalLoad.value = false
  }
}

async function guardarStockVariante() {
  varianteStockError.value = ''
  if (varianteStockCant.value < 1) { varianteStockError.value = 'Cantidad inválida.'; return }
  varianteStockLoading.value = true
  try {
    if (varianteStockModo.value === 'quitar') {
      await api.post('/inventario/variantes/salida', {
        variante_id: varianteStockItem.value.variante.id,
        tienda_id:   fabricaId.value,
        cantidad:    varianteStockCant.value,
        motivo:      varianteStockMotivo.value || undefined,
      })
      toast.success('Stock de variante reducido.')
    } else {
      await addReservaVarianteStock({
        variante_id: varianteStockItem.value.variante.id,
        cantidad: varianteStockCant.value,
        motivo: varianteStockMotivo.value || undefined,
      })
      toast.success('Stock de variante agregado.')
    }
    mostrarStockVariante.value = false
    const pid = varianteStockItem.value.productoId
    const { data } = await getVariantes(pid, fabricaId.value)
    variantesReserva.value[pid] = data
  } catch (e) {
    varianteStockError.value = e.response?.data?.message ?? 'Error al actualizar stock.'
  } finally {
    varianteStockLoading.value = false
  }
}

function loadMore() {
  if (loadingMore.value || !tieneMas.value) return
  loadingMore.value = true
  cargarInventario(false)
}

// Al llegar al final se carga la siguiente página sola, como en Inventario.
useCargarAlFinal(sentinel, {
  hayMas:    () => tieneMas.value && !loading.value,
  cargando:  () => loadingMore.value || loading.value,
  cargarMas: loadMore,
})

function openEntrada(item) {
  itemEntrada.value = item
  cantEntrada.value = 1
  motivoEntrada.value = ''
  seccionEntrada.value = apartadoMirado()
  errEntrada.value = ''
  mostrarEntrada.value = true
}

async function guardarEntrada() {
  errEntrada.value = ''
  if (!cantEntrada.value || cantEntrada.value < 1) { errEntrada.value = 'Cantidad inválida.'; return }
  loadEntrada.value = true
  try {
    await addReservaStock({
      producto_id: itemEntrada.value.producto_id,
      cantidad: cantEntrada.value,
      motivo: motivoEntrada.value || undefined,
      seccion_id: seccionEntrada.value || undefined,
    })
    toast.success('Stock agregado a fábrica.')
    mostrarEntrada.value = false
    await cargarInventario(true)
  } catch (e) {
    errEntrada.value = e.response?.data?.message ?? 'Error al agregar stock.'
  } finally {
    loadEntrada.value = false
  }
}

function openSalida(item) {
  itemSalida.value = item
  cantSalida.value = 1
  motivoSalida.value = ''
  // Con todo en un solo sitio (o mirando uno) ya queda escogido.
  const donde = item.secciones ?? []
  const sueltas = item.cantidad_disponible - donde.reduce((s, d) => s + d.cantidad, 0)
  const sitios = [...donde.map(d => d.seccion_id), ...(sueltas > 0 ? [0] : [])]
  const mirado = apartado.value === 'sin' ? 0 : apartado.value
  seccionSalida.value = sitios.includes(mirado) ? mirado : (sitios.length === 1 ? sitios[0] : null)
  errSalida.value = ''
  mostrarSalida.value = true
}

async function guardarSalida() {
  errSalida.value = ''
  if (!cantSalida.value || cantSalida.value < 1) { errSalida.value = 'Cantidad inválida.'; return }
  const conApartados = (itemSalida.value.secciones ?? []).length > 0
  if (conApartados && seccionSalida.value === null) { errSalida.value = 'Escoge de dónde salen.'; return }
  loadSalida.value = true
  try {
    await removeReservaStock({
      producto_id: itemSalida.value.producto_id,
      cantidad: cantSalida.value,
      motivo: motivoSalida.value || undefined,
      seccion_id: conApartados ? seccionSalida.value : undefined,
    })
    toast.success('Stock removido de fábrica.')
    mostrarSalida.value = false
    await cargarInventario(true)
  } catch (e) {
    errSalida.value = e.response?.data?.message ?? 'Error al quitar stock.'
  } finally {
    loadSalida.value = false
  }
}

async function openHistorial(item) {
  itemHistorial.value = item
  movimientos.value = []
  loadMovimientos.value = true
  mostrarHistorial.value = true
  try {
    const { data } = await getReservaMovimientos(item.producto_id)
    movimientos.value = data
  } finally {
    loadMovimientos.value = false
  }
}

// ── Pestañas: Terminados · Prefabricados (2026-12-11) ──────────────────
// Prefabricados lo ven también quienes solo tienen Producción (usuario:
// "quien ve reserva y producción"); a ellos no se les abre lo de vender.
const VISTAS = [
  { valor: 'terminados',    label: 'Terminados' },
  { valor: 'prefabricados', label: 'Prefabricados' },
]
const route  = useRoute()
const router = useRouter()
const veTerminados = computed(() => auth.isSupervisor || auth.puedeReserva)
const vista = ref(!veTerminados.value || route.query.vista === 'prefabricados' ? 'prefabricados' : 'terminados')
let terminadosCargados = false
let infoFabrica = null


function cambiarVista(v) {
  vista.value = v
  router.replace({ query: { ...route.query, vista: v === 'prefabricados' ? 'prefabricados' : undefined } })
  if (v === 'terminados') cargarTerminados()
}

async function cargarTerminados() {
  if (!veTerminados.value) return
  // Al volver desde Prefabricados se recarga: "Pasar a terminados" pudo sumar stock.
  if (terminadosCargados) return cargarInventario(true)
  terminadosCargados = true
  // A la vez que la lista: solo las telas y medidas de las tarjetas necesitan
  // saber cuál es la fábrica, y ellas lo esperan.
  infoFabrica = getReservaInfo().then(({ data }) => { fabricaId.value = data.id }).catch(() => {})
  cargarCategorias()
  cargarInventario(true)
}

onMounted(() => {
  if (vista.value === 'terminados') cargarTerminados()
})

// Productos que salieron de Prefabricados sin estar en el inventario: están
// apagados hasta que les pongan precio y datos (usuario, 2026-12-12).
const puedeCompletar   = computed(() => auth.isSupervisor || auth.puedeEditarCatalogo || (auth.puedeReserva && auth.puedeEditarReserva))
// Editar los datos del producto aquí mismo: permiso de adentro de Reserva (usuario, 2026-12-24).
const puedeEditarProducto = computed(() => auth.puedeReserva && auth.puedeEditarReserva)
const editarProd    = ref(null)
const editarAbierto = ref(false)
function abrirEditarProducto(item) { editarProd.value = item.producto; editarAbierto.value = true }
const completarAbierto = ref(false)
const completarProd    = ref(null)
function abrirCompletar(item) { completarProd.value = item.producto; completarAbierto.value = true }
</script>

<template>
  <div class="p-4 pantalla space-y-3 pb-8">
    <!-- Header -->
    <div class="flex items-center gap-3">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800 flex-1">
        Reserva de Fábrica<span v-if="soloLectura && vista === 'terminados'" class="ml-2 text-xs font-normal text-gray-400">(solo lectura)</span>
      </h2>
    </div>

    <!-- Terminados (lo que se vende) · Prefabricados (piezas a medio hacer) -->
    <div v-if="veTerminados" class="flex bg-gray-100 rounded-xl p-1">
      <button v-for="t in VISTAS" :key="t.valor" type="button" @click="cambiarVista(t.valor)"
        :class="['flex-1 rounded-lg py-2 text-sm font-semibold transition-colors',
          vista === t.valor ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
        {{ t.label }}
      </button>
    </div>

    <template v-if="vista === 'terminados'">
    <ApartadosBarra tipo="terminados" />

    <div class="flex items-center gap-2 bg-purple-50 rounded-lg px-3 py-2">
      <ArchiveBoxIcon class="w-4 h-4 text-purple-500 flex-shrink-0" />
      <p class="text-xs text-purple-700 font-medium">Productos terminados en fábrica — disponibles para venta directa al cliente</p>
    </div>

    <!-- Buscador -->
    <Buscador
      v-model="busqueda"
      placeholder="Buscar por nombre o categoría..."
      fuente="reserva" :sin-resultados="!loading && !inventario.length" @buscar="categoriaFiltro = ''; if (busqueda.trim()) apartado = ''; cargarInventario(true)"
    />

    <!-- Filtro por categoría -->
    <FilaDesliza v-if="categoriasDisponibles.length" class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide">
      <button
        @click="seleccionarCategoria('')"
        :class="[
          'shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoriaFiltro === ''
            ? 'bg-purple-600 text-white border-purple-600'
            : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400'
        ]"
      >
        Todas
      </button>
      <button
        v-for="cat in categoriasDisponibles"
        :key="cat"
        @click="seleccionarCategoria(cat)"
        :class="[
          'shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoriaFiltro === cat
            ? 'bg-purple-600 text-white border-purple-600'
            : 'bg-white text-gray-600 border-gray-300 hover:border-purple-400'
        ]"
      >
        {{ cat }}
      </button>
    </FilaDesliza>

    <!-- Ordenar y existencias: aplican a "Todas" y a cada categoría -->
    <div class="flex items-center gap-2">
      <div class="relative flex-shrink-0">
        <button
          type="button"
          @click="ordenAbierto = !ordenAbierto"
          :class="['flex items-center gap-1.5 rounded-full border pl-2.5 pr-2 py-1.5 text-xs font-semibold transition-colors',
            ordenRes !== 'stock_desc' ? 'border-purple-500 text-purple-600 bg-white' : 'border-gray-300 text-gray-700 bg-white hover:border-gray-400']"
        >
          <ArrowsUpDownIcon class="w-3.5 h-3.5" />
          {{ ordenActual.corto }}
          <ChevronDownIcon :class="['w-3.5 h-3.5 transition-transform', ordenAbierto ? 'rotate-180' : '']" />
        </button>

        <template v-if="ordenAbierto">
          <div class="fixed inset-0 z-30" @click="ordenAbierto = false" />
          <div class="absolute left-0 top-full mt-1.5 z-40 w-64 bg-white rounded-xl border border-gray-200 shadow-lg py-1.5">
            <p class="px-3 pt-1 pb-1.5 text-[11px] font-semibold uppercase tracking-wide text-gray-400">Ordenar por</p>
            <button
              v-for="o in ORDENES_RES"
              :key="o.valor"
              type="button"
              @click="elegirOrden(o.valor)"
              :class="['w-full flex items-center justify-between gap-2 px-3 py-2 text-sm text-left hover:bg-gray-50',
                ordenRes === o.valor ? 'text-purple-600 font-semibold' : 'text-gray-700']"
            >
              {{ o.largo }}
              <CheckIcon v-if="ordenRes === o.valor" class="w-4 h-4 flex-shrink-0" />
            </button>
          </div>
        </template>
      </div>

      <div class="w-px h-5 bg-gray-200 flex-shrink-0" />

      <FilaDesliza class="flex gap-1.5 overflow-x-auto scrollbar-hide">
        <button
          v-for="e in EXISTENCIAS_RES"
          :key="e.valor"
          type="button"
          @click="elegirExistencia(e.valor)"
          :class="['shrink-0 rounded-full border px-2.5 py-1.5 text-xs font-semibold transition-colors',
            existenciaRes === e.valor ? 'border-purple-500 text-purple-600 bg-white' : 'border-gray-200 text-gray-500 bg-white hover:border-gray-300']"
        >{{ e.texto }}</button>
      </FilaDesliza>
    </div>

    <!-- Total de la fábrica (o de la categoría): no sale de sumar lo cargado,
         que llega paginado; ver cargarResumen. Mientras se busca se quita: lo
         encontrado tiene que quedar arriba. -->
    <div v-if="!busqueda.trim() && apartado === ''" class="bg-white border border-gray-200 rounded-xl p-3">
      <div v-if="cargandoResumen" class="flex items-center gap-2 text-xs text-gray-400 py-1">
        <IconoS class="w-3.5 h-3.5 text-purple-500" />
        Calculando el total...
      </div>
      <template v-else-if="resumenReserva">
        <div class="flex items-start justify-between gap-2">
          <p class="text-sm font-semibold text-gray-800">
            {{ categoriaFiltro || 'Toda la fábrica' }}
            <span v-if="mostrarPlata" class="font-normal text-gray-400">
              · {{ resumenReserva.productos_con_stock }} producto{{ resumenReserva.productos_con_stock === 1 ? '' : 's' }} con stock
            </span>
          </p>
          <!-- Ver u ocultar el resumen (todos; queda en su cuenta, aparte del de Inventario) -->
          <label class="flex items-center gap-1.5 flex-shrink-0 cursor-pointer select-none">
            <span class="text-xs text-gray-500">Ver resumen</span>
            <button
              type="button" role="switch" :aria-checked="mostrarPlata" aria-label="Ver el resumen de la reserva"
              :disabled="guardandoVerPlata" @click="alternarVerPlata"
              :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0 disabled:opacity-50',
                mostrarPlata ? 'bg-blue-600' : 'bg-gray-300']"
            >
              <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
                mostrarPlata ? 'translate-x-5' : 'translate-x-0.5']" />
            </button>
          </label>
        </div>
        <div v-if="mostrarPlata" class="grid grid-cols-3 gap-2 text-center mt-2">
          <div class="bg-gray-50 rounded-lg p-1.5">
            <p class="text-lg font-bold text-gray-800">{{ resumenReserva.cantidad_disponible }}</p>
            <p class="text-xs text-gray-400">En fábrica</p>
          </div>
          <div class="bg-gray-50 rounded-lg p-1.5">
            <p class="text-lg font-bold text-gray-500">{{ resumenReserva.cantidad_reservada }}</p>
            <p class="text-xs text-gray-400">Reservado</p>
          </div>
          <div class="bg-gray-50 rounded-lg p-1.5">
            <p class="text-lg font-bold text-green-600">{{ resumenReserva.stock_libre }}</p>
            <p class="text-xs text-gray-400">Disponible</p>
          </div>
        </div>

        <div v-if="verPlata" class="mt-2 rounded-lg border border-emerald-200 px-3 py-2">
          <!-- Lo grande es lo DISPONIBLE; lo apartado ya lo compró un cliente
               y espera entrega (dueño, 2026-11-06). -->
          <p class="text-xs text-gray-500">Disponible para vender en fábrica (a precio de venta)</p>
          <p class="text-xl font-bold text-emerald-700 leading-tight">{{ pesos(resumenReserva.valor_libre) }}</p>
          <div class="mt-1 space-y-0.5 text-xs text-gray-500">
            <p class="flex justify-between gap-2">
              <span>Reservado (comprado, sin entregar)</span>
              <span class="font-semibold text-gray-700 whitespace-nowrap">{{ pesos(resumenReserva.valor_apartado) }}</span>
            </p>
            <p class="flex justify-between gap-2">
              <span>Total en fábrica</span>
              <span class="font-semibold text-gray-700 whitespace-nowrap">{{ pesos(resumenReserva.valor) }}</span>
            </p>
          </div>
          <p v-if="resumenReserva.sin_marcar > 0" class="text-[11px] text-amber-600 mt-1 leading-snug">
            {{ resumenReserva.sin_marcar }} unidad{{ resumenReserva.sin_marcar === 1 ? '' : 'es' }}
            sin medida u opción marcada: se cuenta{{ resumenReserva.sin_marcar === 1 ? '' : 'n' }} al precio del producto.
          </p>
        </div>

        <!-- "Todas": cuánto hay en cada categoría. Tocar una la abre. -->
        <div v-if="!categoriaFiltro && verDesgloseCategorias && resumenReserva.por_categoria?.length" class="mt-3">
          <p class="text-xs text-gray-400 mb-1">
            Por categoría<span v-if="verPlata"> · disponible para vender</span>
          </p>
          <ul class="sm:grid sm:grid-cols-2 xl:grid-cols-3 sm:gap-x-8 divide-y divide-gray-100">
            <li v-for="c in resumenReserva.por_categoria" :key="c.categoria">
              <button
                type="button"
                @click="categoriasDisponibles.includes(c.categoria) && seleccionarCategoria(c.categoria)"
                class="w-full flex items-center gap-2 py-1.5 text-left hover:bg-gray-50 rounded"
              >
                <span class="flex-1 min-w-0 truncate text-sm text-gray-700">{{ c.categoria }}</span>
                <span class="text-xs text-gray-500 whitespace-nowrap">
                  {{ c.unidades }} u.
                  <span v-if="c.apartadas > 0" class="text-gray-400">({{ c.apartadas }} reserv.)</span>
                </span>
                <span v-if="verPlata && c.valor != null" class="w-24 text-right text-sm font-semibold text-emerald-700 whitespace-nowrap"
                  :title="`${pesos(c.valor_libre)} disponible` + (c.valor_apartado > 0 ? ` · ${pesos(c.valor_apartado)} reservado` : '')">
                  {{ pesosCortos(c.valor_libre) }}
                </span>
              </button>
            </li>
          </ul>
        </div>
      </template>
    </div>

    <AvisoFiltrosBusqueda
      :busqueda="busqueda" :puestos="filtrosPuestos" :ampliada="ampliada" :hay="!loading && !!inventario.length"
      donde="toda la Reserva" @quitar="buscarEnTodo"
    />

    <AppSpinner v-if="loading" />

    <div v-else-if="inventario.length === 0 && hayFiltros" class="text-center py-10 space-y-2">
      <p class="text-sm text-gray-500">{{ apartado !== '' && !busqueda.trim() && !categoriaFiltro && !existenciaRes
        ? (apartado === 'sin' ? 'Todo está ubicado en algún apartado.' : 'Aquí todavía no hay nada. En "Sin apartado", toca "Ubicar" en cada producto.')
        : 'Ningún producto coincide con estos filtros.' }}</p>
      <button @click="limpiarFiltros" class="text-xs font-semibold text-purple-600 hover:text-purple-800">Quitar filtros</button>
    </div>

    <EmptyState v-else-if="inventario.length === 0" message="No hay productos en reserva de fábrica." />


    <template v-else>
      <ul class="rejilla">
        <li v-for="item in inventario" :key="item.producto_id" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
          <div class="flex items-start gap-3">
            <!-- Foto -->
            <button
              @click="item.producto?.foto_url && abrirFoto([item.producto.foto_url, item.producto.foto_url_2], { nombre: item.producto.nombre })"
              :class="['flex-shrink-0 w-12 h-12 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center',
                item.producto?.foto_url ? 'cursor-pointer hover:opacity-75' : 'cursor-default']"
            >
              <img v-if="item.producto?.foto_url" :src="cloudinaryOpt(item.producto.foto_url, 160)" :alt="item.producto.nombre" class="w-full h-full object-cover" />
              <PhotoIcon v-else class="w-6 h-6 text-gray-300" />
            </button>

            <div class="flex-1 min-w-0">
              <p class="font-medium text-sm text-gray-800 truncate">{{ item.producto?.nombre }}</p>
              <p class="text-xs text-gray-400">{{ item.producto?.categoria }}</p>
              <span v-if="item.producto?.por_completar" class="inline-block mt-1 rounded-full bg-amber-100 text-amber-700 text-xs font-semibold px-2 py-0.5">Por completar · no se vende aún</span>
            </div>

            <div class="flex items-center gap-2 flex-shrink-0">
              <button v-if="puedeEditarProducto && !item.producto?.por_completar" type="button" @click="abrirEditarProducto(item)" class="text-purple-600 text-xs font-semibold flex items-center gap-1">
                <PencilSquareIcon class="w-4 h-4" /> Editar
              </button>
              <button @click="openHistorial(item)" class="text-gray-500 text-xs font-medium flex items-center gap-1">
                <ArchiveBoxIcon class="w-4 h-4" /> Historial
              </button>
            </div>
          </div>

          <button v-if="item.producto?.por_completar && puedeCompletar" type="button" @click="abrirCompletar(item)"
            class="w-full bg-amber-500 text-white rounded-lg py-2 text-sm font-semibold hover:bg-amber-600">
            Completar producto (precio y datos)
          </button>
          <p v-else-if="item.producto?.por_completar" class="text-xs text-amber-700">Salió de Prefabricados: un supervisor tiene que ponerle precio y datos para venderlo.</p>

          <!-- Stock -->
          <div class="grid grid-cols-3 gap-2 text-center">
            <div class="bg-gray-50 rounded-lg p-1.5">
              <p class="text-lg font-bold text-gray-800">{{ item.cantidad_disponible }}</p>
              <p class="text-xs text-gray-400">Disponible</p>
            </div>
            <button
              type="button"
              @click="abrirApartado(item)"
              class="bg-gray-50 rounded-lg p-1.5 hover:bg-gray-100 transition-colors"
              title="Ver qué órdenes y surtidos lo tienen reservado"
            >
              <p class="text-lg font-bold text-amber-600">{{ item.cantidad_reservada }}</p>
              <p class="text-xs text-gray-400 underline">Reservado</p>
            </button>
            <div class="bg-gray-50 rounded-lg p-1.5">
              <p class="text-lg font-bold" :class="item.stock_libre > 0 ? 'text-green-600' : 'text-red-500'">{{ item.stock_libre }}</p>
              <p class="text-xs text-gray-400">Libre</p>
            </div>
          </div>

          <!-- En qué apartado está -->
          <EtiquetasApartado
            :grupos="[{ total: item.cantidad_disponible, secciones: item.secciones }]"
            @ubicar="abrirUbicar(item)"
          />

          <!-- Acciones (solo supervisor) -->
          <div v-if="!soloLectura" class="flex gap-2">
            <button @click="openEntrada(item)" class="flex-1 flex items-center justify-center gap-1.5 bg-green-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-green-700">
              <PlusIcon class="w-4 h-4" /> Agregar
            </button>
            <button @click="openSalida(item)" class="flex-1 flex items-center justify-center gap-1.5 bg-red-50 text-red-600 rounded-lg py-2 text-sm font-semibold hover:bg-red-100">
              <XMarkIcon class="w-4 h-4" /> Quitar
            </button>
          </div>

          <!-- Variantes tapizado / talla -->
          <div v-if="item.producto?.es_tapizado || item.producto?.tiene_tallas" class="border-t border-gray-100 pt-2">
            <button
              type="button"
              @click="toggleVariantesCard(item.producto_id)"
              class="w-full flex items-center gap-2 text-left"
            >
              <span class="text-xs font-medium text-purple-700">
                {{ item.producto?.tiene_tallas ? 'Variantes por talla en fábrica' : 'Variantes de tela/color en fábrica' }}
              </span>
              <span v-if="variantesReserva[item.producto_id]?.length"
                class="bg-purple-100 text-purple-700 px-1.5 py-0.5 rounded-full text-xs font-bold">
                {{ variantesReserva[item.producto_id].length }}
              </span>
              <span v-if="variantesReserva[item.producto_id]?.length" class="text-xs text-gray-400">
                · {{ variantesConStock(item) }} con stock
              </span>
              <ChevronDownIcon
                v-if="(variantesReserva[item.producto_id]?.length ?? 0) > PREVIEW_VARIANTES"
                class="w-4 h-4 text-gray-400 ml-auto shrink-0 transition-transform"
                :class="{ 'rotate-180': variantesCardAbiertas[item.producto_id] }"
              />
            </button>

            <div class="mt-2 space-y-2.5">
              <div v-if="varianteCargando[item.producto_id]" class="text-xs text-gray-400">Cargando...</div>

              <template v-else-if="variantesReserva[item.producto_id]?.length">
                <div v-for="grupo in variantesTarjeta(item)" :key="grupo.nombre || '_'">
                  <p v-if="grupo.nombre" class="text-[11px] uppercase tracking-wide text-gray-400 font-medium mb-1">
                    {{ grupo.nombre }} <span class="text-gray-300">· {{ grupo.items.length }}</span>
                  </p>
                  <div class="flex flex-wrap gap-1.5">
                    <component
                      :is="soloLectura ? 'span' : 'button'"
                      v-for="v in grupo.items"
                      :key="v._config_id !== undefined ? 'cfg-' + v._config_id + '-v' + v.id : 'var-' + v.id"
                      v-bind="soloLectura ? {} : { onClick: () => abrirStockVariante(v, item.producto_id) }"
                      :class="['inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium border',
                        (v.stock_libre ?? 0) > 0
                          ? (v._config_label ? 'bg-indigo-50 border-indigo-300 text-indigo-800' : 'bg-green-50 border-green-300 text-green-800')
                          : 'bg-gray-50 border-gray-200 text-gray-400',
                        !soloLectura && 'transition-colors hover:opacity-75']"
                    >
                      <template v-if="item.producto?.tiene_tallas">
                        {{ v.medida }}<span v-if="v.precio_variante" class="ml-1 opacity-70">{{ pesos(v.precio_variante) }}</span>
                      </template>
                      <template v-else>
                        {{ [v.marca_tela, v.nombre_color].filter(Boolean).join(' · ') }}<span v-if="v._config_label" class="text-indigo-600"> · {{ v._config_label }}</span>
                      </template>
                      <span class="ml-1 font-bold">{{ v.stock_libre ?? 0 }}</span>
                    </component>

                    <button
                      v-if="grupo.resto"
                      type="button"
                      @click="toggleVariantesCard(item.producto_id)"
                      class="px-2.5 py-1 rounded-full text-xs font-medium border border-dashed border-gray-300 text-gray-500 hover:bg-gray-50"
                    >
                      +{{ grupo.resto }} más
                    </button>
                  </div>
                </div>
              </template>

              <p v-else-if="variantesReserva[item.producto_id]" class="text-xs text-gray-400 italic">Sin variantes registradas</p>

              <button
                v-if="!soloLectura && variantesReserva[item.producto_id] && !varianteCargando[item.producto_id]"
                @click="abrirNuevaVariante(item.producto_id, item.producto?.tiene_tallas)"
                class="text-xs text-purple-600 font-medium hover:text-purple-800"
              >{{ item.producto?.tiene_tallas ? '+ Nueva talla' : '+ Nueva variante' }}</button>
            </div>
          </div>

          <!-- Variantes personalizadas en fábrica -->
          <div
            v-for="grupo in varianteConfigsReserva[item.producto_id]"
            :key="grupo.tipo_variante_id"
            class="border-t border-gray-100 pt-2"
          >
            <p class="text-xs font-medium text-purple-700 mb-2">{{ grupo.tipo.nombre }}</p>
            <div class="flex flex-wrap gap-1.5">
              <component
                :is="soloLectura ? 'span' : 'button'"
                v-for="configItem in opcionesOrdenadas(grupo)"
                :key="configItem.id"
                v-bind="soloLectura ? {} : { onClick: () => abrirVcStock(configItem, grupo, item) }"
                :class="['px-2.5 py-1 rounded-full text-xs font-medium border',
                  (configItem.stock_disponible ?? 0) > 0 ? 'bg-green-50 border-green-300 text-green-800' : 'bg-gray-50 border-gray-200 text-gray-400']"
              >
                {{ configItem.opcion_nombre }}
                <span v-if="grupo.tipo.afecta_precio && configItem.precio_adicional > 0" class="opacity-70 ml-1">
                  {{ pesos(configItem.precio_adicional) }}
                </span>
                <span class="ml-1 font-bold">{{ configItem.stock_disponible ?? 0 }}</span>
              </component>
            </div>
          </div>
        </li>
      </ul>

      <div ref="sentinel" class="py-4 text-center">
        <div v-if="loadingMore" class="flex items-center gap-2 text-sm text-gray-400"><IconoS class="w-4 h-4" />Cargando más...</div>
        <div v-else-if="!tieneMas && inventario.length > 0" class="text-xs text-gray-300">{{ inventario.length }} productos</div>
      </div>
    </template>
    </template>

    <PrefabricadosPanel v-else />
    <UbicarHoja :show="ubicarAbierto" tipo="producto" :nombre="ubicarItem?.producto?.nombre" :grupos="ubicarGrupos"
      @close="ubicarAbierto = false" @guardado="ubicado" />
    <CompletarProductoHoja :show="completarAbierto" :producto="completarProd" @close="completarAbierto = false" @completado="cargarInventario(true)" />
    <CompletarProductoHoja editar :show="editarAbierto" :producto="editarProd" @close="editarAbierto = false" @completado="cargarInventario(true)" />


    <!-- Modal Agregar stock -->
    <Transition name="fade">
      <div v-if="mostrarEntrada" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarEntrada = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">Agregar a fábrica</h3>
              <p class="text-xs text-gray-500 mt-0.5 truncate">{{ itemEntrada?.producto?.nombre }}</p>
            </div>
            <button @click="mostrarEntrada = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Cantidad</label>
            <input v-numero="'entero'" v-model.number="cantEntrada" type="number" min="1" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
            <input v-model="motivoEntrada" type="text" placeholder="Ej: Producción completada..." class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          <SelectorApartado v-if="secciones.length" v-model="seccionEntrada" titulo="¿En qué apartado quedan?" />
          <p v-if="errEntrada" class="text-xs text-red-600">{{ errEntrada }}</p>
          <div class="flex gap-3">
            <button @click="mostrarEntrada = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="guardarEntrada" :disabled="loadEntrada" class="flex-1 bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-50">
              {{ loadEntrada ? 'Guardando...' : 'Agregar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal Quitar stock -->
    <Transition name="fade">
      <div v-if="mostrarSalida" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarSalida = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">Quitar de fábrica</h3>
              <p class="text-xs text-gray-500 mt-0.5 truncate">{{ itemSalida?.producto?.nombre }} — libre: {{ itemSalida?.stock_libre }}</p>
            </div>
            <button @click="mostrarSalida = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Cantidad</label>
            <input v-numero="'entero'" v-model.number="cantSalida" type="number" min="1" :max="itemSalida?.stock_libre" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
            <input v-model="motivoSalida" type="text" placeholder="Ej: Pérdida, ajuste..." class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400" />
          </div>
          <SelectorApartado v-if="itemSalida?.secciones?.length" v-model="seccionSalida" titulo="¿De dónde salen?"
            :donde="itemSalida.secciones" :total="itemSalida.cantidad_disponible" />
          <p v-if="errSalida" class="text-xs text-red-600">{{ errSalida }}</p>
          <div class="flex gap-3">
            <button @click="mostrarSalida = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="guardarSalida" :disabled="loadSalida" class="flex-1 bg-red-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-red-700 disabled:opacity-50">
              {{ loadSalida ? 'Guardando...' : 'Quitar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal nueva variante tapizado -->
    <Transition name="fade">
      <div v-if="mostrarNuevaVariante" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarNuevaVariante = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto overscroll-contain p-5 space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">{{ varianteTipoTalla ? 'Nueva talla' : 'Nueva variante de tela' }}</h3>
            <button @click="mostrarNuevaVariante = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>

          <!-- Formulario talla -->
          <template v-if="varianteTipoTalla">
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Talla / Medida *</label>
              <input v-model="formVarianteTalla.medida" type="text" placeholder="Ej: 1.00 x 1.90"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Precio de venta (opcional)</label>
              <InputPesos v-model="formVarianteTalla.precio_variante" placeholder="Ej: 850.000"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Cantidad en fábrica *</label>
              <input v-numero="'entero'" v-model.number="nuevaVarianteCant" type="number" min="1"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
            </div>
          </template>

          <!-- Formulario tela -->
          <template v-else>
          <EscogerTela :form="formVariante" />

          <!-- Cantidad inicial -->
          <div v-if="marcaFinal && telaFinal && colorFinal">
            <div class="bg-purple-50 rounded-lg px-3 py-2 text-xs text-purple-700 font-medium mb-2">
              {{ marcaFinal }} · {{ telaFinal }} · {{ colorFinal }}
            </div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Cantidad en fábrica *</label>
            <input v-numero="'entero'" v-model.number="nuevaVarianteCant" type="number" min="1"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          </template><!-- /v-else formulario tela -->

          <p v-if="varianteCreandoError" class="text-xs text-red-600">{{ varianteCreandoError }}</p>
          <div class="flex gap-3 pt-1">
            <button @click="mostrarNuevaVariante = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="guardarNuevaVariante" :disabled="varianteCreandoLoad"
              class="flex-1 bg-purple-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-purple-700 disabled:opacity-50">
              {{ varianteCreandoLoad ? 'Guardando...' : 'Crear y agregar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal stock variante tapizado -->
    <Transition name="fade">
      <div v-if="mostrarStockVariante" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarStockVariante = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">{{ varianteStockModo === 'agregar' ? 'Agregar' : 'Quitar' }} stock de variante</h3>
              <p class="text-xs text-gray-500 mt-0.5">
                {{ varianteStockItem?.variante?.medida ?? [varianteStockItem?.variante?.marca, varianteStockItem?.variante?.marca_tela, varianteStockItem?.variante?.nombre_color].filter(Boolean).join(' · ') }}
              </p>
            </div>
            <button @click="mostrarStockVariante = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <!-- Toggle agregar / quitar -->
          <div class="flex rounded-lg border border-gray-200 overflow-hidden text-sm font-medium">
            <button @click="varianteStockModo = 'agregar'; varianteStockCant = 1"
              :class="['flex-1 py-2 transition-colors', varianteStockModo === 'agregar' ? 'bg-purple-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              + Agregar
            </button>
            <button @click="varianteStockModo = 'quitar'; varianteStockCant = 1"
              :class="['flex-1 py-2 transition-colors', varianteStockModo === 'quitar' ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              − Quitar
            </button>
          </div>
          <p v-if="varianteStockModo === 'agregar'" class="text-xs text-blue-600 bg-blue-50 rounded-lg px-3 py-2">Asegúrate de haber agregado el stock base del producto primero.</p>
          <div v-else class="bg-gray-50 rounded-lg px-3 py-2 text-xs space-y-0.5">
            <div class="flex justify-between text-gray-600">
              <span>Stock disponible (sin reservar)</span>
              <span class="font-semibold" :class="(varianteStockItem?.variante?.stock_libre ?? 0) > 0 ? 'text-green-700' : 'text-red-600'">
                {{ varianteStockItem?.variante?.stock_libre ?? 0 }}
              </span>
            </div>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">
              Cantidad
              <span v-if="varianteStockModo === 'quitar'" class="text-gray-400 font-normal">(máx {{ varianteStockItem?.variante?.stock_libre ?? 0 }})</span>
            </label>
            <input v-numero="'entero'" v-model.number="varianteStockCant" type="number" min="1"
              :max="varianteStockModo === 'quitar' ? (varianteStockItem?.variante?.stock_libre ?? 0) : undefined"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
            <input v-model="varianteStockMotivo" type="text"
              :placeholder="varianteStockModo === 'agregar' ? 'Producción completada...' : 'Ajuste de inventario...'"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          <p v-if="varianteStockError" class="text-xs text-red-600">{{ varianteStockError }}</p>
          <div class="flex gap-3">
            <button @click="mostrarStockVariante = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="guardarStockVariante"
              :disabled="varianteStockLoading || (varianteStockModo === 'quitar' && (varianteStockItem?.variante?.stock_libre ?? 0) === 0)"
              :class="['flex-1 text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50', varianteStockModo === 'agregar' ? 'bg-purple-600 hover:bg-purple-700' : 'bg-red-600 hover:bg-red-700']">
              {{ varianteStockLoading ? 'Guardando...' : varianteStockModo === 'agregar' ? 'Agregar' : 'Quitar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Asignar/Quitar tela × variante personalizada (combinación) -->
    <Transition name="fade">
      <div v-if="combModal" class="fixed inset-0 z-[65] flex items-end sm:items-center justify-center" @click.self="combModal = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4 max-h-[88vh] overflow-y-auto">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">{{ combModalModo === 'agregar' ? 'Asignar' : 'Quitar' }} tela × variante</h3>
              <p class="text-xs text-indigo-600 mt-0.5">Combinación tela/color · opción de variante</p>
            </div>
            <button @click="combModal = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <!-- Toggle agregar / quitar -->
          <div class="flex rounded-lg border border-gray-200 overflow-hidden text-sm font-medium">
            <button @click="combModalModo = 'agregar'; combModalCant = 1"
              :class="['flex-1 py-2 transition-colors', combModalModo === 'agregar' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              + Agregar
            </button>
            <button @click="combModalModo = 'quitar'; combModalCant = 1"
              :class="['flex-1 py-2 transition-colors', combModalModo === 'quitar' ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              − Quitar
            </button>
          </div>
          <div class="space-y-4">
            <div>
              <p class="text-sm font-semibold text-gray-700 mb-2">Tela / Color</p>
              <div class="space-y-1.5 max-h-36 overflow-y-auto pr-1">
                <p v-if="!combModalRawVariantes.length" class="text-xs text-gray-400 italic px-2 py-1">Cargando telas...</p>
                <button
                  v-for="v in combModalRawVariantes" :key="v.id"
                  @click="combModalVarianteId = v.id; combModalCant = 1"
                  :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors',
                    combModalVarianteId === v.id
                      ? 'border-indigo-500 bg-indigo-50 text-indigo-700 font-medium'
                      : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
                >{{ [v.marca, v.marca_tela, v.nombre_color].filter(Boolean).join(' · ') }}</button>
              </div>
            </div>
            <div>
              <p class="text-sm font-semibold text-gray-700 mb-2">Variante personalizada</p>
              <template v-for="grupo in (varianteConfigsReserva[combModalProdId] ?? [])" :key="grupo.tipo_variante_id">
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide mb-1">{{ grupo.tipo.nombre }}</p>
                <div class="space-y-1.5 mb-3">
                  <button
                    v-for="opt in grupo.items" :key="opt.id"
                    @click="combModalConfigId = opt.id; combModalCant = 1"
                    :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors',
                      combModalConfigId === opt.id
                        ? 'border-indigo-500 bg-indigo-50 text-indigo-700 font-medium'
                        : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
                  >{{ opt.opcion_nombre }} <span class="text-xs text-gray-400 ml-2">{{ opt.stock_disponible ?? 0 }} asignadas</span></button>
                </div>
              </template>
            </div>
            <template v-if="combModalConfigId && combModalVarianteId">
              <div v-if="combModalModo === 'agregar'" class="bg-indigo-50 rounded-lg px-3 py-2 text-xs text-indigo-700">
                Disponible para asignar: <strong>{{ combModalMaxCant }}</strong>
              </div>
              <div v-else class="bg-red-50 rounded-lg px-3 py-2 text-xs text-red-700">
                Stock disponible en esta combinación: <strong>{{ combModalQuitarMax }}</strong>
              </div>
            </template>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">
                Cantidad
                <span v-if="combModalModo === 'agregar'" class="text-gray-400 font-normal">(máx {{ combModalMaxCant }})</span>
                <span v-else class="text-gray-400 font-normal">(máx {{ combModalQuitarMax }})</span>
              </label>
              <input v-numero="'entero'" v-model.number="combModalCant" type="number" min="1"
                :max="combModalModo === 'agregar' ? combModalMaxCant : combModalQuitarMax"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
              <input v-model="combModalMotivo"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                :placeholder="combModalModo === 'agregar' ? 'Entrada de bodega...' : 'Ajuste de inventario...'" />
            </div>
            <p v-if="combModalError" class="text-xs text-red-600">{{ combModalError }}</p>
            <button @click="guardarCombinacion"
              :disabled="combModalLoad || !combModalVarianteId || !combModalConfigId || (combModalModo === 'agregar' ? combModalMaxCant === 0 : combModalQuitarMax === 0)"
              :class="['w-full text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50', combModalModo === 'agregar' ? 'bg-indigo-600 hover:bg-indigo-700' : 'bg-red-600 hover:bg-red-700']">
              {{ combModalLoad ? 'Guardando...' : combModalModo === 'agregar' ? 'Asignar' : 'Quitar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal stock variante personalizada -->
    <Transition name="fade">
      <div v-if="vcStockModal" class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center" @click.self="vcStockModal = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">{{ vcStockModo === 'agregar' ? 'Agregar' : 'Quitar' }} stock · variante</h3>
              <p class="text-xs text-gray-500 mt-0.5">{{ vcStockItem?.grupo?.tipo?.nombre }} — {{ vcStockItem?.config?.opcion_nombre }}</p>
            </div>
            <button @click="vcStockModal = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <!-- Toggle agregar / quitar -->
          <div class="flex rounded-lg border border-gray-200 overflow-hidden text-sm font-medium">
            <button @click="vcStockModo = 'agregar'; vcStockCant = 1"
              :class="['flex-1 py-2 transition-colors', vcStockModo === 'agregar' ? 'bg-purple-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              + Agregar
            </button>
            <button @click="vcStockModo = 'quitar'; vcStockCant = 1"
              :class="['flex-1 py-2 transition-colors', vcStockModo === 'quitar' ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              − Quitar
            </button>
          </div>
          <!-- Info agregar -->
          <template v-if="vcStockModo === 'agregar'">
            <div class="bg-gray-50 rounded-lg px-3 py-2 text-xs space-y-0.5">
              <div class="flex justify-between text-gray-600">
                <span>Stock base del producto</span>
                <span class="font-semibold">{{ vcStockItem?.productoItem?.cantidad_disponible ?? 0 }}</span>
              </div>
              <div class="flex justify-between text-gray-600">
                <span>Sin asignar ({{ vcStockItem?.grupo?.tipo?.nombre }})</span>
                <span class="font-semibold" :class="vcStockSinAsignar > 0 ? 'text-green-700' : 'text-red-600'">{{ vcStockSinAsignar }}</span>
              </div>
              <div class="flex justify-between text-gray-600">
                <span>Ya asignadas a esta opción</span>
                <span class="font-semibold">{{ vcStockItem?.config?.stock_disponible ?? 0 }}</span>
              </div>
            </div>
            <p v-if="vcStockSinAsignar === 0" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">
              No hay unidades sin asignar. Agrega más stock base primero.
            </p>
          </template>
          <!-- Info quitar -->
          <div v-else class="bg-gray-50 rounded-lg px-3 py-2 text-xs space-y-0.5">
            <div class="flex justify-between text-gray-600">
              <span>Stock asignado a esta opción</span>
              <span class="font-semibold">{{ vcStockItem?.config?.stock_disponible ?? 0 }}</span>
            </div>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">
              Cantidad
              <span v-if="vcStockModo === 'agregar'" class="text-gray-400 font-normal">(máx {{ vcStockSinAsignar }})</span>
              <span v-else class="text-gray-400 font-normal">(máx {{ vcStockItem?.config?.stock_disponible ?? 0 }})</span>
            </label>
            <input v-numero="'entero'" v-model.number="vcStockCant" type="number" min="1"
              :max="vcStockModo === 'agregar' ? vcStockSinAsignar : (vcStockItem?.config?.stock_disponible ?? 0)"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
            <input v-model="vcStockMotivo" type="text"
              :placeholder="vcStockModo === 'agregar' ? 'Producción completada...' : 'Ajuste de inventario...'"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          </div>
          <p v-if="vcStockError" class="text-xs text-red-600">{{ vcStockError }}</p>
          <div class="flex gap-3">
            <button @click="vcStockModal = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="guardarVcStock"
              :disabled="vcStockLoad || (vcStockModo === 'agregar' ? vcStockSinAsignar === 0 : (vcStockItem?.config?.stock_disponible ?? 0) === 0)"
              :class="['flex-1 text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50', vcStockModo === 'agregar' ? 'bg-purple-600 hover:bg-purple-700' : 'bg-red-600 hover:bg-red-700']">
              {{ vcStockLoad ? 'Guardando...' : vcStockModo === 'agregar' ? 'Agregar' : 'Quitar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal Historial -->
    <Transition name="fade">
      <div v-if="mostrarHistorial" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarHistorial = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[80vh] flex flex-col">
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <div>
              <h3 class="text-lg font-bold text-gray-800">Historial fábrica</h3>
              <p class="text-xs text-gray-500 mt-0.5">{{ itemHistorial?.producto?.nombre }}</p>
            </div>
            <button @click="mostrarHistorial = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-2">
            <div v-if="loadMovimientos" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>
            <div v-else-if="movimientos.length === 0" class="text-sm text-gray-400 text-center py-8">Sin movimientos</div>
            <div v-else v-for="m in movimientos" :key="m.id" class="flex items-start gap-3 py-2 border-b border-gray-50 last:border-0">
              <span class="mt-0.5 text-xs font-bold px-2 py-0.5 rounded-full shrink-0"
                :class="m.tipo === 'entrada' ? 'bg-green-100 text-green-700' : m.tipo === 'salida' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'">
                {{ m.tipo === 'entrada' ? 'Entrada' : m.tipo === 'salida' ? 'Salida' : 'Reserva' }}
              </span>
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800">{{ m.cantidad }} unidad(es)</p>
                <p class="text-xs text-gray-500 truncate">{{ m.motivo ?? '—' }}</p>
                <p class="text-xs text-gray-400">{{ new Date(m.created_at).toLocaleString('es-CO', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) }}</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Quién lo tiene apartado: la misma hoja de Inventario -->
    <Transition name="fade">
      <div v-if="mostrarApartado" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarApartado = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[80vh] flex flex-col">
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <div class="min-w-0">
              <h3 class="text-lg font-bold text-gray-800">Reservado</h3>
              <p class="text-xs text-gray-500 mt-0.5 truncate">{{ apartadoDe?.nombre }} · Reserva</p>
            </div>
            <button @click="mostrarApartado = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-2">
            <div v-if="apartadoCargando" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>
            <div v-else-if="apartadoError" class="text-sm text-red-700 bg-red-50 border border-red-200 rounded-lg px-3 py-3">
              No se pudo cargar quién lo tiene reservado.
              <button type="button" @click="abrirApartado({ producto_id: apartadoDe.producto_id, producto: { nombre: apartadoDe.nombre }, cantidad_reservada: apartadoDe.en_pantalla })"
                      class="font-medium underline">Intentar otra vez</button>
            </div>
            <template v-else>
              <div v-if="!apartadoOrdenes.length && !apartadoSurtidos.length && apartadoActual === 0"
                   class="text-sm text-gray-400 text-center py-8">
                No hay nada reservado<span v-if="apartadoDe?.en_pantalla > 0"> (la tarjeta decía {{ apartadoDe.en_pantalla }}: ya se soltó)</span>
              </div>
              <!-- El contador dice más de lo que sostienen las órdenes y los surtidos. -->
              <div v-if="apartadoSinDueno > 0"
                   class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                De los {{ apartadoActual }} reservados, <span class="font-semibold">{{ apartadoSinDueno }}</span>
                no los sostiene ninguna orden ni surtido.
                <span v-if="auth.isSupervisor">Revísalo en Inventario → Descuadres.</span>
                <span v-else>Avísale a un supervisor.</span>
              </div>
              <FilasApartado
                :ordenes="apartadoOrdenes"
                :surtidos="apartadoSurtidos"
                :mostrar-tienda="false"
                @ir-orden="irAOrdenApartada"
              />
            </template>
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
