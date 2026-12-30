<script setup>
import Buscador from '@/components/common/Buscador.vue'
import AvisoFiltrosBusqueda from '@/components/common/AvisoFiltrosBusqueda.vue'
import { useBusquedaAmpliada } from '@/composables/useBusquedaAmpliada'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, onMounted, nextTick, watch } from 'vue'
import { getPromocionesVigentes } from '@/api/promociones'
import { promosDelProducto, textoRebaja } from '@/utils/promociones'
import { useFiltrosRecordados } from '@/composables/useFiltrosRecordados'
import { useRouter, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import {
  MagnifyingGlassIcon,
  ExclamationTriangleIcon,
  PlusIcon,
  PencilIcon,
  TrashIcon,
  CheckIcon,
  ArchiveBoxIcon,
  PhotoIcon,
  XMarkIcon,
  CheckCircleIcon,
  XCircleIcon,
  ChevronDownIcon,
  ChevronUpIcon,
  ChevronRightIcon,
  ArrowRightIcon,
  ArrowDownTrayIcon,
  ArrowsUpDownIcon,
  TagIcon,
  RectangleStackIcon,
  DocumentDuplicateIcon,
} from '@heroicons/vue/24/outline'
import { textoDelProducto, opcionesParaCopiar } from '@/utils/textoProducto'
import PromocionesModal from '@/components/inventario/PromocionesModal.vue'
import CategoriasModal from '@/components/inventario/CategoriasModal.vue'
import TipoQuitarDelProducto from '@/components/inventario/TipoQuitarDelProducto.vue'
import { exportarExcelHojas } from '@/utils/exportarExcel'
import { getInventario, getDetalleTarjetas, getDesgloseVariantes, getResumenCategoria, addStock, removeStock, getVariantes, crearVariante, addStockVariante, getMovimientos, getKardex, getReservas, getDescuadres, corregirDescuadre as postCorregirDescuadre, getVarianteUso, eliminarVariante } from '@/api/inventario'
import SurtidosPendientesPanel from '@/components/inventario/SurtidosPendientesPanel.vue'
import ModalVariantes from '@/components/inventario/ModalVariantes.vue'
import { getTrasladosPendientes, aceptarTraslado, rechazarTraslado } from '@/api/traslados'
import { useRealtime } from '@/composables/useRealtime'
import { TELAS_CATALOGO, marcasOrdenadas, tiposTelaDeM, coloresDeTela } from '@/data/telasCatalogo'
import { useTelaFotos } from '@/composables/useTelaFotos'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { useVisorFoto } from '@/composables/useVisorFoto'
import { useToast } from '@/composables/useToast'
import { getTiendas } from '@/api/ordenes'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import FilasApartado from '@/components/inventario/FilasApartado.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import api from '@/api'
import { comprimirImagen } from '@/utils/comprimirImagen'
import { pesos } from '@/utils/pesos'
import InputPesos from '@/components/common/InputPesos.vue'
import { piezasPorJuego, enJuegos, precioPieza } from '@/utils/juegos'
import { crearCola, conReintento } from '@/utils/colaPeticiones'
import { confirmar } from '@/composables/useConfirmar'
import { sinNombreEmpresa } from '@/utils/textosNegocio'
import FilaDesliza from '@/components/common/FilaDesliza.vue'

// Las telas y medidas de cada tarjeta se piden en fila, de a 4: todas a la vez
// (hasta 80 por página) hacían que el servidor respondiera 500 a muchas.
const colaTarjetas = crearCola(4)

const router = useRouter()
const route = useRoute()
const auth = useAuthStore()

// Fotos de tela (cargadas una sola vez, cacheadas y optimizadas)
const { cargarFotosTela, fotoDeTela } = useTelaFotos()
cargarFotosTela()

const CATEGORY_LABELS = {
  'cajoneros':       'Cajoneros',
  'camas':           'Camas',
  'colchones':       'Colchones',
  'comedores':       'Bases comedor',
  'cunas':           'Cunas',
  'Electrica':       'Eléctrica',
  'escritorios':     'Escritorios',
  'mesas_aux':       'Mesas aux.',
  'mesas_centro':    'Mesas centro',
  'mesas_noche':     'Mesas noche',
  'mesas_tv':        'Mesas TV',
  'Puff':            'Puff',
  'Reloj':           'Relojes',
  'sillas_aux':      'Sillas de sala',
  'sillas_barra':    'Sillas de barra',
  'sillas_comedor':  'Sillas comedor',
  'sofa_camas':      'Sofacamas',
  'sofas':           'Sofás',
  'sofas_modulares': 'Modulares',
}

const tiendas = ref([])
const tiendaId = ref(auth.usuario?.tienda_default_id ?? '')
const inventario = ref([])
const busqueda = ref('')
const categoriaFiltro = ref('')
const ordenInv        = ref('stock_desc')
const existenciaInv   = ref('')
useFiltrosRecordados('inventario', { tiendaId, busqueda, categoriaFiltro, ordenInv, existenciaInv })

// Lo que está en promoción hoy en la tienda que se mira (en "todas" no se
// marca: cada tienda tiene las suyas).
const promosTienda = ref([])
async function cargarPromosTienda() {
  const id = tiendaId.value
  if (!id || id === 'todas') { promosTienda.value = []; return }
  try {
    const { data } = await getPromocionesVigentes(id)
    if (id === tiendaId.value) promosTienda.value = data ?? []
  } catch { promosTienda.value = [] }
}
watch(tiendaId, cargarPromosTienda, { immediate: true })

// ── Ordenar y filtrar por existencias ────────────────────────────────────────
const ORDENES_INV = [
  { valor: 'stock_desc',  corto: 'Más stock',      largo: 'Más stock primero' },
  { valor: 'stock_asc',   corto: 'Menos stock',    largo: 'Menos stock primero' },
  { valor: 'libre_desc',  corto: 'Más disponible', largo: 'Más disponible (sin apartados)' },
  { valor: 'nombre_asc',  corto: 'A → Z',          largo: 'Nombre A → Z' },
  { valor: 'nombre_desc', corto: 'Z → A',          largo: 'Nombre Z → A' },
  { valor: 'precio_desc', corto: 'Mayor precio',   largo: 'Precio: mayor a menor' },
  { valor: 'precio_asc',  corto: 'Menor precio',   largo: 'Precio: menor a mayor' },
]
const ordenAbierto = ref(false)
const ordenActual  = computed(() => ORDENES_INV.find(o => o.valor === ordenInv.value) ?? ORDENES_INV[0])

// "Bajo mínimo" solo en una tienda: el mínimo es de cada tienda.
const EXISTENCIAS_INV = computed(() => [
  { valor: '',          texto: 'Todo' },
  { valor: 'con_stock', texto: 'Con stock' },
  { valor: 'agotados',  texto: 'Agotados' },
  ...(tiendaId.value === 'todas' ? [] : [{ valor: 'bajo_minimo', texto: 'Bajo mínimo' }]),
])

const filtrosInv = (sinFiltros = false) => ({ orden: ordenInv.value, existencia: sinFiltros ? '' : existenciaInv.value })

// La tienda no va aquí: en cualquiera salen todos los productos, con lo que haya
// de cada uno. Lo que esconde es la categoría y la existencia.
const filtrosPuestos = computed(() => [
  categoriaFiltro.value && (CATEGORY_LABELS[categoriaFiltro.value] ?? categoriaFiltro.value),
  existenciaInv.value && EXISTENCIAS_INV.value.find(e => e.valor === existenciaInv.value)?.texto,
].filter(Boolean))
const { ampliada, pedir } = useBusquedaAmpliada(busqueda, filtrosPuestos)

/** Quita los filtros y deja lo que se está buscando. */
function buscarEnTodo() {
  existenciaInv.value = ''
  seleccionarCategoria('')
}

function elegirOrden(valor) {
  ordenAbierto.value = false
  if (ordenInv.value === valor) return
  ordenInv.value = valor
  cargarInventario(true)
}

function elegirExistencia(valor) {
  if (existenciaInv.value === valor) return
  existenciaInv.value = valor
  cargarInventario(true)
}

function limpiarFiltrosInv() {
  ordenInv.value      = 'stock_desc'
  existenciaInv.value = ''
  cargarInventario(true)
}
const copiado = ref(false)

/**
 * El link público de la sección que se está viendo.
 *
 * La categoría se guarda como "sillas_comedor" o "Reloj"; en la dirección va
 * en minúsculas y con guiones, y el backend la compara igual sin importar cómo
 * esté escrita.
 */
function linkSeccion(cat) {
  const slug = String(cat)
    .normalize('NFD').replace(/[̀-ͯ]/g, '')   // fuera las tildes
    .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')
  return `${window.location.origin}/catalogo/${slug}`
}

// Copiar y compartir van en botones distintos. Antes "Copiar link" abría
// primero el menú de compartir del sistema: en Windows (y en algunos
// celulares) ese menú se abre y se cierra solo, y para cuando se intentaba
// copiar el navegador ya no dejaba —el permiso del clic se gastó abriendo
// el menú—. No se copiaba nada.
const puedeCompartir = typeof navigator !== 'undefined' && typeof navigator.share === 'function'
  && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)

async function compartirSeccion() {
  const url = linkSeccion(categoriaFiltro.value)
  const nombre = CATEGORY_LABELS[categoriaFiltro.value] ?? categoriaFiltro.value
  try {
    await navigator.share({ title: nombre, url })
  } catch { /* lo cerró: no pasa nada */ }
}

/** Copia sin pasar por el portapapeles moderno, para navegadores que no lo dejan. */
function copiarALaAntigua(texto) {
  const area = document.createElement('textarea')
  area.value = texto
  area.setAttribute('readonly', '')
  area.style.position = 'fixed'
  area.style.opacity = '0'
  document.body.appendChild(area)
  area.select()
  let ok = false
  try { ok = document.execCommand('copy') } catch { ok = false }
  document.body.removeChild(area)
  return ok
}

async function copiarLinkSeccion() {
  const url = linkSeccion(categoriaFiltro.value)
  let ok = false
  try {
    await navigator.clipboard.writeText(url)
    ok = true
  } catch {
    ok = copiarALaAntigua(url)
  }
  if (ok) {
    copiado.value = true
    toast.success('Link copiado')
    setTimeout(() => { copiado.value = false }, 2000)
  } else {
    toast.error('No se pudo copiar solo. Selecciona el link que sale debajo y cópialo.')
  }
}

/**
 * Copiar de la tarjeta: el producto listo para pegarle al cliente por
 * WhatsApp cuando pregunta por él (utils/textoProducto.js dice qué lleva).
 * La promoción es la de la tienda que se está mirando, la misma que marca la
 * pastilla 🏷️; en "Todas las tiendas" no se copia ninguna, porque cada tienda
 * tiene las suyas y el cliente compraría en una sola.
 */
const productoCopiado = ref(null)
// Si el producto tiene versiones con precio, antes de copiar se pregunta
// cuál precio va: el general, una versión o todo (usuario, 2026-11-14).
const eligiendoCopia = ref(null) // { item, opciones }

function datosParaCopiar(item) {
  const pid = item.producto_id
  return {
    producto:  { ...item.producto, id: pid },
    grupos:    vcConfigsCard.value[pid] ?? [],
    variantes: (esTapizado(item) || esTalla(item)) ? (variantesData.value[pid] ?? []) : [],
    esTalla:   esTalla(item),
  }
}

async function copiarProducto(item) {
  const pid = item.producto_id
  // Lo normal es que la tarjeta ya tenga sus medidas y telas; si todavía no
  // llegaron, se esperan para no copiar el producto a medias.
  if (vcConfigsCard.value[pid] === undefined) await cargarVCConfigsCard(item)
  if ((esTapizado(item) || esTalla(item)) && variantesData.value[pid] === undefined) await cargarVariantes(item)

  const opciones = opcionesParaCopiar(datosParaCopiar(item))
  if (opciones.preguntar) {
    eligiendoCopia.value = { item, opciones }
    return
  }
  await copiarTextoDe(item, 'general')
}

/** Copia con lo que se escogió; se llama desde el toque (el portapapeles lo pide). */
async function copiarTextoDe(item, eleccion) {
  const pid = item.producto_id
  eligiendoCopia.value = null
  const texto = textoDelProducto({ ...datosParaCopiar(item), promos: promosTienda.value, eleccion })

  let ok = false
  try {
    await navigator.clipboard.writeText(texto)
    ok = true
  } catch {
    ok = copiarALaAntigua(texto)
  }
  if (ok) {
    productoCopiado.value = pid
    toast.success('Copiado: pégalo en el chat del cliente')
    setTimeout(() => { if (productoCopiado.value === pid) productoCopiado.value = null }, 2000)
  } else {
    toast.error('No se pudo copiar. Intenta otra vez.')
  }
}
const categoriasDisponibles = ref([])
const loading = ref(!!auth.usuario?.tienda_default_id)
const currentPage = ref(1)
const lastPage = ref(1)
const tieneMas = ref(false)
const loadingMore = ref(false)
const exportando = ref(false)
const mostrarGestionar = ref(false)
const itemGestionar = ref(null)
const mostrarAgregarStock = ref(false)

const nuevoStock = ref(0)
const stockMotivo = ref('')
const nuevoPrecio = ref(0)
const gestionError = ref('')
const gestionLoading = ref(false)
const stockError = ref('')
const stockLoading = ref(false)

const quitarStockCant   = ref(0)
const quitarStockMotivo = ref('')
const quitarStockError  = ref('')
const quitarStockLoad   = ref(false)

/**
 * Cuánto del stock base está "comprometido" con una tela u opción concreta:
 * el mismo máximo que valida el servidor (no se suman los dos ejes, cada uno
 * es un reparto distinto del mismo total). Se muestra ANTES de intentar
 * quitar, para no dejar que el mensaje de error sea la primera noticia.
 */
const quitarStockAsignado = computed(() => {
  if (!itemGestionar.value) return 0
  const pid = itemGestionar.value.producto_id
  const asignadoVariantes = (variantesData.value[pid] ?? [])
    .reduce((s, v) => s + (v.stock_disponible ?? 0), 0)
  const asignadoConfigs = (vcConfigsCard.value[pid] ?? [])
    .reduce((s, g) => s + g.items.reduce((s2, it) => s2 + (it.stock_disponible ?? 0), 0), 0)
  return Math.max(asignadoVariantes, asignadoConfigs)
})

const quitarStockMax = computed(() => {
  if (!itemGestionar.value) return 0
  return Math.max(0, (itemGestionar.value.cantidad_disponible ?? 0) - quitarStockAsignado.value)
})

const eliminarConfirm  = ref(false)
const eliminarLoading  = ref(false)

// ── Variantes personalizadas por producto ────────────────────────────────────
const vcTiposAsignados  = ref([])
const vcTodosLosTipos   = ref([])
const vcCargando        = ref(false)
const vcAddTipoId       = ref('')
const vcPendingOpciones = ref([])
const vcPrecios         = ref({})
const vcGuardando       = ref({})
const vcOpcionesAgregadas = ref({}) // { tipoId: [{ opcion_id, opcion_nombre }] }
const vcBusqueda          = ref('')

function vcNormalizar(txt) {
  return (txt ?? '').toString().normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
}

// Coincide si lo buscado está en el nombre de la opción o del tipo.
function vcCoincide(nombre, grupoNombre = '') {
  const q = vcNormalizar(vcBusqueda.value.trim())
  return !q || vcNormalizar(nombre).includes(q) || vcNormalizar(grupoNombre).includes(q)
}

// El buscador solo aparece cuando la lista ya es larga.
const vcTotalOpciones = computed(() =>
  vcTiposAsignados.value.reduce((s, g) => s + g.items.length, 0))

const vcGruposVisibles = computed(() => vcTiposAsignados.value.filter(g =>
  vcCoincide(g.tipo.nombre) ||
  g.items.some(i => vcCoincide(i.opcion_nombre)) ||
  (vcOpcionesAgregadas.value[g.tipo_variante_id] ?? []).some(o => vcCoincide(o.opcion_nombre)) ||
  vcOpcFaltantesGrupo(g).some(o => vcCoincide(o.nombre))))

// Hay algo sin guardar en el grupo: un precio distinto o una opción nueva.
function vcGrupoCambiado(grupo) {
  const tipoId = grupo.tipo_variante_id
  if ((vcOpcionesAgregadas.value[tipoId] ?? []).length) return true
  const precios = vcPrecios.value[tipoId] ?? {}
  return grupo.items.some(i => Number(precios[i.opcion_id] ?? 0) !== Number(i.precio_adicional ?? 0))
}

function vcSetPrecio(tipoId, opcionId, valor) {
  vcPrecios.value[tipoId] = { ...vcPrecios.value[tipoId], [opcionId]: Number(valor) || 0 }
}

/**
 * En cuánto se vende esa versión. El valor de la opción es su precio
 * completo, no un recargo: así lo cobran Nueva orden y Editar orden desde
 * 8be6205 (y así lo dice Elena). En 0, cuesta lo mismo que el producto.
 * Aquí decía "base + valor" y "+$": la cama de 1.40 a $1.800.000 salía
 * "se vende en $3.300.000" y se cobraba $1.800.000.
 */
function vcPrecioFinal(tipoId, opcionId) {
  const base  = Number(itemGestionar.value?.producto?.precio_base ?? 0)
  const propio = Number(vcPrecios.value[tipoId]?.[opcionId] ?? 0)
  return propio > 0 ? propio : base
}

// ── Renombrar una opción desde gestionar ─────────────────────────────────────
// La opción es del catálogo de variantes, no del producto: el nombre nuevo
// sale en todos los productos que la usan. Las órdenes ya hechas no cambian.
const vcEdicion        = ref(null)   // { opcionId, nombre, original }
const vcEdicionLoading = ref(false)
const vcEdicionInput   = ref(null)
const fijarVcEdicionInput = el => { if (el) vcEdicionInput.value = el }

function vcEditarOpcion(item) {
  vcEdicion.value = { opcionId: item.opcion_id, nombre: item.opcion_nombre, original: item.opcion_nombre }
  nextTick(() => { vcEdicionInput.value?.focus(); vcEdicionInput.value?.select() })
}

async function vcGuardarNombreOpcion() {
  const e = vcEdicion.value
  if (!e || vcEdicionLoading.value) return
  const nombre = e.nombre.trim()
  if (!nombre || nombre === e.original) { vcEdicion.value = null; return }

  vcEdicionLoading.value = true
  try {
    await api.patch(`/tipos-variante/opciones/${e.opcionId}`, { nombre })
    // Las tarjetas de otros productos ya cargadas también la muestran.
    for (const grupos of Object.values(vcConfigsCard.value)) {
      for (const g of grupos ?? []) {
        for (const it of g.items ?? []) if (it.opcion_id === e.opcionId) it.opcion_nombre = nombre
      }
    }
    vcEdicion.value = null
    toast.success('Nombre actualizado.')
    await cargarVarConfigs()
  } catch (err) {
    toast.error(err.response?.data?.errors?.nombre?.[0] ?? err.response?.data?.message ?? 'No se pudo renombrar.')
  } finally {
    vcEdicionLoading.value = false
  }
}

const vcTipoNuevo = computed(() => vcTodosLosTipos.value.find(t => t.id == vcAddTipoId.value))

const vcStockModal    = ref(false)
const vcStockItem     = ref(null)   // { config: item, grupo }
const vcStockBaseItem = ref(null)   // inventario item (tiene cantidad_disponible)
const vcStockCant     = ref(1)
const vcStockMotivo   = ref('')
const vcStockLoad     = ref(false)
const vcStockError    = ref('')
const vcStockModo     = ref('agregar')  // 'agregar' | 'quitar'

const vcStockSinAsignar = computed(() => {
  if (!vcStockItem.value || !vcStockBaseItem.value) return 0
  const { grupo } = vcStockItem.value
  const baseStock = vcStockBaseItem.value.cantidad_disponible ?? 0
  const totalTipo = grupo.items.reduce((s, it) => s + (it.stock_disponible ?? 0), 0)
  return Math.max(0, baseStock - totalTipo)
})

// ── Variantes personalizadas en tarjeta de inventario ─────────────────────────
const vcConfigsCard        = ref({})   // { producto_id: grupos[] }
const vcConfigsCardCargando = ref({}) // { producto_id: bool }


// ── Cambiar nombre / descripción desde gestionar ─────────────────────────────
const gestionNombre        = ref('')
const gestionDescripcion   = ref('')
const gestionMedidas       = ref('')
const gestionMaterial      = ref('')
const gestionCategoria     = ref('')
const gestionCategoriaCustom = ref('')
const gestionInfoLoading   = ref(false)
const gestionInfoError     = ref('')

async function guardarNombreDescripcion() {
  gestionInfoError.value = ''
  if (!gestionNombre.value.trim()) {
    gestionInfoError.value = 'El nombre no puede estar vacío.'
    return
  }
  gestionInfoLoading.value = true
  try {
    const catFinal = gestionCategoria.value === '__nueva__'
      ? gestionCategoriaCustom.value.trim() || null
      : gestionCategoria.value.trim() || null
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, {
      nombre:      gestionNombre.value.trim(),
      descripcion: gestionDescripcion.value.trim() || null,
      medidas:     gestionMedidas.value.trim() || null,
      material:    gestionMaterial.value.trim() || null,
      categoria:   catFinal,
    })
    if (itemGestionar.value.producto) {
      itemGestionar.value.producto.nombre      = gestionNombre.value.trim()
      itemGestionar.value.producto.descripcion = gestionDescripcion.value.trim() || null
      itemGestionar.value.producto.medidas     = gestionMedidas.value.trim() || null
      itemGestionar.value.producto.material    = gestionMaterial.value.trim() || null
      itemGestionar.value.producto.categoria   = catFinal
    }
    const idx = inventario.value.findIndex(i => i.producto_id === itemGestionar.value.producto_id)
    if (idx !== -1 && inventario.value[idx].producto) {
      inventario.value[idx].producto.nombre    = gestionNombre.value.trim()
      inventario.value[idx].producto.categoria = catFinal
    }
    if (catFinal && !categoriasDisponibles.value.includes(catFinal)) {
      categoriasDisponibles.value = [...categoriasDisponibles.value, catFinal].sort()
    }
    toast.success('Información guardada.')
  } catch (e) {
    gestionInfoError.value = e.response?.data?.message ?? 'Error al guardar.'
  } finally {
    gestionInfoLoading.value = false
  }
}

// ── Cambiar foto desde gestionar ──────────────────────────────────────────────
const gestionFotoFile       = ref(null)
const gestionFotoPreviewUrl = ref('')
const gestionFotoInput      = ref(null)
const gestionFotoLoading    = ref(false)
const gestionFotoError      = ref('')

// Segunda foto
const gestionFoto2File       = ref(null)
const gestionFoto2PreviewUrl = ref('')
const gestionFoto2Input      = ref(null)
const gestionFoto2Loading    = ref(false)
const gestionFoto2Error      = ref('')

function onGestionFotoChange(e) {
  const file = e.target.files[0]
  if (!file) return
  if (gestionFotoPreviewUrl.value) URL.revokeObjectURL(gestionFotoPreviewUrl.value)
  gestionFotoFile.value = file
  gestionFotoPreviewUrl.value = URL.createObjectURL(file)
}

function quitarGestionFoto() {
  if (gestionFotoPreviewUrl.value) URL.revokeObjectURL(gestionFotoPreviewUrl.value)
  gestionFotoFile.value = null
  gestionFotoPreviewUrl.value = ''
  if (gestionFotoInput.value) gestionFotoInput.value.value = ''
}

function onGestionFoto2Change(e) {
  const file = e.target.files[0]
  if (!file) return
  if (gestionFoto2PreviewUrl.value) URL.revokeObjectURL(gestionFoto2PreviewUrl.value)
  gestionFoto2File.value = file
  gestionFoto2PreviewUrl.value = URL.createObjectURL(file)
}

function quitarGestionFoto2() {
  if (gestionFoto2PreviewUrl.value) URL.revokeObjectURL(gestionFoto2PreviewUrl.value)
  gestionFoto2File.value = null
  gestionFoto2PreviewUrl.value = ''
  if (gestionFoto2Input.value) gestionFoto2Input.value.value = ''
}

async function guardarFoto2Producto() {
  gestionFoto2Error.value = ''
  gestionFoto2Loading.value = true
  try {
    const fd = new FormData()
    fd.append('foto', await comprimirImagen(gestionFoto2File.value), 'producto.jpg')
    const { data: upload } = await api.post('/upload/foto', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, { foto_url_2: upload.url })
    if (itemGestionar.value.producto) itemGestionar.value.producto.foto_url_2 = upload.url
    quitarGestionFoto2()
    toast.success('Segunda foto actualizada.')
    await cargarInventario(true)
  } catch (e) {
    gestionFoto2Error.value = e.response?.data?.message ?? 'Error al subir la foto.'
  } finally {
    gestionFoto2Loading.value = false
  }
}

// Antes la segunda foto solo se podía cambiar, no quitar: si era de otro
// producto, Elena la seguía mandando al cliente.
async function borrarFoto2Producto() {
  if (!await confirmar('¿Quitar la foto adicional? Elena dejará de mandarla.', { boton: 'Quitar foto', tono: 'peligro' })) return
  gestionFoto2Error.value = ''
  gestionFoto2Loading.value = true
  try {
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, { foto_url_2: null })
    if (itemGestionar.value.producto) itemGestionar.value.producto.foto_url_2 = null
    toast.success('Foto adicional quitada.')
    await cargarInventario(true)
  } catch (e) {
    gestionFoto2Error.value = e.response?.data?.message ?? 'No se pudo quitar la foto.'
  } finally {
    gestionFoto2Loading.value = false
  }
}

async function guardarFotoProducto() {
  gestionFotoError.value = ''
  gestionFotoLoading.value = true
  try {
    const fd = new FormData()
    fd.append('foto', await comprimirImagen(gestionFotoFile.value), 'producto.jpg')
    const { data: upload } = await api.post('/upload/foto', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, { foto_url: upload.url })
    if (itemGestionar.value.producto) itemGestionar.value.producto.foto_url = upload.url
    quitarGestionFoto()
    toast.success('Foto actualizada.')
    await cargarInventario(true)
  } catch (e) {
    gestionFotoError.value = e.response?.data?.message ?? 'Error al subir la foto.'
  } finally {
    gestionFotoLoading.value = false
  }
}

const mostrarHistorial = ref(false)
const itemHistorial = ref(null)
const movimientos = ref([])
const movimientosLoading = ref(false)

// ── Quién tiene reservado cada unidad ───────────────────────────────────────
// El número de la tarjeta ("Reservado: 3") no dice de quién son esas 3
// unidades. Este modal reconstruye la lista: orden, tienda, vendedor y cliente.
const mostrarReservas = ref(false)
const itemReservas = ref(null)
const reservas = ref([])
// Surtidos de la fábrica que esperan respuesta: también apartan (solo en la fábrica).
const surtidosApartan = ref([])
// Hay alguien que lo sostiene (una orden o un surtido).
const hayQuienLoAparte = computed(() => reservas.value.length > 0 || surtidosApartan.value.length > 0)
const reservasLoading = ref(false)

/**
 * @param item        La tarjeta del producto (trae producto_id y nombre).
 * @param tiendaId    Si se abrió desde el desglose de UNA tienda, solo esa.
 *                     Si se abrió desde el total (que puede sumar varias
 *                     tiendas en la vista "todas"), null: salen todas.
 * @param tiendaNombre Solo para el título del modal.
 * @param tiendaNombre Solo para el título del modal.
 */
async function abrirReservas(item, tiendaId = null, tiendaNombre = null, reservadoEnPantalla = 0) {
  // tienda_id va aparte de tiendaId: solo se guarda cuando de verdad se sabe
  // cuál es (una tienda puntual) — con el total global (tiendaId null en
  // vista "todas") no hay una sola tienda a la que corregirle el contador.
  itemReservas.value = {
    producto_id: item.producto_id, producto_nombre: item.producto?.nombre,
    tienda_id: tiendaId, tienda_nombre: tiendaNombre,
    reservado_actual: 0, reservado_variantes: 0, por_tienda: [], detalle_limitado: false,
    entregas_sin_descontar: [], sabe_de_entregas: false, error_consulta: null,
    // Lo que decía la tarjeta cuando se pulsó. Si el inventario ya dice otra
    // cosa, hay que decirlo: si no, la pantalla afirma "no hay nada apartado"
    // con un 1 dibujado justo detrás y no hay forma de entender cuál manda.
    reservado_en_pantalla: Number(reservadoEnPantalla) || 0,
  }
  reservas.value = []
  surtidosApartan.value = []
  reservasLoading.value = true
  mostrarReservas.value = true
  try {
    const { data } = await getReservas(item.producto_id, tiendaId)
    reservas.value = data.ordenes ?? []
    surtidosApartan.value = data.surtidos ?? []
    // El contador fresco que devuelve el backend — NO el que tenía la
    // tarjeta cacheada. Si un borrador se acaba de liberar, la tarjeta
    // puede decir "1" cuando ya es 0, y no queremos gritar "descuadre".
    itemReservas.value.reservado_actual = data.reservado_actual ?? 0
    // Dónde está apartado y si lo de arriba es solo una parte: un vendedor
    // ve el número de cualquier tienda (el mismo de la tarjeta) pero el
    // detalle solo de la suya. Sin esto, el modal daba a entender que no
    // había nada apartado cuando lo que pasaba es que no era suyo.
    itemReservas.value.reservado_variantes = data.reservado_variantes ?? 0
    itemReservas.value.por_tienda          = data.por_tienda ?? []
    itemReservas.value.detalle_limitado    = !! data.detalle_limitado
    // Si la unidad ya se la llevó el cliente, "En tienda" también está de más
    // y eso cambia qué hay que corregir. Antes había que ir a buscarlo al
    // panel de descuadres entre todo el catálogo.
    itemReservas.value.entregas_sin_descontar = data.entregas_sin_descontar ?? []
    // Vercel publica la pantalla en segundos y Render tarda unos minutos, así
    // que hay un rato en que esta pantalla nueva le pregunta a la API vieja.
    // Sin esto, en ese rato afirmaba "ninguna orden entregada quedó sin
    // descontar" sin que nadie lo hubiera comprobado.
    itemReservas.value.sabe_de_entregas = Array.isArray(data.entregas_sin_descontar)
    // Y la pregunta de la que depende TODO lo que dice este modal: ¿la
    // respuesta habla de la tienda que se preguntó? La API vieja contestaba
    // siempre con la tienda de quien mira, sin avisar, así que un cero suyo
    // podía ser un dos de otra tienda. La API nueva lo dice (`detalle_limitado`).
    // Mientras no lo diga, este modal no puede concluir nada del contador.
    // `responde_por_tienda` es la señal explícita de que la respuesta sabe de
    // qué tienda habla. Se mira también `detalle_limitado` porque las
    // primeras versiones de la API nueva no mandaban la señal todavía.
    itemReservas.value.respuesta_fiable = data.responde_por_tienda === true
      || data.detalle_limitado !== undefined
    // El servidor atrapó un error suyo y lo manda para que se pueda leer aquí
    // mismo. Sin esto, un 500 en producción no dejaba ni rastro visible.
    itemReservas.value.error_interno = data.error_interno ?? null
  } catch (e) {
    // Que la consulta falle y que conteste una API vieja son dos problemas
    // distintos y se arreglan distinto, pero dejaban el mismo hueco en
    // pantalla. Aquí se separan: sin esto había que adivinar cuál era.
    itemReservas.value.error_consulta = e.response?.status
      ? `el servidor respondió con un error (${e.response.status})`
      : 'no se pudo hablar con el servidor'
    reservas.value = []
  } finally {
    reservasLoading.value = false
  }
}

/**
 * Lo que dice el motivo aparte de nombrar la orden.
 *
 * El número de la orden se pinta aparte (y se puede abrir), así que aquí se
 * quita la parte que lo nombraba: de "Entrega orden #12 — mostrador" queda
 * "Entrega — mostrador", y con la referencia delante se lee
 * "#4300 Entrega — mostrador".
 */
function textoSinLaOrden(motivo) {
  return String(motivo ?? '')
    .replace(/^(Orden|Entrega orden|Edición orden|Cancelación orden|Entrega revertida orden|Borrador eliminado \(orden interna)\s+#\d+\)?/u,
      (_, prefijo) => prefijo === 'Orden' ? '' : prefijo.replace(/\s*\(?orden( interna)?$/u, ''))
    .replace(/^\s*[—:-]\s*/u, ' — ')
    .trim() || ''
}

/**
 * Cuánto del "Apartado" no lo sostiene ninguna orden.
 *
 * El caso que no se veía: el contador dice 3, las órdenes sostienen 2 y la
 * pantalla mostraba las dos sin decir que sobraba una. Solo tiene sentido
 * cuando la lista y el contador hablan de lo mismo — si a un vendedor se le
 * recortó el detalle a su tienda, no son comparables.
 */
const apartadoSinOrden = computed(() => {
  const i = itemReservas.value
  if (!i || i.detalle_limitado) return 0
  const sostenido = [...reservas.value, ...surtidosApartan.value].reduce((s, r) => s + (Number(r.cantidad) || 0), 0)
  return Math.max(0, (Number(i.reservado_actual) || 0) - sostenido)
})

function irAOrdenReservada(r) {
  mostrarReservas.value = false
  router.push({ name: 'orden-detalle', params: { id: r.orden_id } })
}

// ── Auditoría de descuadres (solo supervisor) ───────────────────────────────
// Dos formas distintas de que el inventario mienta, y no se corrigen igual:
//  - `reservados`: el contador de Reservado no tiene ninguna orden real
//    detrás (se canceló, se borró...). La unidad nunca salió de la tienda —
//    se suelta el número, sin tocar cuánto hay.
//  - `entregasSinDescontar`: la orden SÍ se entregó, pero el paso que
//    descuenta inventario nunca corrió. La unidad SÍ salió de verdad — se
//    bajan Disponible y Reservado juntos, completando la entrega.
const mostrarDescuadres = ref(false)
const descuadresReservados = ref([])
const descuadresVariante = ref([])
const descuadresEntregas = ref([])
const descuadresLoading = ref(false)

async function abrirDescuadres() {
  descuadresReservados.value = []
  descuadresVariante.value = []
  descuadresEntregas.value = []
  descuadresLoading.value = true
  mostrarDescuadres.value = true
  try {
    const { data } = await getDescuadres()
    descuadresReservados.value = data.reservados ?? []
    descuadresVariante.value = data.reservados_variante ?? []
    descuadresEntregas.value = data.entregas_sin_descontar ?? []
  } catch {
    descuadresReservados.value = []
    descuadresVariante.value = []
    descuadresEntregas.value = []
  } finally {
    descuadresLoading.value = false
  }
}

const totalDescuadres = computed(() => descuadresReservados.value.length + descuadresVariante.value.length + descuadresEntregas.value.length)

const corrigiendoDescuadre = ref(false)

/** Qué va a pasar exactamente si se corrigen todos, dicho antes de hacerlo. */
function textoConfirmarTodos() {
  const apartados = descuadresReservados.value.length + descuadresVariante.value.length
  const entregas  = descuadresEntregas.value
  const unidades  = entregas.reduce((s, e) => s + (Number(e.cantidad_pendiente) || 0), 0)

  const lineas = []
  if (apartados) {
    lineas.push(`• Soltar ${apartados} apartado(s) que ninguna orden sostiene.`,
                '  Esto NO cambia lo que hay en tienda: solo recalcula el número.')
  }
  if (entregas.length) {
    lineas.push(
      `• Descontar ${unidades} unidad(es) de "En tienda" en ${entregas.length} producto(s):`,
      ...entregas.slice(0, 6).map(e => `    ${e.producto_nombre} · ${e.tienda_nombre}: ${e.disponible_actual} → ${e.disponible_despues}`),
      ...(entregas.length > 6 ? [`    …y ${entregas.length - 6} más`] : []),
      '  Esto SÍ cambia el stock: son órdenes ya entregadas que nunca descontaron.',
    )
  }
  return `Se va a hacer esto:\n\n${lineas.join('\n')}\n\n¿Seguir?`
}

/**
 * @param d    La fila a corregir. `null` cuando se corrigen todos.
 * @param tipo 'reservado' (solo suelta el contador) o 'entrega' (baja
 *             Disponible y Reservado juntos). Se ignora si `d` es null.
 */
async function corregirDescuadre(d = null, tipo = 'reservado') {
  if (corrigiendoDescuadre.value) return

  // "Corregir todos" no es una sola cosa: soltar un apartado no cambia lo que
  // hay en la tienda (el contador se recalcula desde las órdenes y se puede
  // volver a calcular cuando sea), pero completar una entrega que no descontó
  // SÍ baja el stock físico. Se dice cuántas unidades y de qué antes de
  // tocarlo — pulsar un botón no puede ser la única forma de enterarse.
  if (! d && ! await confirmar(textoConfirmarTodos(), { titulo: '¿Corregir todos?', boton: 'Corregir todos', tono: 'aviso' })) return

  corrigiendoDescuadre.value = true
  try {
    // La variante se identifica por variante_id, no por producto_id.
    const payload = !d ? { todos: true }
      : tipo === 'reservado_variante' ? { tipo, variante_id: d.variante_id, tienda_id: d.tienda_id }
      : { tipo, producto_id: d.producto_id, tienda_id: d.tienda_id }
    await postCorregirDescuadre(payload)
    toast.success(d ? 'Corregido.' : 'Todos los descuadres se corrigieron.')
    await abrirDescuadres() // recarga la lista — ya sin lo que se acaba de corregir
    await cargarInventario(true) // el número de la tarjeta que se estaba viendo también cambió
  } catch (e) {
    if (e.response?.status === 422) {
      // Ya no había descuadre (se resolvió solo entre que se cargó la lista
      // y el clic). Solo recargar, sin marcarlo como error.
      toast.success('Ese ya estaba corregido.')
      await abrirDescuadres()
      await cargarInventario(true)
    } else {
      toast.error(e.response?.data?.message ?? 'No se pudo corregir.')
    }
  } finally {
    corrigiendoDescuadre.value = false
  }
}

/**
 * Desde el aviso de descuadre en el modal de "Reservado": corrige SOLO el
 * contador (nunca sabemos aquí si además hay una entrega sin descontar —
 * eso solo lo dice el panel completo de "Descuadres").
 */
async function corregirDesdeReservas() {
  if (!itemReservas.value || corrigiendoDescuadre.value) return
  corrigiendoDescuadre.value = true
  try {
    await postCorregirDescuadre({ tipo: 'reservado', producto_id: itemReservas.value.producto_id, tienda_id: itemReservas.value.tienda_id })
    toast.success('Corregido.')
    mostrarReservas.value = false
    await cargarInventario(true)
  } catch (e) {
    // 422 = "ya no tiene descuadre": el número que veía la tarjeta estaba
    // viejo (un borrador se liberó, etc.) y ya está bien. No es un error —
    // solo hay que refrescar para que se vea el número real.
    if (e.response?.status === 422) {
      toast.success('Ese número ya estaba bien — la tarjeta estaba desactualizada.')
      mostrarReservas.value = false
      await cargarInventario(true)
    } else {
      toast.error(e.response?.data?.message ?? 'No se pudo corregir.')
    }
  } finally {
    corrigiendoDescuadre.value = false
  }
}

// Visor único: foto en grande con Descargar (JPG) y Compartir.
const { abrirFoto } = useVisorFoto()
function verFoto(producto) {
  abrirFoto([producto?.foto_url, producto?.foto_url_2], { nombre: producto?.nombre, detalle: producto?.categoria })
}

// ── Kardex (auditoría ERP 2026-12-21) ─────────────────────────────────────────
// El libro del stock: cada entrada, salida y apartado con el saldo que dejó, el
// documento y quién. Va en la misma hoja del historial, en su propia pestaña.
const vistaHistorial = ref('movimientos')
const kardex = ref({ data: [], cuadra: true, total: 0 })
const kardexCargando = ref(false)
const kardexFiltro = ref({ nivel: 'producto', campo: 'disponible' })
const NIVELES_KARDEX = [
  { valor: 'producto', label: 'Producto' },
  { valor: 'variante', label: 'Telas' },
  { valor: 'medida', label: 'Medidas' },
]
const TIPO_KARDEX = {
  saldo_inicial: { label: 'Saldo inicial', clase: 'bg-gray-100 text-gray-600' },
  entrada:   { label: 'Entrada',   clase: 'bg-green-100 text-green-700' },
  salida:    { label: 'Salida',    clase: 'bg-red-100 text-red-700' },
  apartado:  { label: 'Apartado',  clase: 'bg-amber-100 text-amber-700' },
  soltado:   { label: 'Soltado',   clase: 'bg-blue-100 text-blue-700' },
  descuadre: { label: 'Descuadre', clase: 'bg-red-100 text-red-700' },
}
const DOCUMENTO_KARDEX = {
  orden: 'Orden', cotizacion: 'Cotización', surtido: 'Surtido', traslado: 'Traslado', devolucion: 'Devolución',
  garantia: 'Garantía', entrega: 'Entrega', despacho: 'Despacho', ruta: 'Ruta', produccion: 'Producción',
  prefabricado: 'Prefabricado', producto: 'Producto', variante: 'Variante', reserva: 'Reserva', inventario: 'Inventario',
}

async function cargarKardex() {
  if (!itemHistorial.value) return
  kardexCargando.value = true
  try {
    const tid = esVistaGlobal.value ? null : tiendaId.value
    const { data } = await getKardex(itemHistorial.value.producto_id, { tienda_id: tid, ...kardexFiltro.value })
    kardex.value = data
  } catch {
    kardex.value = { data: [], cuadra: true, total: 0 }
  } finally {
    kardexCargando.value = false
  }
}

function verKardex() {
  vistaHistorial.value = 'kardex'
  cargarKardex()
}

function cantidadKardex(n) {
  const v = Number(n)
  const txt = Number.isInteger(v) ? String(Math.abs(v)) : Math.abs(v).toFixed(2)
  return (v > 0 ? '+' : v < 0 ? '−' : '') + txt
}

async function abrirHistorial(item) {
  vistaHistorial.value = 'movimientos'
  kardex.value = { data: [], cuadra: true, total: 0 }
  kardexFiltro.value = { nivel: 'producto', campo: 'disponible' }
  itemHistorial.value = { producto_id: item.producto_id, producto_nombre: item.producto?.nombre }
  movimientos.value = []
  movimientosLoading.value = true
  mostrarHistorial.value = true
  try {
    const tid = esVistaGlobal.value ? null : tiendaId.value
    const { data } = await getMovimientos(item.producto_id, tid)
    movimientos.value = data
  } catch {
    movimientos.value = []
  } finally {
    movimientosLoading.value = false
  }
}

// ── Agregar producto ──────────────────────────────────────────────────────────
const mostrarAgregarProducto = ref(false)
const mostrarVariantes = ref(false)
const mostrarPromociones = ref(false)
const mostrarCategorias = ref(false)
const creandoProducto = ref(false)
const subiendoFoto = ref(false)
const errCrearProducto = ref('')
const tiendasFormSeleccionadas = ref([])
// Quien tiene tienda lo crea en la suya; el supervisor y el de la fábrica escogen.
const escogeTiendas = computed(() => auth.isSupervisor || !auth.usuario?.tienda_default_id)

const fotoFile = ref(null)
const fotoPreviewUrl = ref('')
const fotoInput = ref(null)

const formProducto = ref({
  nombre: '',
  categoria: '',
  precio_base: '',
  personalizable: false,
  es_tapizado: false,
  descripcion: '',
  medidas: '',
  material: '',
})

const categoriasExistentes = ref([])
const categoriaSeleccion   = ref('')   // valor del <select>; '__nueva__' activa el input libre

const todasTiendasSeleccionadas = computed(
  () => tiendas.value.length > 0 && tiendasFormSeleccionadas.value.length === tiendas.value.length
)

function toggleTodasTiendas() {
  if (todasTiendasSeleccionadas.value) {
    tiendasFormSeleccionadas.value = []
  } else {
    tiendasFormSeleccionadas.value = tiendas.value.map((t) => t.id)
  }
}

function onFotoChange(e) {
  const file = e.target.files[0]
  if (!file) return
  if (fotoPreviewUrl.value) URL.revokeObjectURL(fotoPreviewUrl.value)
  fotoFile.value = file
  fotoPreviewUrl.value = URL.createObjectURL(file)
}

function quitarFoto() {
  if (fotoPreviewUrl.value) URL.revokeObjectURL(fotoPreviewUrl.value)
  fotoFile.value = null
  fotoPreviewUrl.value = ''
  if (fotoInput.value) fotoInput.value.value = ''
}

async function abrirAgregarProducto() {
  formProducto.value = { nombre: '', categoria: '', precio_base: '', personalizable: false, es_tapizado: false, descripcion: '', medidas: '', material: '' }
  categoriaSeleccion.value = ''
  tiendasFormSeleccionadas.value = escogeTiendas.value ? tiendas.value.map((t) => t.id) : []
  quitarFoto()
  errCrearProducto.value = ''
  mostrarAgregarProducto.value = true
  try {
    const { data } = await api.get('/productos/categorias')
    categoriasExistentes.value = data
  } catch {}
}

const CATEGORIAS_TAPIZADAS = /sofa|sofá|silla|modular/i

function esTapizadoPorNombre(texto) {
  return CATEGORIAS_TAPIZADAS.test(texto ?? '')
}

function onNombreProductoInput() {
  if (esTapizadoPorNombre(formProducto.value.nombre)) {
    formProducto.value.es_tapizado = true
  }
}

function onCategoriaSelect(val) {
  categoriaSeleccion.value = val
  if (val !== '__nueva__') {
    formProducto.value.categoria = val
    if (esTapizadoPorNombre(val)) formProducto.value.es_tapizado = true
  } else {
    formProducto.value.categoria = ''
  }
}

async function crearProducto() {
  errCrearProducto.value = ''
  if (!formProducto.value.nombre.trim()) {
    errCrearProducto.value = 'El nombre es obligatorio.'
    return
  }
  if (!formProducto.value.precio_base || Number(formProducto.value.precio_base) < 0) {
    errCrearProducto.value = 'El precio base es obligatorio.'
    return
  }
  if (escogeTiendas.value && tiendasFormSeleccionadas.value.length === 0) {
    errCrearProducto.value = 'Selecciona al menos una tienda.'
    return
  }

  creandoProducto.value = true
  try {
    // 1. Subir foto a Cloudinary si el usuario seleccionó una
    let foto_url = undefined
    if (fotoFile.value) {
      subiendoFoto.value = true
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(fotoFile.value), 'producto.jpg')
      const { data } = await api.post('/upload/foto', fd, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      foto_url = data.url
      subiendoFoto.value = false
    }

    // 2. Crear el producto con la URL obtenida
    const payload = {
      ...formProducto.value,
      precio_base: Number(formProducto.value.precio_base),
      ...(foto_url ? { foto_url } : {}),
    }
    if (escogeTiendas.value) payload.tiendas = tiendasFormSeleccionadas.value
    await api.post('/productos', payload)
    mostrarAgregarProducto.value = false
    if (tiendaId.value) await cargarInventario()
  } catch (e) {
    subiendoFoto.value = false
    errCrearProducto.value = e.response?.data?.message ?? 'Error al crear el producto.'
  } finally {
    creandoProducto.value = false
  }
}

const esVistaGlobal   = computed(() => tiendaId.value === 'todas')

/**
 * Nombre de tienda para una etiqueta pequeña: "Decasa Unicentro Pereira" no
 * cabe. Se quita el nombre de la empresa, que llevan todas y no distingue nada.
 */
function nombreCorto(nombre) {
  return sinNombreEmpresa(nombre ?? '') || nombre
}
const puedeGestionar  = computed(() =>
  auth.isSupervisor || String(tiendaId.value) === String(auth.usuario?.tienda_default_id)
)

// Editar el producto (precio, nombre, fotos) no depende de la tienda: quien
// tiene ese permiso abre Gestionar en cualquiera, también si trabaja en la
// fábrica y no tiene tienda. El stock y lo demás siguen con su regla.
const puedeAbrirGestionar = computed(() => puedeGestionar.value || auth.puedeEditarCatalogo)

const sentinel = ref(null)
let observer = null

async function cargarTiendas() {
  try {
    const { data } = await getTiendas()
    tiendas.value = data
  } catch {}
}

async function cargarCategorias() {
  try {
    const { data } = await api.get('/productos/categorias')
    categoriasDisponibles.value = data.filter(c => c)
    // El filtro se recuerda en cada aparato: si esa categoría se renombró
    // desde otro, la pantalla quedaba vacía con una pastilla que ya no existe.
    if (categoriaFiltro.value && !categoriasDisponibles.value.includes(categoriaFiltro.value)) {
      categoriaFiltro.value = ''
      resumenCategoria.value = null
    }
  } catch {}
}

// Se renombró o se juntó una categoría (Inventario → Categorías): la que se
// estaba mirando sigue escogida con su nombre nuevo.
async function categoriaRenombrada({ de, a, juntadaCon }) {
  if (categoriaFiltro.value && (categoriaFiltro.value === de || categoriaFiltro.value === juntadaCon)) {
    categoriaFiltro.value = a
  }
  await cargarCategorias()
  if (!tiendaId.value) return
  cargarInventario(true)
  cargarResumenCategoria()
}

function seleccionarCategoria(cat) {
  categoriaFiltro.value = cat
  cargarInventario(true)
  cargarResumenCategoria()
}

// ── Total de la categoría, arriba de la lista ─────────────────────────────
// La lista llega paginada (20 en 20): sumar lo que ya se cargó en pantalla
// daría un total incompleto hasta que se haga scroll hasta el final. El
// total sale aparte, de una sola consulta contra toda la categoría.
const resumenCategoria         = ref(null)
const cargandoResumenCategoria = ref(false)

// En "Todas" también: el total de todo el inventario y cuánto hay en cada
// categoría. Al supervisor le dice además cuánta plata es (unidades × precio
// de venta, cada variante a su precio: ver ValorInventario en la API).
//
// `silencioso`: al llegar un cambio de inventario en vivo se recalcula sin
// borrar la tarjeta (si no, parpadea cada vez que alguien vende algo).
async function cargarResumenCategoria({ silencioso = false } = {}) {
  if (!silencioso) resumenCategoria.value = null
  if (!tiendaId.value) return

  const tienda = String(tiendaId.value)
  const cat    = categoriaFiltro.value
  if (!silencioso) cargandoResumenCategoria.value = true
  try {
    const { data } = await getResumenCategoria(tiendaId.value, cat)
    // Puede haber cambiado de categoría o de tienda mientras la respuesta
    // viajaba; si ya no es lo que se está mirando, se descarta.
    if (categoriaFiltro.value === (data.categoria ?? '') && categoriaFiltro.value === cat
        && String(tiendaId.value) === tienda) {
      resumenCategoria.value = data
    }
  } catch {
    if (!silencioso) resumenCategoria.value = null
  } finally {
    cargandoResumenCategoria.value = false
  }
}

// La plata solo la ve el supervisor, y él puede esconderla con el
// interruptor (usuario, 2026-11-17). Se guarda en su cuenta, no en el
// aparato: vale en el celular, en el computador y al recargar.
const puedeVerPlata = computed(() => auth.isSupervisor && resumenCategoria.value?.valor != null)
const mostrarPlata = computed(() => auth.usuario?.ver_valor_inventario !== false)
const verPlataInventario = computed(() => puedeVerPlata.value && mostrarPlata.value)
// El desglose "Por categoría" de "Todas" también lo esconde el interruptor
// (usuario, 2026-11-30: "lo tengo apagado y me sigue saliendo"): con él
// apagado, "Todas" se ve como una categoría sola. Quien no tiene el
// interruptor (no supervisor) lo sigue viendo, en unidades.
const verDesgloseCategorias = computed(() => !puedeVerPlata.value || mostrarPlata.value)
const guardandoVerPlata = ref(false)
async function alternarVerPlata() {
  if (guardandoVerPlata.value) return
  const antes = mostrarPlata.value
  auth.setVerValorInventario(!antes)   // se ve el cambio de una vez
  guardandoVerPlata.value = true
  try {
    await api.patch('/auth/mi-inventario', { ver_valor: !antes })
  } catch (e) {
    auth.setVerValorInventario(antes)
    toast.error(e.response?.data?.message ?? 'No se pudo guardar. Revisa tu conexión.')
  } finally {
    guardandoVerPlata.value = false
  }
}

/** "$ 31 M", "$ 1,5 M", "$ 850 mil": para las pastillas, donde no cabe la cifra entera. */
function pesosCortos(v) {
  const n = Number(v) || 0
  if (Math.abs(n) >= 1e6) {
    const m = n / 1e6
    return `$ ${m.toLocaleString('es-CO', { maximumFractionDigits: m >= 100 ? 0 : 1 })} M`
  }
  if (Math.abs(n) >= 1e3) return `$ ${Math.round(n / 1e3).toLocaleString('es-CO')} mil`
  return pesos(n)
}

let pedidoLista = 0   // al escribir rápido, la respuesta vieja se bota
async function cargarInventario(reset = false) {
  if (!tiendaId.value) return
  const mio = reset ? ++pedidoLista : pedidoLista
  if (reset) {
    loading.value = true
    variantesData.value = {}
    vcConfigsCard.value = {}
  }
  let nuevosItems = []
  try {
    const page = reset ? 1 : currentPage.value + 1
    const { data } = await pedir(
      (sinFiltros) => getInventario(tiendaId.value, busqueda.value.trim(), page, sinFiltros ? '' : categoriaFiltro.value, null, filtrosInv(sinFiltros)),
      { sigue: !reset, vigente: () => mio === pedidoLista },
    )
    if (mio !== pedidoLista) return
    nuevosItems = data.data
    if (reset) {
      inventario.value = nuevosItems
    } else {
      inventario.value.push(...nuevosItems)
    }
    currentPage.value = data.current_page
    lastPage.value = data.last_page
    tieneMas.value = data.current_page < data.last_page
  } catch {
    if (reset && mio === pedidoLista) inventario.value = []
  } finally {
    if (mio === pedidoLista) {
      loading.value = false
      loadingMore.value = false
    }
  }
  if (tieneMas.value) nextTick(setupObserver)
  nextTick(() => {
    cargarDetalleTarjetas(nuevosItems)
  })
}

function loadMore() {
  if (loadingMore.value || !tieneMas.value) return
  loadingMore.value = true
  cargarInventario(false)
}

/**
 * Desglose de cuántas unidades tienen ya asignado un tapizado o una medida.
 *
 * No es un inventario paralelo: reparte parte del mismo total del producto, y
 * lo que sobra son unidades que existen pero sin tela/medida decidida. Por eso
 * cada bloque cierra con "sin asignar" en vez de sumar aparte.
 *
 * Tapizado y medida son ejes distintos del mismo stock, así que se cierran por
 * separado: sumarlos entre sí contaría dos veces las mismas unidades.
 */
async function hojasDeVariantes(tienda) {
  try {
    const { data } = await getDesgloseVariantes(tienda)
    const filas   = data?.filas ?? []
    const totales = data?.totales ?? {}
    if (!filas.length) return { variantes: [], descuadres: [] }

    const variantes  = []
    const descuadres = []

    // Se agrupa por TIENDA además de por producto y tipo. El stock no se mueve
    // solo entre tiendas: cada una cuadra o no cuadra por su cuenta, y juntarlas
    // antes de comparar tapaba los descuadres de una con las unidades de otra.
    const bloques = new Map()
    for (const f of filas) {
      const clave = `${f.producto_id}|${f.tienda_id}|${f.tipo}`
      if (!bloques.has(clave)) bloques.set(clave, [])
      bloques.get(clave).push(f)
    }

    const ordenados = [...bloques.entries()].sort(([, a], [, b]) =>
      a[0].producto.localeCompare(b[0].producto, 'es')
      || (a[0].tienda ?? '').localeCompare(b[0].tienda ?? '', 'es')
      || a[0].tipo.localeCompare(b[0].tipo, 'es'))

    for (const [clave, lista] of ordenados) {
      const ej       = lista[0]
      const [pid, tid] = clave.split('|')
      const total    = Number(totales[`${pid}|${tid}`]?.disponible) || 0
      const asignado = lista.reduce((s, f) => s + (Number(f.disponible) || 0), 0)

      for (const f of [...lista].sort((a, b) => b.disponible - a.disponible)) {
        variantes.push({
          'Producto':   f.producto,
          'Tienda':     f.tienda ?? '',
          'Categoría':  f.categoria ?? '',
          'Tipo':       f.tipo,
          'Variante':   f.variante,
          'En tienda':  Number(f.disponible) || 0,
          'Apartado':   Number(f.reservado) || 0,
          // Precio de venta de ESTA variante: el tapizado con precio propio
          // reemplaza al base; la medida/talla le suma su adicional.
          'Precio':     Number(f.precio) || 0,
        })
      }

      // El renglón que cierra el bloque. Si sale negativo, en ESA tienda hay
      // más unidades marcadas con una tela/medida que unidades reales.
      variantes.push({
        'Producto':   ej.producto,
        'Tienda':     ej.tienda ?? '',
        'Categoría':  ej.categoria ?? '',
        'Tipo':       ej.tipo,
        'Variante':   total - asignado < 0 ? '⚠︎ FALTAN UNIDADES' : 'Sin asignar',
        'En tienda':  total - asignado,
        'Apartado':   '',
        // Sin variante decidida se vende al precio base del producto.
        'Precio':     Number(ej.precio_base) || 0,
      })

      if (asignado > total) {
        descuadres.push({
          'Producto':             ej.producto,
          'Tienda':               ej.tienda ?? '',
          'Categoría':            ej.categoria ?? '',
          'Tipo':                 ej.tipo,
          'Hay en la tienda':     total,
          'Marcado con variante': asignado,
          'Sobran marcadas':      asignado - total,
        })
      }
    }
    return { variantes, descuadres }
  } catch {
    // El desglose es un extra: si falla, el Excel del inventario igual sale.
    return { variantes: [], descuadres: [] }
  }
}

// Trae TODAS las páginas de la tienda/filtro actual y las exporta a Excel.
async function exportarExcelInventario() {
  if (!tiendaId.value || exportando.value) return
  exportando.value = true
  try {
    let page = 1
    let lastP = 1
    const todos = []
    do {
      const { data } = await getInventario(tiendaId.value, busqueda.value.trim(), page, ampliada.value ? '' : categoriaFiltro.value, 200, { ...filtrosInv(ampliada.value), conValor: true })
      todos.push(...(data.data ?? []))
      lastP = data.last_page ?? 1
      page++
    } while (page <= lastP)

    if (!todos.length) {
      toast.error('No hay productos para exportar con los filtros actuales.')
      return
    }

    const global = esVistaGlobal.value
    const num    = v => Number(v) || 0

    // De los que más hay a los que menos. Se desempata por lo libre y luego
    // por nombre para que dos descargas seguidas salgan idénticas: si no,
    // los muchos productos empatados en el mismo número bailan entre sí.
    const porStock = (a, b) =>
      num(b.cantidad_disponible) - num(a.cantidad_disponible)
      || num(b.stock_libre) - num(a.stock_libre)
      || (a.producto?.nombre ?? '').localeCompare(b.producto?.nombre ?? '', 'es')

    // Lo que vale cada producto lo calcula la API con sus variantes (la cama de
    // 1.60 a lo de la 1.60, no al precio base). Si no llega, el de antes.
    const valorDe = it => it.valor != null ? num(it.valor) : num(it.producto?.precio_base) * num(it.cantidad_disponible)

    const aFila = it => ({
      'Producto':   it.producto?.nombre ?? '',
      'En tienda':  num(it.cantidad_disponible),
      'Apartado':   num(it.cantidad_reservada),
      'Disponible': num(it.stock_libre),
      // En la vista global el mínimo no existe (viene en 0 para todos); en su
      // lugar interesa en cuántas tiendas está repartido.
      ...(global ? { 'En tiendas': num(it.tiendas_count) } : { 'Mínimo': num(it.stock_minimo) }),
      'Precio':     num(it.producto?.precio_base),
      'Valor en tienda': valorDe(it),
    })

    const grupos = new Map()
    for (const it of todos) {
      const cat = (it.producto?.categoria ?? '').trim() || 'Sin categoría'
      if (!grupos.has(cat)) grupos.set(cat, [])
      grupos.get(cat).push(it)
    }

    const categorias = [...grupos.entries()]
      .map(([cat, items]) => ({
        cat,
        items:      [...items].sort(porStock),
        disponible: items.reduce((s, i) => s + num(i.cantidad_disponible), 0),
        reservado:  items.reduce((s, i) => s + num(i.cantidad_reservada), 0),
        libre:      items.reduce((s, i) => s + num(i.stock_libre), 0),
        agotados:   items.filter(i => num(i.cantidad_disponible) === 0).length,
        valor:      items.reduce((s, i) => s + valorDe(i), 0),
      }))
      .sort((a, b) => b.disponible - a.disponible || a.cat.localeCompare(b.cat, 'es'))

    const resumen = categorias.map(g => ({
      'Categoría':  g.cat,
      'Productos':  g.items.length,
      'En tienda':  g.disponible,
      'Apartado':   g.reservado,
      'Disponible': g.libre,
      'Sin stock':  g.agotados,
      'Valor en tienda': g.valor,
    }))
    resumen.push({
      'Categoría':  'TOTAL',
      'Productos':  todos.length,
      'En tienda':  categorias.reduce((s, g) => s + g.disponible, 0),
      'Apartado':   categorias.reduce((s, g) => s + g.reservado, 0),
      'Disponible': categorias.reduce((s, g) => s + g.libre, 0),
      'Sin stock':  categorias.reduce((s, g) => s + g.agotados, 0),
      'Valor en tienda': categorias.reduce((s, g) => s + g.valor, 0),
    })

    const { variantes, descuadres } = await hojasDeVariantes(tiendaId.value)

    // En la vista global las hojas de categoría dan el total sumado de todas
    // las tiendas, que no dice dónde está cada cosa. La API ya trae el reparto
    // y hasta ahora se descartaba.
    const porTienda = []
    if (global) {
      for (const it of [...todos].sort((a, b) =>
        (a.producto?.nombre ?? '').localeCompare(b.producto?.nombre ?? '', 'es'))) {
        for (const t of (it.por_tienda ?? [])) {
          const precio = num(it.producto?.precio_base)
          const disp   = num(t.cantidad_disponible)
          porTienda.push({
            'Producto':   it.producto?.nombre ?? '',
            'Categoría':  it.producto?.categoria ?? '',
            'Tienda':     t.tienda_nombre ?? '',
            'En tienda':  disp,
            'Apartado':   num(t.cantidad_reservada),
            'Disponible': disp - num(t.cantidad_reservada),
            'Precio':     precio,
            'Valor en tienda': t.valor != null ? num(t.valor) : precio * disp,
          })
        }
      }
    }

    const hojas = [
      { nombre: 'Resumen', filas: resumen },
      ...(descuadres.length ? [{ nombre: 'Descuadres', filas: descuadres }] : []),
      ...(porTienda.length  ? [{ nombre: 'Por tienda', filas: [
        ...porTienda,
        {
          'Producto':          'TOTAL',
          'En tienda':         porTienda.reduce((s, f) => s + f['En tienda'], 0),
          'Apartado':          porTienda.reduce((s, f) => s + f['Apartado'], 0),
          'Disponible':        porTienda.reduce((s, f) => s + f['Disponible'], 0),
          'Valor en tienda':   porTienda.reduce((s, f) => s + f['Valor en tienda'], 0),
        },
      ] }] : []),
      ...(variantes.length  ? [{ nombre: 'Variantes',  filas: variantes  }] : []),
      ...categorias.map(g => ({
        nombre: g.cat,
        filas: [
          ...g.items.map(aFila),
          { 'Producto': `TOTAL ${g.cat}`, 'En tienda': g.disponible, 'Apartado': g.reservado, 'Disponible': g.libre, 'Valor en tienda': g.valor },
        ],
      })),
    ]

    const nombreTienda = global
      ? 'todas'
      : (tiendas.value.find(t => t.id == tiendaId.value)?.nombre ?? 'tienda')
        .toLowerCase().replace(/\s+/g, '_')
    // La plata del inventario es solo para el supervisor (dueño, 2026-11-06):
    // al resto le sale el Excel con unidades y precio, sin "Valor en tienda".
    if (!auth.isSupervisor) {
      for (const h of hojas) {
        h.filas = h.filas.map(({ 'Valor en tienda': _valor, ...resto }) => resto)
      }
    }
    exportarExcelHojas(hojas, { nombreArchivo: `inventario_${nombreTienda}` })
  } catch (e) {
    toast.error('No se pudo generar el Excel. Intenta de nuevo.')
  } finally {
    exportando.value = false
  }
}

function setupObserver() {
  if (observer) observer.disconnect()
  observer = new IntersectionObserver((entries) => {
    if (entries[0].isIntersecting && tieneMas.value && !loadingMore.value) {
      loadMore()
    }
  }, { rootMargin: '200px' })
  nextTick(() => {
    if (sentinel.value) observer.observe(sentinel.value)
  })
}

async function eliminarProducto() {
  if (!itemGestionar.value) return
  eliminarLoading.value = true
  try {
    await api.delete(`/productos/${itemGestionar.value.producto_id}`)
    inventario.value = inventario.value.filter(i => i.producto_id !== itemGestionar.value.producto_id)
    mostrarGestionar.value = false
    eliminarConfirm.value  = false
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al eliminar el producto.')
  } finally {
    eliminarLoading.value = false
  }
}

function openGestionar(item) {
  eliminarConfirm.value  = false
  itemGestionar.value = item
  nuevoPrecio.value = parseFloat(item.producto?.precio_base ?? 0)
  gestionNombre.value          = item.producto?.nombre ?? ''
  gestionDescripcion.value     = item.producto?.descripcion ?? ''
  gestionMedidas.value         = item.producto?.medidas ?? ''
  gestionMaterial.value        = item.producto?.material ?? ''
  gestionCategoria.value       = item.producto?.categoria ?? ''
  gestionCategoriaCustom.value = ''
  gestionInfoError.value   = ''
  nuevoStock.value = 0
  stockMotivo.value = ''
  gestionError.value = ''
  juegoForm.value = null
  stockEnJuegos.value = true
  stockError.value = ''
  quitarStockCant.value   = 0
  quitarStockMotivo.value = ''
  quitarStockError.value  = ''
  quitarGestionFoto()
  gestionFotoError.value = ''
  quitarGestionFoto2()
  gestionFoto2Error.value = ''
  vcTiposAsignados.value    = []
  vcTodosLosTipos.value     = []
  vcAddTipoId.value         = ''
  vcPendingOpciones.value   = []
  vcPrecios.value           = {}
  vcGuardando.value         = {}
  vcOpcionesAgregadas.value = {}
  vcBusqueda.value          = ''
  vcEdicion.value           = null
  vcSelectorAbierto.value   = false
  mostrarGestionar.value  = true
  cargarVarConfigs()
}

async function guardarPrecio() {
  gestionError.value = ''
  gestionLoading.value = true
  try {
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, {
      precio_base: nuevoPrecio.value,
    })
    toast.success('Precio actualizado.')
    mostrarGestionar.value = false
    await cargarInventario(true)
  } catch (e) {
    gestionError.value = e.response?.data?.message ?? 'Error al actualizar el precio.'
  } finally {
    gestionLoading.value = false
  }
}

async function guardarStock() {
  stockError.value = ''
  if (!nuevoStock.value || nuevoStock.value < 1) {
    stockError.value = 'Ingresa una cantidad válida.'
    return
  }
  stockLoading.value = true
  try {
    await addStock({
      producto_id: itemGestionar.value.producto_id,
      tienda_id: esVistaGlobal.value ? 'todas' : tiendaId.value,
      cantidad: aPiezas(nuevoStock.value),
      motivo: stockMotivo.value || undefined,
    })
    mostrarGestionar.value = false
    await cargarInventario(true)
  } catch (e) {
    stockError.value = e.response?.data?.message ?? 'Error al agregar stock.'
  } finally {
    stockLoading.value = false
  }
}

async function quitarStock() {
  quitarStockError.value = ''
  if (!quitarStockCant.value || quitarStockCant.value < 1) {
    quitarStockError.value = 'Ingresa una cantidad válida.'
    return
  }
  quitarStockLoad.value = true
  try {
    await removeStock({
      producto_id: itemGestionar.value.producto_id,
      tienda_id:   tiendaId.value,
      cantidad:    aPiezas(quitarStockCant.value),
      motivo:      quitarStockMotivo.value || undefined,
    })
    mostrarGestionar.value = false
    await cargarInventario(true)
  } catch (e) {
    quitarStockError.value = e.response?.data?.message ?? 'Error al quitar stock.'
  } finally {
    quitarStockLoad.value = false
  }
}

function esTapizado(item) {
  return !!item.producto?.es_tapizado
}

function esTalla(item) {
  return !!item.producto?.tiene_tallas
}

async function toggleEsTapizado() {
  const nuevoValor = !itemGestionar.value.producto.es_tapizado
  try {
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, { es_tapizado: nuevoValor })
    itemGestionar.value.producto.es_tapizado = nuevoValor
    const idx = inventario.value.findIndex(i => i.producto_id === itemGestionar.value.producto_id)
    if (idx !== -1) {
      inventario.value[idx].producto.es_tapizado = nuevoValor
      if (nuevoValor && !variantesData.value[itemGestionar.value.producto_id]) {
        await cargarVariantes(inventario.value[idx])
      }
    }
  } catch {
    // silencioso — el toggle se revierte al no cambiar el ref
  }
}

// Se podía marcar al crear el producto pero no después: si se olvidaba, no
// había forma de venderlo como personalizado sin volver a crearlo.
async function togglePersonalizable() {
  const nuevoValor = !itemGestionar.value.producto.personalizable
  try {
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, { personalizable: nuevoValor })
    itemGestionar.value.producto.personalizable = nuevoValor
    const idx = inventario.value.findIndex(i => i.producto_id === itemGestionar.value.producto_id)
    if (idx !== -1) inventario.value[idx].producto.personalizable = nuevoValor
    toast.success(nuevoValor ? 'Ahora se puede vender personalizado' : 'Ya no se puede vender personalizado')
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo cambiar')
  }
}

async function toggleTieneTallas() {
  const nuevoValor = !itemGestionar.value.producto.tiene_tallas
  try {
    await api.patch(`/productos/${itemGestionar.value.producto_id}`, { tiene_tallas: nuevoValor })
    itemGestionar.value.producto.tiene_tallas = nuevoValor
    const idx = inventario.value.findIndex(i => i.producto_id === itemGestionar.value.producto_id)
    if (idx !== -1) {
      inventario.value[idx].producto.tiene_tallas = nuevoValor
      if (nuevoValor && !variantesData.value[itemGestionar.value.producto_id]) {
        await cargarVariantes(inventario.value[idx])
      }
    }
  } catch {
    // silencioso
  }
}

// ── Venta en juego ────────────────────────────────────────────────────────────
// Unas mesas de noche que vienen de a 2: el stock se cuenta por piezas para
// poder vender una sola (o que quede media pareja) sin números imposibles. Al
// activarlo, lo ya cargado —contado en juegos— se pasa a piezas. Lo hace el
// servidor, en todas las tiendas a la vez; ver ProductoController::ventaPorJuego.
const juegoForm      = ref(null)   // { quitar, piezas, precioPieza, convertir } mientras se edita
const juegoGuardando = ref(false)
const juegoError     = ref('')
// Agregar o quitar stock de un producto en juego: por defecto se escribe en
// juegos (como llega de la bodega) y se manda en piezas.
const stockEnJuegos  = ref(true)

const juegoGestionar = computed(() => piezasPorJuego(itemGestionar.value?.producto))

function aPiezas(cantidad) {
  const n = juegoGestionar.value
  return n && stockEnJuegos.value ? cantidad * n : cantidad
}

// Las opciones de la variante personalizada pueden traer otro número de
// piezas (alas de a 2 o de a 4). Solo con un tipo de variante: con dos, el
// mismo stock estaría repartido de dos maneras y no se sabría cuántas piezas
// trae cada unidad (el servidor también lo rechaza).
const juegoOpciones = computed(() =>
  vcTiposAsignados.value.length === 1 ? vcTiposAsignados.value[0].items : []
)

function abrirJuego(quitar = false) {
  const p = itemGestionar.value?.producto ?? {}
  juegoError.value = ''
  juegoForm.value = {
    quitar,
    piezas:      juegoGestionar.value || 2,
    precioPieza: p.precio_pieza ?? null,
    opciones:    Object.fromEntries(juegoOpciones.value.map(o => [o.id, o.piezas_por_juego ?? ''])),
    // Al activarlo o quitarlo lo normal es convertir: el stock se cargó
    // contado en juegos ("pongo 1"). Al cambiar un número con el juego ya
    // activo no: las piezas que hay son las mismas. Se marca a mano cuando el
    // stock se había convertido con el número equivocado.
    convertir:   quitar || !juegoGestionar.value,
  }
}

/** ¿Cambia algún número de piezas respecto a lo guardado? */
const juegoCambiaNumeros = computed(() => {
  const f = juegoForm.value
  if (!f || !juegoGestionar.value) return false
  if (Number(f.piezas) !== juegoGestionar.value) return true
  return juegoOpciones.value.some(o => (Number(f.opciones[o.id]) || null) !== (o.piezas_por_juego ?? null))
})

async function guardarJuego() {
  const f = juegoForm.value
  const p = itemGestionar.value.producto
  if (!f.quitar && !(f.piezas >= 2 && f.piezas <= 50)) {
    juegoError.value = 'El juego tiene que traer entre 2 y 50 piezas.'
    return
  }
  juegoGuardando.value = true
  juegoError.value = ''
  try {
    const { data } = await api.post(`/productos/${itemGestionar.value.producto_id}/venta-por-juego`, {
      piezas_por_juego: f.quitar ? null : f.piezas,
      precio_pieza:     f.quitar || f.precioPieza === '' || f.precioPieza == null ? null : Number(f.precioPieza),
      piezas_opciones:  f.quitar ? undefined : Object.fromEntries(
        Object.entries(f.opciones ?? {}).map(([id, n]) => [id, Number(n) > 1 ? Number(n) : null])
      ),
      convertir_stock:  !!f.convertir,
    })
    p.piezas_por_juego = data.piezas_por_juego
    p.precio_pieza     = data.precio_pieza
    p.piezas_opciones  = data.piezas_opciones ?? {}
    for (const o of juegoOpciones.value) o.piezas_por_juego = p.piezas_opciones[o.id] ?? null
    // Las pastillas de la tarjeta muestran el juego de cada opción.
    delete vcConfigsCard.value[itemGestionar.value.producto_id]
    cargarVCConfigsCard(itemGestionar.value)
    juegoForm.value = null
    toast.success(f.quitar ? 'Ya no se vende en juego.' : `Se vende en juego de ${data.piezas_por_juego}.`)
    // El stock pudo cambiar en todas las tiendas.
    if (f.convertir) await cargarInventario(true)
  } catch (e) {
    juegoError.value = e.response?.data?.message ?? 'No se pudo guardar.'
  } finally {
    juegoGuardando.value = false
  }
}

async function cargarVarConfigs() {
  if (!itemGestionar.value) return
  vcCargando.value = true
  try {
    const [configsRes, tiposRes] = await Promise.all([
      api.get(`/productos/${itemGestionar.value.producto_id}/variante-configs`, {
        params: esVistaGlobal.value ? {} : { tienda_id: tiendaId.value },
      }),
      api.get('/tipos-variante'),
    ])
    vcTiposAsignados.value = configsRes.data
    vcTodosLosTipos.value  = tiposRes.data
    const p = {}
    for (const grupo of configsRes.data) {
      p[grupo.tipo_variante_id] = {}
      for (const item of grupo.items) {
        p[grupo.tipo_variante_id][item.opcion_id] = item.precio_adicional
      }
    }
    vcPrecios.value = p
    // Sincronizar tarjeta
    const pid = itemGestionar.value.producto_id
    vcConfigsCard.value[pid] = configsRes.data.filter(g => g.items.length > 0)
  } catch {
    // silencioso
  } finally {
    vcCargando.value = false
  }
}

// ── Selector del tipo a agregar (lista con buscador) ─────────────────────────
const vcSelectorAbierto  = ref(false)
const vcSelectorBusqueda = ref('')
const vcSelectorInput    = ref(null)

const vcTiposDisponibles = computed(() => {
  const q = vcNormalizar(vcSelectorBusqueda.value.trim())
  return vcTodosLosTipos.value
    .filter(t => !vcTiposAsignados.value.some(a => a.tipo_variante_id === t.id))
    .filter(t => !q || vcNormalizar(t.nombre).includes(q) || t.opciones.some(o => vcNormalizar(o.nombre).includes(q)))
})

function vcAbrirSelector() {
  vcSelectorBusqueda.value = ''
  vcSelectorAbierto.value  = true
  nextTick(() => vcSelectorInput.value?.focus())
}

function vcElegirTipo(tipo) {
  if (!tipo.opciones.length) return
  vcAddTipoId.value       = tipo.id
  vcSelectorAbierto.value = false
  vcIniciarAgregar()
}

function vcIniciarAgregar() {
  const tipo = vcTodosLosTipos.value.find(t => t.id == vcAddTipoId.value)
  if (!tipo) return
  vcPendingOpciones.value = tipo.opciones.map(o => ({
    opcion_id: o.id,
    nombre: o.nombre,
    precio_adicional: 0,
  }))
}

async function vcGuardarTipo(tipoId) {
  vcGuardando.value[tipoId] = true
  try {
    const precios  = vcPrecios.value[tipoId] || {}
    const grupo    = vcTiposAsignados.value.find(g => g.tipo_variante_id == tipoId)
    const existing = grupo.items.map(item => ({
      opcion_id:        item.opcion_id,
      precio_adicional: precios[item.opcion_id] ?? 0,
    }))
    const nuevas = (vcOpcionesAgregadas.value[tipoId] ?? []).map(op => ({
      opcion_id:        op.opcion_id,
      precio_adicional: precios[op.opcion_id] ?? 0,
    }))
    await api.post(`/productos/${itemGestionar.value.producto_id}/variante-configs`, {
      tipo_variante_id: tipoId,
      items: [...existing, ...nuevas],
    })
    vcOpcionesAgregadas.value[tipoId] = []
    toast.success('Variantes guardadas.')
    await cargarVarConfigs()
    await _recargarCardVariantes(itemGestionar.value.producto_id)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al guardar.')
  } finally {
    vcGuardando.value[tipoId] = false
  }
}

function vcOpcFaltantesGrupo(grupo) {
  const tipo = vcTodosLosTipos.value.find(t => t.id === grupo.tipo_variante_id)
  if (!tipo) return []
  const yaIds = new Set([
    ...grupo.items.map(i => i.opcion_id),
    ...(vcOpcionesAgregadas.value[grupo.tipo_variante_id] ?? []).map(o => o.opcion_id),
  ])
  return tipo.opciones.filter(o => !yaIds.has(o.id))
}

function vcAgregarOpcionAGrupo(grupo, opcion) {
  const tipoId = grupo.tipo_variante_id
  if (!vcOpcionesAgregadas.value[tipoId]) vcOpcionesAgregadas.value[tipoId] = []
  vcOpcionesAgregadas.value[tipoId].push({ opcion_id: opcion.id, opcion_nombre: opcion.nombre })
  if (!vcPrecios.value[tipoId]) vcPrecios.value[tipoId] = {}
  vcPrecios.value[tipoId][opcion.id] = 0
}

function vcQuitarOpcionAgregada(tipoId, opcionId) {
  if (vcOpcionesAgregadas.value[tipoId]) {
    vcOpcionesAgregadas.value[tipoId] = vcOpcionesAgregadas.value[tipoId].filter(o => o.opcion_id !== opcionId)
  }
}

// Un tipo compartido ("Medidas camas") trae todas sus opciones, y casi ninguna
// cama se vende en las cinco medidas: se quitan las que no aplican antes de
// guardar (si no, quedaban a la venta al precio general del producto).
const vcOpcionesSinEscoger = computed(() => {
  const ya = new Set(vcPendingOpciones.value.map(o => o.opcion_id))
  return (vcTipoNuevo.value?.opciones ?? []).filter(o => !ya.has(o.id))
})

function vcQuitarPendiente(opcionId) {
  if (vcPendingOpciones.value.length <= 1) return
  vcPendingOpciones.value = vcPendingOpciones.value.filter(o => o.opcion_id !== opcionId)
}

function vcPonerPendiente(opcion) {
  vcPendingOpciones.value.push({ opcion_id: opcion.id, nombre: opcion.nombre, precio_adicional: 0 })
}

async function vcGuardarNuevoTipo() {
  const tipoId = parseInt(vcAddTipoId.value)
  if (!tipoId || !vcPendingOpciones.value.length) return
  vcGuardando.value['nuevo'] = true
  try {
    await api.post(`/productos/${itemGestionar.value.producto_id}/variante-configs`, {
      tipo_variante_id: tipoId,
      items: vcPendingOpciones.value.map(o => ({
        opcion_id:        o.opcion_id,
        precio_adicional: o.precio_adicional || 0,
      })),
    })
    toast.success('Tipo de variante agregado.')
    vcAddTipoId.value       = ''
    vcPendingOpciones.value = []
    await cargarVarConfigs()
    await _recargarCardVariantes(itemGestionar.value.producto_id)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al guardar.')
  } finally {
    vcGuardando.value['nuevo'] = false
  }
}

// Quitar un tipo del producto abre su propia hoja (TipoQuitarDelProducto):
// dice qué tiene y deja reemplazarlo por otro tipo. Antes era el confirm() del
// navegador y se borraba todo (usuario, 2026-12-09).
const vcQuitandoTipo = ref(null)   // { productoId, tipoId }

function vcQuitarTipo(tipoId) {
  vcQuitandoTipo.value = { productoId: itemGestionar.value.producto_id, tipoId }
}

async function vcTipoQuitado() {
  const pid = vcQuitandoTipo.value?.productoId
  vcQuitandoTipo.value = null
  await cargarVarConfigs()
  if (pid) await _recargarCardVariantes(pid)
}

async function _recargarCardVariantes(pid) {
  delete vcConfigsCard.value[pid]
  await cargarVCConfigsCard({ producto_id: pid })
}

function abrirStockVarConfig(item, grupo, inventoryItem = null) {
  vcStockItem.value     = { config: item, grupo }
  vcStockBaseItem.value = inventoryItem ?? itemGestionar.value
  vcStockCant.value     = 1
  vcStockMotivo.value   = ''
  vcStockError.value    = ''
  vcStockModo.value     = 'agregar'
  vcStockModal.value    = true
}

async function guardarStockVarConfig() {
  vcStockError.value = ''
  if (vcStockCant.value < 1) {
    vcStockError.value = 'Ingresa una cantidad válida.'
    return
  }
  vcStockLoad.value = true
  try {
    const endpoint = vcStockModo.value === 'quitar'
      ? '/inventario/variante-configs/salida'
      : '/inventario/variante-configs/entrada'
    await api.post(endpoint, {
      config_id: vcStockItem.value.config.id,
      tienda_id: tiendaId.value,
      cantidad:  vcStockCant.value,
      motivo:    vcStockMotivo.value || undefined,
    })
    vcStockModal.value = false
    const pid = vcStockBaseItem.value?.producto_id
    if (pid) {
      delete vcConfigsCard.value[pid]
      await cargarVCConfigsCard({ producto_id: pid })
      if (itemGestionar.value?.producto_id === pid) await cargarVarConfigs()
    } else {
      await cargarVarConfigs()
    }
  } catch (e) {
    vcStockError.value = e.response?.data?.message ?? 'Error al actualizar stock.'
  } finally {
    vcStockLoad.value = false
  }
}

// Lo de toda la página de una vez (antes, hasta dos peticiones por tarjeta). Si
// falla, o el servidor todavía no conoce esta ruta, cada tarjeta pide lo suyo.
async function cargarDetalleTarjetas(items) {
  const conTelas = (i) => i.producto?.es_tapizado || i.producto?.tiene_tallas
  const faltan   = items.filter(i => vcConfigsCard.value[i.producto_id] === undefined)
  const telas    = items.filter(i => conTelas(i) && variantesData.value[i.producto_id] === undefined)
  const ids      = [...new Set([...faltan, ...telas].map(i => i.producto_id))]
  if (!ids.length) return
  const tienda = tiendaId.value
  // Las bolsas del momento: si mientras tanto se recarga la lista o se cambia de
  // tienda, esta respuesta ya no es de lo que se está viendo.
  const bolsaTelas = variantesData.value
  const bolsaVc    = vcConfigsCard.value
  faltan.forEach(i => { vcConfigsCardCargando.value[i.producto_id] = true })
  telas.forEach(i => { varianteCargando.value[i.producto_id] = true })
  const apagar = () => {
    faltan.forEach(i => { vcConfigsCardCargando.value[i.producto_id] = false })
    telas.forEach(i => { varianteCargando.value[i.producto_id] = false })
  }
  try {
    const { data } = await conReintento(() => getDetalleTarjetas(
      ids, telas.map(i => i.producto_id), esVistaGlobal.value ? null : tienda))
    if (bolsaTelas !== variantesData.value || bolsaVc !== vcConfigsCard.value) return
    apagar()
    // Lo que ya pidió otra cosa (Gestionar, una entrada de stock) es más nuevo.
    for (const [pid, filas] of Object.entries(data.variantes)) variantesData.value[pid] ??= filas
    for (const [pid, grupos] of Object.entries(data.configs)) vcConfigsCard.value[pid] ??= grupos.filter(g => g.items.length > 0)
  } catch (e) {
    console.warn('[inventario] No se cargó el detalle de las tarjetas:', e?.response?.status ?? e?.message)
    if (bolsaTelas !== variantesData.value || bolsaVc !== vcConfigsCard.value) return
    apagar()
    telas.forEach(cargarVariantes)
    faltan.forEach(cargarVCConfigsCard)
  }
}

async function cargarVCConfigsCard(item) {
  const pid = item.producto_id
  if (vcConfigsCard.value[pid] !== undefined) return
  vcConfigsCardCargando.value[pid] = true
  try {
    const params = tiendaId.value && tiendaId.value !== 'todas' ? { tienda_id: tiendaId.value } : {}
    // silencioso: igual que cargarVariantes, es relleno de una tarjeta ya visible
    const { data } = await colaTarjetas(() => conReintento(() =>
      api.get(`/productos/${pid}/variante-configs`, { params, silencioso: true })))
    vcConfigsCard.value[pid] = data.filter(g => g.items.length > 0)
  } catch (e) {
    // Sin las medidas la tarjeta se ve igual; no queda marcada como cargada,
    // así que la próxima vez que haga falta se vuelve a pedir.
    console.warn(`[inventario] No se cargaron las medidas del producto ${pid}:`, e?.response?.status ?? e?.message)
  } finally {
    vcConfigsCardCargando.value[pid] = false
  }
}

// ── Variantes ─────────────────────────────────────────────────────────────────
const variantesCardAbiertas = ref({})   // { producto_id: bool } — chips desplegados en la tarjeta
const variantesData      = ref({})   // { producto_id: Variante[] }
const varianteCargando   = ref({})   // { producto_id: bool }

// En la tarjeta, colapsado, solo se muestran las primeras N variantes (las de
// más stock). Un tapizado puede tener decenas de telas × colores × medidas y
// pintarlas todas convierte la tarjeta en un muro de pastillas.
const PREVIEW_VARIANTES = 6

const mostrarStockVariante   = ref(false)
const varianteStockItem      = ref(null)   // { variante, productoId }
const varianteStockCantidad  = ref(1)
const varianteStockMotivo    = ref('')
const varianteStockLoading   = ref(false)
const varianteStockError     = ref('')

// ── Eliminar (desactivar) variante ────────────────────────────────────────────
const mostrarEliminarVariante = ref(false)
const eliminarVarianteUso     = ref(null)   // { stock_total, stock, combos, ordenes_count, ordenes }
const eliminarVarianteCargando = ref(false) // cargando el resumen de uso
const eliminarVarianteLoading  = ref(false) // ejecutando el borrado
// Reemplazar por otra variante del mismo producto, como los materiales de Costos
// (usuario, 2026-12-07). El stock se junta en la otra y lo vivo pasa a ella.
const eliminarVarianteModo      = ref('dejar')   // 'reemplazar' | 'dejar'
const eliminarVarianteReemplazo = ref('')
const eliminarVarianteSeguro    = ref(false)
const nombreVariante = v => [v?.medida, v?.marca, v?.marca_tela, v?.nombre_color].filter(Boolean).join(' · ') || 'Sin nombre'
const eliminarVarianteDestino = computed(() => eliminarVarianteModo.value === 'reemplazar'
  ? (eliminarVarianteUso.value?.otras ?? []).find(o => o.id === Number(eliminarVarianteReemplazo.value)) ?? null
  : null)
// Las otras variantes para la lista con buscador: nombre, foto y cuántas tiene.
const opcionesReemplazoVariante = computed(() => (eliminarVarianteUso.value?.otras ?? []).map(o => ({
  id: o.id,
  nombre: nombreVariante(o),
  foto: o.foto_url,
  detalle: o.stock ? `${o.stock} en inventario` : 'Sin stock',
})))
const puedeEliminarVariante = computed(() => !eliminarVarianteLoading.value && eliminarVarianteSeguro.value
  && (eliminarVarianteModo.value !== 'reemplazar' || !!eliminarVarianteDestino.value))

async function abrirEliminarVariante() {
  const v   = varianteStockItem.value?.variante
  const pid = varianteStockItem.value?.item?.producto_id
  if (!v || !pid) return
  mostrarEliminarVariante.value  = true
  eliminarVarianteUso.value      = null
  eliminarVarianteModo.value      = 'dejar'
  eliminarVarianteReemplazo.value = ''
  eliminarVarianteSeguro.value    = false
  eliminarVarianteCargando.value = true
  try {
    const { data } = await getVarianteUso(pid, v.id)
    eliminarVarianteUso.value = data
    if (data.otras?.length) eliminarVarianteModo.value = 'reemplazar'
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cargar el uso de la variante.')
    mostrarEliminarVariante.value = false
  } finally {
    eliminarVarianteCargando.value = false
  }
}

async function confirmarEliminarVariante() {
  const v   = varianteStockItem.value?.variante
  const pid = varianteStockItem.value?.item?.producto_id
  if (!v || !pid || !puedeEliminarVariante.value) return
  eliminarVarianteLoading.value = true
  try {
    const destino = eliminarVarianteDestino.value
    await eliminarVariante(pid, v.id, destino?.id ?? null)
    toast.success(destino ? `Variante eliminada: lo suyo pasó a "${nombreVariante(destino)}".` : 'Variante eliminada.')
    mostrarEliminarVariante.value = false
    mostrarStockVariante.value    = false
    const { data } = await getVariantes(pid, esVistaGlobal.value ? null : tiendaId.value)
    variantesData.value[pid] = data
  } catch (e) {
    toast.error(e.response?.data?.errors?.reemplazar_con_id?.[0] ?? e.response?.data?.message ?? 'Error al eliminar la variante.')
  } finally {
    eliminarVarianteLoading.value = false
  }
}

const mostrarNuevaVariante  = ref(false)
const varianteProdId        = ref(null)
const varianteTipoTalla     = ref(false)
const formVariante          = ref({
  marca: '', marcaManual: '',
  marca_tela: '', telaManual: '',
  nombre_color: '', colorManual: '',
})
const formVarianteTalla     = ref({ medida: '', precio_variante: '' })
const varianteCreandoLoad   = ref(false)
const varianteCreandoError  = ref('')

const tiposTelaOpciones = computed(() =>
  formVariante.value.marca && formVariante.value.marca !== 'Otro'
    ? tiposTelaDeM(formVariante.value.marca)
    : []
)
const coloresOpciones = computed(() =>
  formVariante.value.marca && formVariante.value.marca !== 'Otro' &&
  formVariante.value.marca_tela && formVariante.value.marca_tela !== 'Otro'
    ? coloresDeTela(formVariante.value.marca, formVariante.value.marca_tela)
    : []
)
const marcaFinal = computed(() =>
  formVariante.value.marca === 'Otro' ? formVariante.value.marcaManual : formVariante.value.marca
)
const telaFinal = computed(() =>
  formVariante.value.marca_tela === 'Otro' ? formVariante.value.telaManual : formVariante.value.marca_tela
)
const colorFinal = computed(() =>
  formVariante.value.nombre_color === 'Otro' ? formVariante.value.colorManual : formVariante.value.nombre_color
)

async function cargarVariantes(item) {
  const pid = item.producto_id
  if (variantesData.value[pid] !== undefined) return
  varianteCargando.value[pid] = true
  try {
    // silencioso: se pide una por tarjeta ya pintada; la tarjeta avisa por su
    // cuenta con varianteCargando y no hay que encender la S global otra vez.
    const { data } = await colaTarjetas(() => conReintento(() =>
      getVariantes(pid, esVistaGlobal.value ? null : tiendaId.value, true)))
    variantesData.value[pid] = data
  } catch (e) {
    console.warn(`[inventario] No se cargaron las telas del producto ${pid}:`, e?.response?.status ?? e?.message)
  } finally {
    varianteCargando.value[pid] = false
  }
}

function toggleVariantesCard(pid) {
  variantesCardAbiertas.value[pid] = !variantesCardAbiertas.value[pid]
}

// Con stock primero y de más a menos; se desempata por tela y color para que el
// orden no baile entre recargas.
const _ordenVariante = (a, b) =>
  (b.stock_libre ?? 0) - (a.stock_libre ?? 0)
  || (a.marca_tela ?? '').localeCompare(b.marca_tela ?? '', 'es')
  || (a.nombre_color ?? a.medida ?? '').localeCompare(b.nombre_color ?? b.medida ?? '', 'es')

function variantesOrdenadas(item) {
  return [...(variantesData.value[item.producto_id] ?? [])].sort(_ordenVariante)
}

function variantesConStock(item) {
  return (variantesData.value[item.producto_id] ?? []).filter(v => (v.stock_libre ?? 0) > 0).length
}

function varianteKey(v) {
  return (v._config_id !== undefined && v._config_id !== null)
    ? `cfg-${v._config_id}-v${v.id}`
    : `var-${v.id}`
}

function etiquetaBaseVariante(v, item) {
  return esTalla(item) ? v.medida : [v.marca_tela, v.nombre_color].filter(Boolean).join(' · ')
}

function tituloVariante(v, item) {
  const nombre = esTalla(item)
    ? v.medida
    : [v.marca, v.marca_tela, v.nombre_color, v._config_label].filter(Boolean).join(' · ')
  return nombre + ((!esVistaGlobal.value && puedeGestionar.value) ? ' — clic para agregar stock' : '')
}

/**
 * Variantes de tela agrupadas por tipo de tela (Chenille, Lino…), cada grupo
 * con las que tienen stock primero. Los productos por talla no se agrupan.
 * Si al final solo hay un tipo, se quita el encabezado: no distingue nada.
 */
function gruposVariante(item) {
  const lista = variantesOrdenadas(item)
  if (esTalla(item)) return [{ nombre: '', items: lista }]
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

/**
 * Lo que se pinta en la tarjeta: colapsada, un solo bloque con las primeras
 * PREVIEW_VARIANTES y un "+N más"; abierta, los grupos por tipo de tela.
 */
function variantesTarjeta(item) {
  const lista = variantesOrdenadas(item)
  if (!variantesCardAbiertas.value[item.producto_id] && lista.length > PREVIEW_VARIANTES) {
    return [{
      nombre: '',
      items: lista.slice(0, PREVIEW_VARIANTES),
      resto: lista.length - PREVIEW_VARIANTES,
    }]
  }
  return gruposVariante(item)
}

const varianteStockSinAsignar = computed(() => {
  if (!varianteStockItem.value) return 0
  const { productoId, item } = varianteStockItem.value
  const baseDisp = item?.cantidad_disponible ?? 0
  const variantes = variantesData.value[productoId] ?? []
  const totalAsignado = variantes.reduce((s, v) => s + (v.stock_disponible ?? 0), 0)
  return Math.max(0, baseDisp - totalAsignado)
})

function abrirStockVariante(variante, item) {
  // Si el producto tiene variantes personalizadas, abrir modal de combo
  if (vcConfigsCard.value[item.producto_id]?.length > 0) {
    abrirCombModal(variante, item)
    return
  }
  varianteStockItem.value   = { variante, productoId: item.producto_id, item }
  varianteStockCantidad.value = 1
  varianteStockMotivo.value  = ''
  varianteStockError.value   = ''
  varianteStockModo.value    = 'agregar'
  mostrarStockVariante.value = true
}

const varianteStockModo = ref('agregar')  // 'agregar' | 'quitar'

// ── Modal combinación tela × variante personalizada ───────────────────────────
const combModal              = ref(false)
const combModalProdId        = ref(null)
const combModalItem          = ref(null)
const combModalVarianteId    = ref(null)
const combModalConfigId      = ref(null)
const combModalCant          = ref(1)
const combModalMotivo        = ref('')
const combModalError         = ref('')
const combModalLoad          = ref(false)
const combModalCatalogoTelas  = ref([])          // todos los telas del catálogo
const combModalSelectedTelaId = ref(null)        // catalogo_telas.id seleccionado
const combModalModo           = ref('agregar')   // 'agregar' | 'quitar'

/**
 * Cuánto queda del producto sin repartir entre telas.
 *
 * Es el mismo tope que aplica el servidor: el stock base menos todo lo que ya
 * está asignado a alguna tela (esté o no dentro de una medida).
 */
const combModalSinAsignar = computed(() => {
  if (!combModalProdId.value) return 0
  const base = combModalItem.value?.cantidad_disponible ?? 0
  const asignado = (variantesData.value[combModalProdId.value] ?? [])
    .reduce((s, v) => s + (v.stock_disponible ?? 0), 0)
  return Math.max(0, base - asignado)
})

/** Lo que hay de esta tela suelta, fuera de cualquier medida. */
const combModalSueltasDeLaTela = computed(() => {
  if (!combModalVarianteId.value || !combModalProdId.value) return 0
  const entry = (variantesData.value[combModalProdId.value] ?? []).find(
    v => v.id === combModalVarianteId.value && !v._config_id
  )
  return entry?.stock_libre ?? 0
})

const combModalQuitarMax = computed(() => {
  if (!combModalVarianteId.value || !combModalProdId.value) return 0
  // Sin medida se quita de lo que la tela tiene suelto.
  if (!combModalConfigId.value) return combModalSueltasDeLaTela.value
  const entry = (variantesData.value[combModalProdId.value] ?? []).find(
    c => c.id === combModalVarianteId.value && c._config_id === combModalConfigId.value
  )
  return entry?.stock_libre ?? 0
})

function seleccionarCatalogoTela(ct) {
  combModalSelectedTelaId.value = ct.id
  combModalCant.value = 1
  const variantesProducto = variantesData.value[combModalProdId.value] ?? []
  const existing = variantesProducto.find(v =>
    v.marca === ct.marca && v.marca_tela === ct.tipo && v.nombre_color === ct.color
  )
  combModalVarianteId.value = existing?.id ?? null
}

const combModalMaxCant = computed(() => {
  if (!combModalProdId.value) return 0
  // Sin medida el tope es lo que quede del producto sin repartir.
  if (!combModalConfigId.value) return combModalSinAsignar.value
  const vcGroups = vcConfigsCard.value[combModalProdId.value] ?? []
  let customTotal = 0
  for (const g of vcGroups) {
    const optItem = g.items.find(i => i.id === combModalConfigId.value)
    if (optItem) { customTotal = optItem.stock_disponible ?? 0; break }
  }
  const usadoPorCombos = (variantesData.value[combModalProdId.value] ?? [])
    .filter(c => c._config_id === combModalConfigId.value)
    .reduce((s, c) => s + (c.stock_disponible ?? 0), 0)
  return Math.max(0, customTotal - usadoPorCombos)
})

async function abrirCombModal(variante, item) {
  combModalProdId.value      = item.producto_id
  combModalItem.value        = item
  combModalVarianteId.value  = variante.id
  combModalConfigId.value    = variante._config_id ?? null
  combModalCant.value        = 1
  combModalMotivo.value      = ''
  combModalError.value       = ''
  combModalModo.value        = 'agregar'
  combModalCatalogoTelas.value  = []
  combModalSelectedTelaId.value = null
  combModal.value            = true
  try {
    const { data } = await api.get('/inventario-telas')
    combModalCatalogoTelas.value = data
    // Pre-seleccionar la tela del chip clickeado
    const pre = data.find(ct =>
      ct.marca === variante.marca &&
      ct.tipo  === variante.marca_tela &&
      ct.color === variante.nombre_color
    )
    if (pre) combModalSelectedTelaId.value = pre.id
  } catch { combModalCatalogoTelas.value = [] }
}

async function guardarCombinacion() {
  combModalError.value = ''
  if (!combModalSelectedTelaId.value) { combModalError.value = 'Selecciona un tipo de tela.'; return }
  if (combModalCant.value < 1)         { combModalError.value = 'Cantidad inválida.'; return }
  combModalLoad.value = true
  try {
    let varianteId = combModalVarianteId.value
    // Si la tela seleccionada no tiene variante vinculada al producto, crearla
    if (!varianteId) {
      const ct = combModalCatalogoTelas.value.find(t => t.id === combModalSelectedTelaId.value)
      if (!ct) { combModalError.value = 'Tela no encontrada.'; return }
      const { data: nv } = await api.post(`/productos/${combModalProdId.value}/variantes`, {
        marca: ct.marca, marca_tela: ct.tipo, nombre_color: ct.color,
      })
      varianteId = nv.id
      combModalVarianteId.value = varianteId
    }

    // Sin opción elegida la tela va al producto tal cual, no a una medida:
    // ése es otro par de endpoints, los de la variante suelta.
    const alProductoBase = !combModalConfigId.value
    const endpoint = alProductoBase
      ? (combModalModo.value === 'quitar' ? '/inventario/variantes/salida' : '/inventario/variantes/entrada')
      : (combModalModo.value === 'quitar' ? '/inventario/variante-combinaciones/salida' : '/inventario/variante-combinaciones/entrada')

    await api.post(endpoint, {
      variante_id: varianteId,
      config_id:   alProductoBase ? undefined : combModalConfigId.value,
      tienda_id:   tiendaId.value,
      cantidad:    combModalCant.value,
      motivo:      combModalMotivo.value || undefined,
    })
    combModal.value = false
    const pid = combModalProdId.value
    delete variantesData.value[pid]
    delete vcConfigsCard.value[pid]
    const invItem = inventario.value.find(i => i.producto_id === pid)
    if (invItem) {
      await cargarVariantes(invItem)
      await cargarVCConfigsCard(invItem)
    }
  } catch (e) {
    combModalError.value = e.response?.data?.message ?? 'Error al guardar.'
  } finally {
    combModalLoad.value = false
  }
}

async function guardarStockVariante() {
  varianteStockError.value  = ''
  if (varianteStockCantidad.value < 1) {
    varianteStockError.value = 'Ingresa una cantidad válida.'
    return
  }
  varianteStockLoading.value = true
  try {
    const endpoint = varianteStockModo.value === 'quitar'
      ? '/inventario/variantes/salida'
      : null
    if (endpoint) {
      await api.post(endpoint, {
        variante_id: varianteStockItem.value.variante.id,
        tienda_id:   tiendaId.value,
        cantidad:    varianteStockCantidad.value,
        motivo:      varianteStockMotivo.value || undefined,
      })
    } else {
      await addStockVariante({
        variante_id: varianteStockItem.value.variante.id,
        tienda_id:   tiendaId.value,
        cantidad:    varianteStockCantidad.value,
        motivo:      varianteStockMotivo.value || undefined,
      })
    }
    mostrarStockVariante.value = false
    const pid = varianteStockItem.value.productoId
    const { data } = await getVariantes(pid, tiendaId.value)
    variantesData.value[pid] = data
  } catch (e) {
    varianteStockError.value = e.response?.data?.message ?? 'Error al actualizar stock.'
  } finally {
    varianteStockLoading.value = false
  }
}

function abrirNuevaVariante(item) {
  varianteProdId.value       = item.producto_id
  varianteTipoTalla.value    = esTalla(item)
  formVariante.value         = { marca: '', marcaManual: '', marca_tela: '', telaManual: '', nombre_color: '', colorManual: '' }
  formVarianteTalla.value    = { medida: '', precio_variante: '' }
  varianteCreandoError.value = ''
  mostrarNuevaVariante.value = true
}

async function guardarNuevaVariante() {
  varianteCreandoError.value = ''

  if (varianteTipoTalla.value) {
    if (!formVarianteTalla.value.medida.trim()) {
      varianteCreandoError.value = 'Ingresa la medida (ej: 1.60x1.90).'
      return
    }
    varianteCreandoLoad.value = true
    try {
      await crearVariante(varianteProdId.value, {
        medida:          formVarianteTalla.value.medida.trim(),
        precio_variante: formVarianteTalla.value.precio_variante || null,
      })
      mostrarNuevaVariante.value = false
      const { data } = await getVariantes(varianteProdId.value, esVistaGlobal.value ? null : tiendaId.value)
      variantesData.value[varianteProdId.value] = data
    } catch (e) {
      varianteCreandoError.value = e.response?.data?.message ?? 'Error al crear variante.'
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
    await crearVariante(varianteProdId.value, {
      marca:        marcaFinal.value,
      marca_tela:   telaFinal.value,
      nombre_color: colorFinal.value,
    })
    mostrarNuevaVariante.value = false
    const { data } = await getVariantes(varianteProdId.value, esVistaGlobal.value ? null : tiendaId.value)
    variantesData.value[varianteProdId.value] = data
  } catch (e) {
    varianteCreandoError.value = e.response?.data?.message ?? 'Error al crear variante.'
  } finally {
    varianteCreandoLoad.value = false
  }
}

const { listen } = useRealtime()
const toast = useToast()

// ── Traslados pendientes de validación (vendedor validador) ───────────────────
const trasladosPend        = ref([])
const tPendAbiertos        = ref({})
const tPendRechazando      = ref({})
const tPendModalRechazar   = ref(null)
const tPendNotasRechazar   = ref('')
const tPendRechazandoLoad  = ref(false)

// Modal aceptar con cantidades por item
const tPendModalAceptar   = ref(null)   // traslado que se está aceptando
const tPendCantidades     = ref({})     // { item.id: cantidad_aceptada }
const tPendAceptandoLoad  = ref(false)

async function cargarTrasladosPendientes() {
  // Se pregunta siempre: el servidor solo devuelve los que le tocan a uno.
  // Quien recibe puede ser un vendedor, quien maneja la Reserva o un
  // supervisor; antes al supervisor le llegaba el aviso y en Inventario no
  // le salía nada para aceptar.
  try {
    const { data } = await getTrasladosPendientes()
    trasladosPend.value = data
  } catch {}
}

function tPendAbrirAceptar(tr) {
  tPendModalAceptar.value = tr
  const cantidades = {}
  for (const item of tr.items ?? []) {
    cantidades[item.id] = item.cantidad
  }
  tPendCantidades.value = cantidades
}

async function tPendConfirmarAceptar() {
  const tr = tPendModalAceptar.value
  if (!tr) return
  tPendAceptandoLoad.value = true
  try {
    const items = (tr.items ?? []).map(item => ({
      id: item.id,
      cantidad_aceptada: tPendCantidades.value[item.id] ?? item.cantidad,
    }))
    await aceptarTraslado(tr.id, { items })
    trasladosPend.value = trasladosPend.value.filter(t => t.id !== tr.id)
    cargarInventario(true)
    toast.success(`Traslado #${tr.id} aceptado. Inventario actualizado.`)
    tPendModalAceptar.value = null
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al aceptar el traslado.')
  } finally {
    tPendAceptandoLoad.value = false
  }
}

async function tPendConfirmarRechazar() {
  if (!tPendModalRechazar.value) return
  tPendRechazandoLoad.value = true
  try {
    await rechazarTraslado(tPendModalRechazar.value.id, tPendNotasRechazar.value || null)
    trasladosPend.value = trasladosPend.value.filter(t => t.id !== tPendModalRechazar.value.id)
    toast.info(`Traslado #${tPendModalRechazar.value.id} rechazado.`)
    tPendModalRechazar.value = null
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al rechazar.')
  } finally {
    tPendRechazandoLoad.value = false
  }
}

onMounted(async () => {
  // Las categorías solo hacen esperar si hay una recordada (puede que ya no
  // exista); las tiendas, si no hay ninguna escogida. Lo demás va a la vez.
  const listas = [cargarTiendas(), cargarCategorias()]
  cargarTrasladosPendientes()
  if (!tiendaId.value) await listas[0]
  if (categoriaFiltro.value) await listas[1]
  if (tiendaId.value) {
    // La categoría puede venir recordada de antes: su total también (y en
    // "Todas", el de todo el inventario).
    cargarResumenCategoria()
    await cargarInventario(true)
  }

  listen('inventario', 'inventario.actualizado', (e) => {
    // Recargar solo si el evento es de la tienda que se está viendo
    const tiendaActual = String(tiendaId.value)
    if (tiendaActual === 'todas' || tiendaActual === String(e.tienda_id)) {
      // Limpiar cache de variantes para que se recarguen al expandir
      variantesData.value = {}
      variantesCardAbiertas.value = {}
      vcConfigsCard.value = {}
      cargarInventario(true)
      cargarResumenCategoria({ silencioso: true })
    }
  })

  // Auto-abrir historial desde notificación
  const queryAbrir = route.query.abrir
  if (queryAbrir) {
    const ids = queryAbrir.split(',').map(Number).filter(Boolean)
    const wait = setInterval(() => {
      const item = inventario.value.find(i => ids.includes(i.producto_id))
      if (item) {
        clearInterval(wait)
        abrirHistorial(item)
      }
    }, 200)
    setTimeout(() => clearInterval(wait), 10000)
  }
})
</script>

<template>
  <div class="p-4 pantalla space-y-3 pb-8">
    <!-- Header — en móvil los botones bajan a su propia línea en vez de
         desbordar la pantalla hacia la derecha -->
    <div class="flex flex-wrap items-center gap-2">
      <!-- En móvil ocupa la línea entera y empuja los botones abajo; desde sm
           comparte línea con ellos como antes -->
      <div class="flex items-center gap-2 w-full sm:w-auto sm:flex-1">
        <BotonAtras />
        <h2 class="text-lg font-bold text-gray-800">Inventario</h2>
      </div>
      <button
        v-if="tiendaId && inventario.length"
        @click="exportarExcelInventario"
        :disabled="exportando"
        title="Descargar Excel (todo el inventario del filtro actual)"
        class="flex-shrink-0 flex items-center gap-1.5 bg-green-600 text-white text-sm font-semibold px-3 py-2 rounded-lg hover:bg-green-700 disabled:opacity-50 transition-colors whitespace-nowrap"
      >
        <ArrowDownTrayIcon class="w-4 h-4 flex-shrink-0" />
        {{ exportando ? '...' : 'Excel' }}
      </button>
      <button
        v-if="auth.isSupervisor"
        @click="mostrarVariantes = true"
        class="flex-shrink-0 flex items-center gap-1.5 bg-white border border-gray-300 text-gray-700 text-sm font-semibold px-3 py-2 rounded-lg hover:bg-gray-50 transition-colors whitespace-nowrap"
      >
        <PlusIcon class="w-4 h-4 flex-shrink-0" />
        Variantes
      </button>
      <button
        v-if="auth.isSupervisor"
        @click="mostrarPromociones = true"
        title="Rebajas por tienda y por fechas"
        class="flex-shrink-0 flex items-center gap-1.5 bg-white border border-gray-300 text-gray-700 text-sm font-semibold px-3 py-2 rounded-lg hover:bg-gray-50 transition-colors whitespace-nowrap"
      >
        <TagIcon class="w-4 h-4 flex-shrink-0" />
        Promociones
      </button>
      <button
        v-if="auth.isSupervisor"
        @click="mostrarCategorias = true"
        title="Renombrar o juntar categorías"
        class="flex-shrink-0 flex items-center gap-1.5 bg-white border border-gray-300 text-gray-700 text-sm font-semibold px-3 py-2 rounded-lg hover:bg-gray-50 transition-colors whitespace-nowrap"
      >
        <RectangleStackIcon class="w-4 h-4 flex-shrink-0" />
        Categorías
      </button>
      <button
        v-if="auth.isSupervisor"
        @click="abrirDescuadres"
        title="Productos donde &quot;Apartado&quot; no coincide con lo real"
        class="flex-shrink-0 flex items-center gap-1.5 bg-white border border-gray-300 text-gray-700 text-sm font-semibold px-3 py-2 rounded-lg hover:bg-gray-50 transition-colors whitespace-nowrap"
      >
        <ExclamationTriangleIcon class="w-4 h-4 flex-shrink-0" />
        Descuadres
      </button>
      <button
        v-if="auth.puedeCrearProductos"
        @click="abrirAgregarProducto"
        class="flex-shrink-0 flex items-center gap-1.5 bg-blue-600 text-white text-sm font-semibold px-3 py-2 rounded-lg hover:bg-blue-700 transition-colors whitespace-nowrap"
      >
        <PlusIcon class="w-4 h-4 flex-shrink-0" />
        Producto
      </button>
    </div>

    <div class="space-y-4 lg:space-y-0 lg:grid lg:grid-cols-[20rem_minmax(0,1fr)] lg:gap-3 lg:items-end">
    <!-- Selector de tienda -->
    <div>
      <label class="block text-xs font-medium text-gray-500 mb-1">Tienda</label>
      <select
        v-model="tiendaId"
        @change="categoriaFiltro = ''; resumenCategoria = null; if (tiendaId === 'todas' && existenciaInv === 'bajo_minimo') existenciaInv = ''; cargarInventario(true); cargarResumenCategoria()"
        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
      >
        <option value="">Seleccionar tienda...</option>
        <option value="todas">Todas las tiendas</option>
        <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
      </select>
    </div>

    <!-- Buscador -->
    <Buscador
      v-model="busqueda"
      placeholder="Buscar por nombre o categoría..."
      v-if="tiendaId" fuente="productos" :sin-resultados="!loading && !inventario.length" @buscar="cargarInventario(true)"
    />
    </div>

    <!-- Filtro por categoría -->
    <FilaDesliza v-if="tiendaId && categoriasDisponibles.length" class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide">
      <button
        @click="seleccionarCategoria('')"
        :class="[
          'shrink-0 px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors',
          categoriaFiltro === ''
            ? 'bg-blue-600 text-white border-blue-600'
            : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400'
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
            ? 'bg-blue-600 text-white border-blue-600'
            : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400'
        ]"
      >
        {{ CATEGORY_LABELS[cat] ?? cat }}
      </button>
    </FilaDesliza>

    <!-- Ordenar y existencias: aplican a "Todas" y a cada categoría -->
    <div v-if="tiendaId" class="flex items-center gap-2">
      <div class="relative flex-shrink-0">
        <button
          type="button"
          @click="ordenAbierto = !ordenAbierto"
          :class="['flex items-center gap-1.5 rounded-full border pl-2.5 pr-2 py-1.5 text-xs font-semibold transition-colors',
            ordenInv !== 'stock_desc' ? 'border-blue-500 text-blue-600 bg-white' : 'border-gray-300 text-gray-700 bg-white hover:border-gray-400']"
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
              v-for="o in ORDENES_INV"
              :key="o.valor"
              type="button"
              @click="elegirOrden(o.valor)"
              :class="['w-full flex items-center justify-between gap-2 px-3 py-2 text-sm text-left hover:bg-gray-50',
                ordenInv === o.valor ? 'text-blue-600 font-semibold' : 'text-gray-700']"
            >
              {{ o.largo }}
              <CheckIcon v-if="ordenInv === o.valor" class="w-4 h-4 flex-shrink-0" />
            </button>
          </div>
        </template>
      </div>

      <div class="w-px h-5 bg-gray-200 flex-shrink-0" />

      <FilaDesliza class="flex gap-1.5 overflow-x-auto scrollbar-hide">
        <button
          v-for="e in EXISTENCIAS_INV"
          :key="e.valor"
          type="button"
          @click="elegirExistencia(e.valor)"
          :class="['shrink-0 rounded-full border px-2.5 py-1.5 text-xs font-semibold transition-colors',
            existenciaInv === e.valor ? 'border-blue-500 text-blue-600 bg-white' : 'border-gray-200 text-gray-500 bg-white hover:border-gray-300']"
        >{{ e.texto }}</button>
      </FilaDesliza>
    </div>

    <!-- Total de la categoría: la lista de abajo llega paginada, así que este
         número no sale de sumar lo que ya cargó en pantalla -- es una consulta
         aparte contra toda la categoría (ver cargarResumenCategoria).
         Mientras se busca se quita: lo encontrado tiene que quedar arriba. -->
    <div v-if="tiendaId && !busqueda.trim()" class="bg-white border border-gray-200 rounded-xl p-3">
      <div v-if="cargandoResumenCategoria" class="flex items-center gap-2 text-xs text-gray-400 py-1">
        <IconoS class="w-3.5 h-3.5 text-blue-500" />
        Calculando el total...
      </div>
      <template v-else-if="resumenCategoria">
        <div class="flex items-start justify-between gap-2">
          <p class="text-sm font-semibold text-gray-800">
            {{ categoriaFiltro ? (CATEGORY_LABELS[categoriaFiltro] ?? categoriaFiltro) : 'Todo el inventario' }}
            <span class="font-normal text-gray-400">
              · {{ resumenCategoria.productos }} producto{{ resumenCategoria.productos === 1 ? '' : 's' }}
            </span>
          </p>
          <!-- Ver u ocultar la plata (solo supervisor; queda en su cuenta) -->
          <label v-if="puedeVerPlata" class="flex items-center gap-1.5 flex-shrink-0 cursor-pointer select-none">
            <span class="text-xs text-gray-500">Ver valor</span>
            <button
              type="button" role="switch" :aria-checked="mostrarPlata" aria-label="Ver el valor en plata del inventario"
              :disabled="guardandoVerPlata" @click="alternarVerPlata"
              :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0 disabled:opacity-50',
                mostrarPlata ? 'bg-blue-600' : 'bg-gray-300']"
            >
              <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform',
                mostrarPlata ? 'translate-x-5' : 'translate-x-0.5']" />
            </button>
          </label>
        </div>

        <!-- Cuánta plata hay: unidades × precio de venta, cada variante a su
             precio (la 1.60 vale lo de la 1.60). Solo el supervisor.
             Lo grande es lo DISPONIBLE (lo que se puede vender); lo apartado ya
             lo compró un cliente y está esperando entrega (dueño, 2026-11-06). -->
        <div v-if="verPlataInventario" class="mt-2 rounded-lg border border-emerald-200 px-3 py-2">
          <p class="text-xs text-gray-500">
            Disponible para vender {{ esVistaGlobal ? 'en todas las tiendas' : 'en esta tienda' }} (a precio de venta)
          </p>
          <p class="text-xl font-bold text-emerald-700 leading-tight">{{ pesos(resumenCategoria.valor_libre) }}</p>
          <div class="mt-1 space-y-0.5 text-xs text-gray-500">
            <p class="flex justify-between gap-2">
              <span>Apartado (comprado, sin entregar)</span>
              <span class="font-semibold text-gray-700 whitespace-nowrap">{{ pesos(resumenCategoria.valor_apartado) }}</span>
            </p>
            <p class="flex justify-between gap-2">
              <span>Total en {{ esVistaGlobal ? 'las tiendas' : 'la tienda' }}</span>
              <span class="font-semibold text-gray-700 whitespace-nowrap">{{ pesos(resumenCategoria.valor) }}</span>
            </p>
          </div>
          <p v-if="resumenCategoria.sin_marcar > 0" class="text-[11px] text-amber-600 mt-1 leading-snug">
            {{ resumenCategoria.sin_marcar }} unidad{{ resumenCategoria.sin_marcar === 1 ? '' : 'es' }}
            sin medida u opción marcada: se cuenta{{ resumenCategoria.sin_marcar === 1 ? '' : 'n' }} al precio del producto.
          </p>
        </div>
        <div class="grid grid-cols-3 gap-2 text-center mt-2">
          <div class="bg-gray-50 rounded-lg p-1.5">
            <p class="text-lg font-bold text-gray-800">{{ resumenCategoria.cantidad_disponible }}</p>
            <p class="text-xs text-gray-400">En tienda</p>
          </div>
          <div class="bg-gray-50 rounded-lg p-1.5">
            <p class="text-lg font-bold text-gray-500">{{ resumenCategoria.cantidad_reservada }}</p>
            <p class="text-xs text-gray-400">Apartado</p>
          </div>
          <div class="bg-gray-50 rounded-lg p-1.5">
            <p class="text-lg font-bold text-green-600">{{ resumenCategoria.stock_libre }}</p>
            <p class="text-xs text-gray-400">Disponible</p>
          </div>
        </div>

        <!-- Cuánto hay en cada tienda: mismo formato que ya usa cada tarjeta
             de producto en la vista global, para que se lea igual. -->
        <div v-if="esVistaGlobal && resumenCategoria.por_tienda.length" class="mt-2 space-y-1">
          <p class="text-xs text-gray-400">En cada tienda</p>
          <div class="flex flex-wrap gap-1.5">
            <span
              v-for="t in resumenCategoria.por_tienda"
              :key="t.tienda_id"
              :class="[
                'inline-flex items-baseline gap-1 px-2 py-1 rounded-lg text-xs border',
                t.stock_libre > 0
                  ? 'bg-green-50 border-green-200 text-green-800'
                  : 'bg-gray-50 border-gray-200 text-gray-400',
              ]"
              :title="t.cantidad_reservada > 0
                ? `${t.cantidad_disponible} en tienda · ${t.cantidad_reservada} apartado(s)`
                : `${t.cantidad_disponible} disponible(s)`"
            >
              <span class="font-semibold">{{ nombreCorto(t.tienda_nombre) }}</span>
              <span class="font-bold">{{ t.stock_libre }}</span>
              <span v-if="t.cantidad_reservada > 0" class="text-[10px] opacity-70">
                (+{{ t.cantidad_reservada }} apartado{{ t.cantidad_reservada === 1 ? '' : 's' }})
              </span>
              <span v-if="verPlataInventario && t.valor_libre > 0" class="font-semibold text-emerald-700"
                :title="`${pesos(t.valor_libre)} disponible` + (t.valor_apartado > 0 ? ` · ${pesos(t.valor_apartado)} apartado` : '')">
                · {{ pesosCortos(t.valor_libre) }}
              </span>
            </span>
          </div>
        </div>

        <!-- "Todas": cuánto hay en cada categoría. Tocar una la abre. -->
        <div v-if="!categoriaFiltro && verDesgloseCategorias && resumenCategoria.por_categoria?.length" class="mt-3">
          <p class="text-xs text-gray-400 mb-1">
            Por categoría<span v-if="verPlataInventario"> · disponible para vender</span>
          </p>
          <ul class="sm:grid sm:grid-cols-2 xl:grid-cols-3 sm:gap-x-8 divide-y divide-gray-100">
            <li v-for="c in resumenCategoria.por_categoria" :key="c.categoria">
              <button
                type="button"
                @click="categoriasDisponibles.includes(c.categoria) && seleccionarCategoria(c.categoria)"
                class="w-full flex items-center gap-2 py-1.5 text-left hover:bg-gray-50 rounded"
              >
                <span class="flex-1 min-w-0 truncate text-sm text-gray-700">
                  {{ CATEGORY_LABELS[c.categoria] ?? c.categoria }}
                </span>
                <span class="text-xs text-gray-500 whitespace-nowrap">
                  {{ c.unidades }} u.
                  <span v-if="c.apartadas > 0" class="text-gray-400">({{ c.apartadas }} apart.)</span>
                </span>
                <span v-if="verPlataInventario" class="w-24 text-right text-sm font-semibold text-emerald-700 whitespace-nowrap"
                  :title="`${pesos(c.valor_libre)} disponible` + (c.valor_apartado > 0 ? ` · ${pesos(c.valor_apartado)} apartado` : '')">
                  {{ pesosCortos(c.valor_libre) }}
                </span>
              </button>
            </li>
          </ul>
        </div>
      </template>
    </div>

    <!-- Compartir la sección con un cliente -->
    <div v-if="categoriaFiltro" class="bg-emerald-50 border border-emerald-200 rounded-xl px-3 py-2 space-y-1.5">
      <div class="flex items-center gap-2">
        <p class="text-xs text-emerald-800 flex-1 leading-snug">
          Manda <strong>{{ CATEGORY_LABELS[categoriaFiltro] ?? categoriaFiltro }}</strong> a un cliente:
          ve las fotos y los precios de esta sección, y de nada más.
        </p>
        <button v-if="puedeCompartir" @click="compartirSeccion"
          class="shrink-0 text-xs font-semibold text-emerald-700 bg-white border border-emerald-300 rounded-lg px-3 py-1.5 hover:bg-emerald-100 transition-colors">
          Compartir
        </button>
        <button @click="copiarLinkSeccion"
          class="shrink-0 text-xs font-semibold text-white bg-emerald-600 rounded-lg px-3 py-1.5 hover:bg-emerald-700 transition-colors">
          {{ copiado ? '¡Copiado!' : 'Copiar link' }}
        </button>
      </div>
      <!-- El link a la vista, por si el navegador no deja copiarlo solo. -->
      <input
        :value="linkSeccion(categoriaFiltro)"
        readonly
        @focus="$event.target.select()"
        class="w-full text-[11px] text-emerald-900 bg-white/70 border border-emerald-200 rounded-md px-2 py-1 font-mono"
      />
    </div>

    <!-- Surtidos que a uno le toca validar. Se muestra a cualquiera: el panel
         solo aparece si de verdad hay pendientes suyos, y el supervisor también
         puede quedar como validador — antes no tenía dónde aceptarlos. -->
    <div v-show="!busqueda.trim()" class="empty:hidden"><SurtidosPendientesPanel @aceptado="cargarInventario(true)" /></div>

    <!-- Panel de traslados pendientes de validación (solo vendedor validador) -->
    <div v-if="trasladosPend.length > 0" v-show="!busqueda.trim()" class="space-y-3">
      <div class="flex items-center gap-2">
        <ArrowRightIcon class="w-5 h-5 text-blue-500" />
        <h3 class="text-sm font-bold text-gray-800">Traslados pendientes ({{ trasladosPend.length }})</h3>
      </div>

      <div
        v-for="tr in trasladosPend"
        :key="tr.id"
        class="bg-blue-50 border border-blue-200 rounded-xl overflow-hidden shadow-sm"
      >
        <!-- Cabecera -->
        <button
          @click="tPendAbiertos[tr.id] = !tPendAbiertos[tr.id]"
          class="w-full flex items-center justify-between px-4 py-3 text-left"
        >
          <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-gray-800">
              Traslado #{{ tr.id }}
              <span class="ml-1 text-xs font-normal text-gray-500">de {{ tr.supervisor?.nombre }}</span>
            </p>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ tr.tienda_origen?.nombre }} → {{ tr.tienda_destino?.nombre }} · {{ tr.items?.length ?? 0 }} producto(s)
            </p>
          </div>
          <component :is="tPendAbiertos[tr.id] ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-400 flex-shrink-0 ml-2" />
        </button>

        <!-- Productos -->
        <Transition name="slide">
          <div v-if="tPendAbiertos[tr.id]" class="border-t border-blue-100 px-4 pb-3 pt-2 space-y-2">
            <div
              v-for="item in tr.items"
              :key="item.id"
              class="flex items-center gap-3 bg-white rounded-lg px-3 py-2"
            >
              <img v-if="item.producto?.foto_url" :src="cloudinaryOpt(item.producto.foto_url, 96)" class="w-9 h-9 rounded-lg object-cover flex-shrink-0" />
              <div class="w-9 h-9 rounded-lg bg-gray-100 flex-shrink-0" v-else />
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800 truncate">{{ item.producto?.nombre }}</p>
                <p class="text-xs text-gray-400">{{ item.producto?.categoria }}</p>
              </div>
              <span class="text-sm font-bold text-green-700 flex-shrink-0">+{{ item.cantidad }}</span>
            </div>
            <p v-if="tr.notas" class="text-xs text-gray-500 italic">Notas: "{{ tr.notas }}"</p>
          </div>
        </Transition>

        <!-- Acciones -->
        <div class="flex gap-2 px-4 pb-3" :class="{ 'border-t border-blue-100 pt-3': !tPendAbiertos[tr.id] }">
          <button
            @click="tPendAbrirAceptar(tr)"
            class="flex-1 flex items-center justify-center gap-1.5 bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 transition-colors"
          >
            <CheckCircleIcon class="w-4 h-4" />
            Confirmar recepción
          </button>
          <button
            @click="tPendModalRechazar = tr; tPendNotasRechazar = ''"
            class="px-4 flex items-center gap-1.5 border border-red-300 text-red-600 rounded-lg py-2.5 text-sm font-semibold hover:bg-red-50 transition-colors"
          >
            <XCircleIcon class="w-4 h-4" />
            Rechazar
          </button>
        </div>
      </div>
    </div>

    <!-- Copiar: qué precio se le manda al cliente -->
    <Transition name="fade">
      <div
        v-if="eligiendoCopia"
        class="fixed inset-0 z-50 flex items-end sm:items-center justify-center"
        @click.self="eligiendoCopia = null"
      >
        <div class="absolute inset-0 bg-black/40" @click="eligiendoCopia = null" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-3 max-h-[85vh] flex flex-col">
          <div class="flex items-center justify-between flex-shrink-0">
            <div class="min-w-0">
              <h3 class="text-base font-bold text-gray-800">¿Qué precio copias?</h3>
              <p class="text-xs text-gray-500 truncate">{{ eligiendoCopia.item.producto?.nombre }}</p>
            </div>
            <button @click="eligiendoCopia = null" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div class="overflow-y-auto flex-1 space-y-2">
            <button
              type="button"
              @click="copiarTextoDe(eligiendoCopia.item, 'general')"
              class="w-full flex items-center justify-between gap-3 bg-gray-50 hover:bg-gray-100 rounded-lg px-3 py-2.5 text-left"
            >
              <span class="text-sm font-medium text-gray-800">Precio general</span>
              <span class="text-sm font-bold text-gray-700">{{ pesos(eligiendoCopia.opciones.base) }}</span>
            </button>
            <div v-for="g in eligiendoCopia.opciones.grupos" :key="g.nombre" class="space-y-1.5">
              <p class="text-xs font-semibold text-gray-400 pt-1">{{ g.nombre }}</p>
              <button
                v-for="o in g.items"
                :key="o.clave"
                type="button"
                @click="copiarTextoDe(eligiendoCopia.item, o.clave)"
                class="w-full flex items-center justify-between gap-3 bg-gray-50 hover:bg-gray-100 rounded-lg px-3 py-2.5 text-left"
              >
                <span class="text-sm font-medium text-gray-800 truncate">{{ o.nombre }}</span>
                <span class="text-sm font-bold text-gray-700 flex-shrink-0">{{ pesos(o.precio) }}</span>
              </button>
            </div>
          </div>
          <button
            type="button"
            @click="copiarTextoDe(eligiendoCopia.item, 'todo')"
            class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 flex-shrink-0"
          >
            Copiar todo: general y cada versión
          </button>
        </div>
      </div>
    </Transition>

    <!-- Modal confirmar recepción de traslado (por item) -->
    <Transition name="fade">
      <div
        v-if="tPendModalAceptar"
        class="fixed inset-0 z-50 flex items-end sm:items-center justify-center"
        @click.self="tPendModalAceptar = null"
      >
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4 max-h-[85vh] flex flex-col">
          <div class="flex items-center justify-between flex-shrink-0">
            <h3 class="text-base font-bold text-gray-800">Confirmar recepción #{{ tPendModalAceptar.id }}</h3>
            <button @click="tPendModalAceptar = null" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <p class="text-xs text-gray-500 flex-shrink-0">Ajusta la cantidad recibida de cada producto. Pon 0 si un item no llegó o fue rechazado.</p>
          <div class="overflow-y-auto flex-1 space-y-2">
            <div
              v-for="item in tPendModalAceptar.items"
              :key="item.id"
              class="flex items-center gap-3 bg-gray-50 rounded-lg px-3 py-2"
            >
              <img v-if="item.producto?.foto_url" :src="cloudinaryOpt(item.producto.foto_url, 96)" class="w-9 h-9 rounded-lg object-cover flex-shrink-0" />
              <div class="w-9 h-9 rounded-lg bg-gray-100 flex-shrink-0" v-else />
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800 truncate">{{ item.producto?.nombre }}</p>
                <p class="text-xs text-gray-400">Enviado: {{ item.cantidad }}</p>
              </div>
              <input
                v-numero="'entero'"
                type="number"
                :min="0"
                :max="item.cantidad"
                v-model.number="tPendCantidades[item.id]"
                class="w-16 rounded-lg border border-gray-300 text-center text-sm font-bold py-1.5 focus:outline-none focus:ring-2 focus:ring-green-500"
                :class="{ 'text-red-600 border-red-300': tPendCantidades[item.id] < item.cantidad }"
              />
            </div>
          </div>
          <div class="flex gap-2 flex-shrink-0">
            <button
              @click="tPendModalAceptar = null"
              class="flex-1 border border-gray-300 text-gray-600 rounded-lg py-2.5 text-sm font-semibold hover:bg-gray-50"
            >
              Cancelar
            </button>
            <button
              @click="tPendConfirmarAceptar"
              :disabled="tPendAceptandoLoad"
              class="flex-1 bg-green-600 text-white rounded-lg py-2.5 text-sm font-bold hover:bg-green-700 disabled:opacity-50"
            >
              {{ tPendAceptandoLoad ? 'Guardando...' : 'Confirmar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal rechazar traslado -->
    <Transition name="fade">
      <div
        v-if="tPendModalRechazar"
        class="fixed inset-0 z-50 flex items-end sm:items-center justify-center"
        @click.self="tPendModalRechazar = null"
      >
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">Rechazar traslado #{{ tPendModalRechazar.id }}</h3>
            <button @click="tPendModalRechazar = null" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
            <textarea
              v-model="tPendNotasRechazar"
              rows="3"
              placeholder="Ej: Los productos no llegaron completos..."
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-500 resize-none"
            />
          </div>
          <div class="flex gap-2">
            <button
              @click="tPendModalRechazar = null"
              class="flex-1 border border-gray-300 text-gray-600 rounded-lg py-2.5 text-sm font-semibold hover:bg-gray-50"
            >
              Cancelar
            </button>
            <button
              @click="tPendConfirmarRechazar"
              :disabled="tPendRechazandoLoad"
              class="flex-1 bg-red-600 text-white rounded-lg py-2.5 text-sm font-bold hover:bg-red-700 disabled:opacity-50"
            >
              {{ tPendRechazandoLoad ? 'Rechazando...' : 'Confirmar rechazo' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Indicador vista global -->
    <div v-if="esVistaGlobal" class="flex items-center gap-2 bg-blue-50 rounded-lg px-3 py-2">
      <ArchiveBoxIcon class="w-4 h-4 text-blue-500 flex-shrink-0" />
      <p class="text-xs text-blue-600 font-medium">Mostrando stock total de todas las tiendas</p>
    </div>

    <!-- Indicador solo consulta (tienda ajena) -->
    <div v-else-if="tiendaId && !puedeGestionar" class="flex items-center gap-2 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
      <ExclamationTriangleIcon class="w-4 h-4 text-amber-500 flex-shrink-0" />
      <p class="text-xs text-amber-700 font-medium">Solo consulta — puedes ver el stock pero no modificarlo{{ auth.puedeEditarCatalogo ? '. Los datos del producto sí, en Gestionar' : '' }}</p>
    </div>

    <AvisoFiltrosBusqueda
      v-if="tiendaId"
      :busqueda="busqueda" :puestos="filtrosPuestos" :ampliada="ampliada" :hay="!loading && !!inventario.length"
      donde="todo el inventario" @quitar="buscarEnTodo"
    />

    <!-- Loading -->
    <AppSpinner v-if="tiendaId && loading" />

    <!-- Empty -->
    <div v-else-if="tiendaId && inventario.length === 0">
      <EmptyState
        :message="busqueda.trim() ? `No se encontró “${busqueda.trim()}”.` : existenciaInv ? 'Ningún producto cumple el filtro elegido.' : (esVistaGlobal ? 'No hay productos en ninguna tienda.' : 'No hay productos en esta tienda.')"
      />
      <div v-if="existenciaInv && !busqueda.trim()" class="text-center -mt-2">
        <button @click="limpiarFiltrosInv" class="text-sm font-semibold text-blue-600 hover:underline">Quitar filtros</button>
      </div>
    </div>

    <!-- Lista -->
    <template v-else>
      <ul class="rejilla">
        <li
          v-for="item in inventario"
          :key="item.id"
          class="bg-white rounded-xl shadow-sm p-4 space-y-2"
        >
          <div class="flex justify-between items-start gap-2">
            <!-- Thumbnail foto -->
            <button
              @click="item.producto?.foto_url && verFoto(item.producto)"
              :class="[
                'flex-shrink-0 w-12 h-12 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center',
                item.producto?.foto_url ? 'cursor-pointer hover:opacity-75 transition-opacity' : 'cursor-default'
              ]"
              :title="item.producto?.foto_url ? 'Ver foto' : 'Sin foto'"
            >
              <img
                v-if="item.producto?.foto_url"
                :src="cloudinaryOpt(item.producto.foto_url, 160)"
                :alt="item.producto.nombre"
                class="w-full h-full object-cover"
                @error="$event.target.style.display='none'; $event.target.nextElementSibling.style.display='flex'"
              />
              <PhotoIcon class="w-6 h-6 text-gray-300" :style="item.producto?.foto_url ? 'display:none' : ''" />
            </button>

            <div class="flex-1 min-w-0">
              <p class="font-medium text-sm text-gray-800 truncate">{{ item.producto?.nombre }}</p>
              <div class="flex items-center gap-1.5">
                <p class="text-xs text-gray-400">{{ item.producto?.categoria }}</p>
                <span v-if="esVistaGlobal && item.tiendas_count" class="inline-flex items-center px-1.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700">
                  {{ item.tiendas_count }} {{ item.tiendas_count === 1 ? 'tienda' : 'tiendas' }}
                </span>
                <span
                  v-for="pr in promosDelProducto(promosTienda, item.producto_id)" :key="pr.clave ?? pr.id"
                  class="inline-flex items-center px-1.5 py-0.5 rounded-full text-xs font-semibold bg-rose-100 text-rose-700 whitespace-nowrap"
                >🏷️ {{ pr.version ? pr.version + ' ' : '' }}{{ textoRebaja(pr) }}</span>
              </div>
            </div>
            <div class="flex items-center gap-2 flex-shrink-0">
              <button
                @click="abrirHistorial(item)"
                class="text-gray-500 text-xs font-medium flex items-center gap-1"
              >
                <ArchiveBoxIcon class="w-4 h-4" />
                Historial
              </button>
              <button
                v-if="puedeAbrirGestionar"
                @click="openGestionar(item)"
                class="text-blue-600 text-xs font-medium flex items-center gap-1"
              >
                <PencilIcon class="w-4 h-4" />
                Gestionar
              </button>
            </div>
          </div>

          <!-- Stock. "En tienda" es el total físico; de ese total, "Apartado"
               es lo que ya tienen las órdenes y "Disponible" lo que de verdad
               se puede vender. En tienda = Apartado + Disponible. -->
          <div :class="esVistaGlobal ? 'grid grid-cols-3 gap-2 text-center' : 'grid grid-cols-4 gap-2 text-center'">
            <div class="bg-gray-50 rounded-lg p-1.5">
              <p class="text-lg font-bold text-gray-800">{{ item.cantidad_disponible }}</p>
              <p class="text-xs text-gray-400">En tienda</p>
            </div>
            <button
              type="button"
              @click="abrirReservas(item, esVistaGlobal ? null : tiendaId, esVistaGlobal ? null : tiendas.find(t => t.id == tiendaId)?.nombre, item.cantidad_reservada)"
              class="bg-gray-50 rounded-lg p-1.5 hover:bg-gray-100 transition-colors"
              title="Ver qué órdenes lo tienen apartado"
            >
              <p class="text-lg font-bold text-gray-500">{{ item.cantidad_reservada }}</p>
              <p class="text-xs text-gray-400 underline">Apartado</p>
            </button>
            <div class="bg-gray-50 rounded-lg p-1.5">
              <p class="text-lg font-bold text-green-600">{{ item.stock_libre }}</p>
              <p class="text-xs text-gray-400">Disponible</p>
            </div>
            <div v-if="!esVistaGlobal" class="bg-gray-50 rounded-lg p-1.5">
              <p class="text-lg font-bold text-gray-600">{{ item.stock_minimo }}</p>
              <p class="text-xs text-gray-400">Mínimo</p>
            </div>
          </div>
          <!-- En juego los números de arriba son piezas: aquí se leen como
               se venden. Media pareja se ve como "suelta", no se esconde. -->
          <p v-if="piezasPorJuego(item.producto)" class="mt-1.5 text-xs text-blue-700 bg-blue-50 rounded-lg px-2 py-1">
            Juego de {{ piezasPorJuego(item.producto) }} · cifras en piezas ·
            disponible: <strong>{{ enJuegos(item.stock_libre, piezasPorJuego(item.producto)) }}</strong>
          </p>

          <!-- Cuánto hay en cada tienda: el total solo no dice de dónde traerlo -->
          <div v-if="esVistaGlobal && item.por_tienda?.length" class="mt-2 space-y-1">
            <p class="text-xs text-gray-400">En cada tienda</p>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="t in item.por_tienda"
                :key="t.tienda_id"
                type="button"
                @click="abrirReservas(item, t.tienda_id, t.tienda_nombre, t.cantidad_reservada)"
                :class="[
                  'inline-flex items-baseline gap-1 px-2 py-1 rounded-lg text-xs border transition-colors',
                  t.stock_libre > 0
                    ? 'bg-green-50 border-green-200 text-green-800 hover:bg-green-100'
                    : 'bg-gray-50 border-gray-200 text-gray-400 hover:bg-gray-100',
                ]"
                :title="t.cantidad_reservada > 0
                  ? `${t.cantidad_disponible} en tienda · ${t.cantidad_reservada} apartado(s) — clic para ver quién`
                  : `${t.cantidad_disponible} disponible(s)`"
              >
                <span class="font-semibold">{{ nombreCorto(t.tienda_nombre) }}</span>
                <span class="font-bold">{{ t.stock_libre }}</span>
                <span v-if="t.cantidad_reservada > 0" class="text-[10px] opacity-70">
                  (+{{ t.cantidad_reservada }} apartado{{ t.cantidad_reservada === 1 ? '' : 's' }})
                </span>
              </button>
            </div>
          </div>

          <!-- Lo que quedó en una tienda cerrada: no suma arriba (desde ahí no se
               vende), pero se dice para que no se pierda de vista. -->
          <p
            v-if="esVistaGlobal && item.en_cerradas?.length"
            class="mt-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1"
          >
            En tiendas cerradas (no se cuentan arriba):
            <span v-for="(t, i) in item.en_cerradas" :key="t.tienda_id">
              <strong>{{ nombreCorto(t.tienda_nombre) }} {{ t.cantidad_disponible }}</strong><span v-if="t.cantidad_reservada > 0"> ({{ t.cantidad_reservada }} apartado{{ t.cantidad_reservada === 1 ? '' : 's' }})</span>{{ i < item.en_cerradas.length - 1 ? ' · ' : '' }}
            </span>
            <!-- Sacarlo de ahí: Traslado con esa tienda ya escogida de origen
                 (solo supervisor: nadie más manda desde una tienda que no es la suya). -->
            <button
              v-if="auth.isSupervisor && auth.puedeTrasladar"
              type="button"
              @click="router.push({ path: '/surtir', query: { tab: 'traslado', origen: item.en_cerradas[0].tienda_id } })"
              class="ml-1 font-semibold underline"
            >Pasarlo con Traslado</button>
          </p>

          <!-- Precio, badge bajo stock y Copiar (el producto para el cliente) -->
          <div class="flex justify-between items-center gap-2">
            <MoneyDisplay :amount="parseFloat(item.producto?.precio_base ?? 0)" bold />
            <div class="flex items-center gap-1.5">
              <span
                v-if="item.bajo_stock"
                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700"
              >
                <ExclamationTriangleIcon class="w-3.5 h-3.5" />
                Bajo stock
              </span>
              <button
                type="button"
                @click="copiarProducto(item)"
                :class="['inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold transition-colors',
                  productoCopiado === item.producto_id
                    ? 'bg-green-100 text-green-700'
                    : 'bg-gray-100 text-gray-600 hover:bg-gray-200']"
                title="Copiar nombre, precio, medidas, versiones y promoción para mandárselo al cliente"
              >
                <CheckIcon v-if="productoCopiado === item.producto_id" class="w-3.5 h-3.5" />
                <DocumentDuplicateIcon v-else class="w-3.5 h-3.5" />
                {{ productoCopiado === item.producto_id ? 'Copiado' : 'Copiar' }}
              </button>
            </div>
          </div>

          <!-- Variantes personalizadas en tarjeta -->
          <div v-if="vcConfigsCard[item.producto_id]?.length" class="border-t border-gray-100 pt-2">
            <div v-for="grupo in vcConfigsCard[item.producto_id]" :key="grupo.tipo_variante_id" class="mb-2">
              <p class="text-xs text-indigo-600 font-medium mb-1">{{ grupo.tipo.nombre }}</p>
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="opt in grupo.items"
                  :key="opt.id"
                  @click="!esVistaGlobal && puedeGestionar && abrirStockVarConfig(opt, grupo, item)"
                  :class="['px-2.5 py-1 rounded-full text-xs font-medium border transition-colors',
                    (opt.stock_disponible ?? 0) > 0
                      ? 'bg-indigo-50 border-indigo-300 text-indigo-800'
                      : 'bg-gray-50 border-gray-200 text-gray-400',
                    (!esVistaGlobal && puedeGestionar) ? 'cursor-pointer hover:opacity-75' : 'cursor-default']"
                  :title="opt.opcion_nombre + (opt.precio_adicional > 0 ? ' ' + pesos(opt.precio_adicional) : '') + ((!esVistaGlobal && puedeGestionar) ? ' — clic para agregar stock' : '')"
                >
                  {{ opt.opcion_nombre }}
                  <span v-if="opt.precio_adicional > 0" class="ml-1 text-emerald-600 font-semibold">{{ pesos(opt.precio_adicional) }}</span>
                  <span class="ml-1 font-bold">{{ opt.stock_disponible ?? 0 }}</span>
                  <!-- En juego: en piezas, y cuántos juegos son con SU número -->
                  <span v-if="piezasPorJuego(item.producto)" class="ml-1 text-[10px] font-normal opacity-75">
                    pzs · {{ enJuegos(opt.stock_disponible, opt.piezas_por_juego || piezasPorJuego(item.producto)) }}
                    <template v-if="opt.piezas_por_juego">(de a {{ opt.piezas_por_juego }})</template>
                  </span>
                  <!-- En todas las tiendas: dónde está esa medida. -->
                  <span v-if="esVistaGlobal && opt.por_tienda?.length" class="ml-1 text-[10px] font-normal opacity-75">
                    ({{ opt.por_tienda.map(t => `${nombreCorto(t.tienda_nombre)} ${t.cantidad}`).join(' · ') }})
                  </span>
                </button>
              </div>
            </div>
          </div>

          <!-- Variantes tela/color o talla — para productos tapizados o con tallas -->
          <div v-if="esTapizado(item) || esTalla(item)" class="border-t border-gray-100 pt-2">
            <button
              type="button"
              @click="toggleVariantesCard(item.producto_id)"
              class="w-full flex items-center gap-2 text-left"
            >
              <span class="text-xs text-blue-600 font-medium">
                {{ esTalla(item) ? 'Variantes por talla' : 'Variantes de tela/color' }}
              </span>
              <span v-if="variantesData[item.producto_id]?.length"
                class="bg-blue-100 text-blue-700 px-1.5 py-0.5 rounded-full text-xs font-bold">
                {{ variantesData[item.producto_id].length }}
              </span>
              <span v-if="variantesData[item.producto_id]?.length" class="text-xs text-gray-400">
                · {{ variantesConStock(item) }} con stock
              </span>
              <ChevronDownIcon
                v-if="(variantesData[item.producto_id]?.length ?? 0) > PREVIEW_VARIANTES"
                class="w-4 h-4 text-gray-400 ml-auto shrink-0 transition-transform"
                :class="{ 'rotate-180': variantesCardAbiertas[item.producto_id] }"
              />
            </button>

            <div class="mt-2 space-y-2.5">
              <div v-if="varianteCargando[item.producto_id]" class="text-xs text-gray-400">Cargando...</div>

              <template v-else-if="variantesData[item.producto_id]?.length">
                <div v-for="grupo in variantesTarjeta(item)" :key="grupo.nombre || '_'">
                  <p v-if="grupo.nombre" class="text-[11px] uppercase tracking-wide text-gray-400 font-medium mb-1">
                    {{ grupo.nombre }} <span class="text-gray-300">· {{ grupo.items.length }}</span>
                  </p>
                  <div class="flex flex-wrap gap-1.5">
                    <button
                      v-for="v in grupo.items"
                      :key="varianteKey(v)"
                      @click="!esVistaGlobal && puedeGestionar && abrirStockVariante(v, item)"
                      :class="[
                        'inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium border transition-colors',
                        (v.stock_libre ?? 0) > 0
                          ? (v._config_label ? 'bg-indigo-50 border-indigo-300 text-indigo-800' : 'bg-green-50 border-green-300 text-green-800')
                          : 'bg-gray-50 border-gray-200 text-gray-400',
                        (!esVistaGlobal && puedeGestionar) ? 'cursor-pointer hover:opacity-75' : 'cursor-default',
                      ]"
                      :title="tituloVariante(v, item)"
                    >
                      {{ etiquetaBaseVariante(v, item) }}<span v-if="!esTalla(item) && v._config_label" class="text-indigo-500"> · {{ v._config_label }}</span>
                      <span v-if="v.precio_variante" class="ml-1 text-emerald-600 font-semibold">{{ pesos(v.precio_variante) }}</span>
                      <span class="ml-1 font-bold">{{ v.stock_libre ?? '—' }}</span>
                      <!-- En todas las tiendas: dónde está esa talla o tela. -->
                      <span v-if="esVistaGlobal && v.por_tienda?.length" class="ml-1 text-[10px] font-normal opacity-75">
                        ({{ v.por_tienda.map(t => `${nombreCorto(t.tienda_nombre)} ${t.cantidad}`).join(' · ') }})
                      </span>
                    </button>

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

                <button
                  v-if="(auth.isSupervisor || !esVistaGlobal) && puedeGestionar"
                  @click="abrirNuevaVariante(item)"
                  class="text-xs text-blue-500 font-medium flex items-center gap-0.5 hover:text-blue-700"
                >
                  {{ esTalla(item) ? '+ Nueva talla' : '+ Nueva variante' }}
                </button>
              </template>

              <template v-else-if="variantesData[item.producto_id]">
                <p class="text-xs text-gray-400 italic">Sin variantes registradas</p>
                <button
                  v-if="(auth.isSupervisor || !esVistaGlobal) && puedeGestionar"
                  @click="abrirNuevaVariante(item)"
                  class="text-xs text-blue-500 font-medium hover:text-blue-700"
                >
                  {{ esTalla(item) ? '+ Nueva talla' : '+ Nueva variante' }}
                </button>
              </template>

              <div v-else class="text-xs text-gray-400 italic">Cargando variantes...</div>
            </div>
          </div>
        </li>
      </ul>

      <!-- Sentinel scroll infinito -->
      <div ref="sentinel" class="py-4 text-center">
        <div v-if="loadingMore" class="flex items-center gap-2 text-sm text-gray-400"><IconoS class="w-4 h-4" />Cargando más...</div>
        <div v-else-if="!tieneMas && inventario.length > 0" class="text-xs text-gray-300">
          Mostrando {{ inventario.length }} productos
        </div>
      </div>
    </template>

    <!-- Modal Catálogo Tela -->
    <ModalVariantes v-if="mostrarVariantes" @close="mostrarVariantes = false" @cambio="cargarInventario(true)" />
    <PromocionesModal :show="mostrarPromociones" :tiendas="tiendas" @close="mostrarPromociones = false" @cambio="cargarPromosTienda" />
    <CategoriasModal :show="mostrarCategorias" :etiquetas="CATEGORY_LABELS" @close="mostrarCategorias = false" @cambio="categoriaRenombrada" />
    <TipoQuitarDelProducto v-if="vcQuitandoTipo" :producto-id="vcQuitandoTipo.productoId" :tipo-id="vcQuitandoTipo.tipoId"
      @cerrar="vcQuitandoTipo = null" @quitado="vcTipoQuitado" />

    <!-- Modal Agregar Producto -->
    <Transition name="fade">
      <div v-if="mostrarAgregarProducto" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarAgregarProducto = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg flex flex-col max-h-[90vh]">

          <!-- Cabecera fija -->
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <h3 class="text-lg font-bold text-gray-800">Nuevo producto</h3>
            <button @click="mostrarAgregarProducto = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>

          <!-- Cuerpo scrollable -->
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-3">

            <!-- Nombre -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Nombre <span class="text-red-500">*</span></label>
              <input v-model="formProducto.nombre" @input="onNombreProductoInput" type="text" placeholder="Ej: Sofá 3 puestos..." class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>

            <!-- Categoría + Precio -->
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Categoría</label>
                <select
                  :value="categoriaSeleccion"
                  @change="onCategoriaSelect($event.target.value)"
                  class="w-full rounded-lg border border-gray-300 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white"
                >
                  <option value="">Sin categoría</option>
                  <option v-for="cat in categoriasExistentes" :key="cat" :value="cat">{{ cat }}</option>
                  <option value="__nueva__">＋ Nueva categoría...</option>
                </select>
                <!-- Input libre cuando selecciona "Nueva categoría" -->
                <input
                  v-if="categoriaSeleccion === '__nueva__'"
                  v-model="formProducto.categoria"
                  type="text"
                  placeholder="Escribe la nueva categoría"
                  class="mt-1.5 w-full rounded-lg border border-blue-400 px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  autofocus
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Precio base <span class="text-red-500">*</span></label>
                <InputPesos v-model="formProducto.precio_base" placeholder="0" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>

            <!-- Medidas + Material -->
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Medidas</label>
                <input v-model="formProducto.medidas" type="text" placeholder="Ej: 200x90x80 cm" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Material</label>
                <input v-model="formProducto.material" type="text" placeholder="Ej: Cuero, tela..." class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
            </div>

            <!-- Foto -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-2">Foto del producto</label>
              <input ref="fotoInput" type="file" accept="image/*" class="hidden" @change="onFotoChange" />

              <!-- Preview grande cuando hay foto seleccionada -->
              <div v-if="fotoPreviewUrl" class="space-y-2">
                <div class="relative rounded-xl overflow-hidden border-2 border-blue-300 bg-gray-50">
                  <img :src="fotoPreviewUrl" alt="Vista previa" class="w-full object-contain" style="max-height: 220px;" />
                  <button
                    type="button"
                    @click="quitarFoto"
                    class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow-lg"
                  >
                    <XMarkIcon class="w-4 h-4" />
                  </button>
                </div>
                <div class="flex items-center justify-between">
                  <p class="text-xs text-gray-500 truncate max-w-[200px]">{{ fotoFile?.name }}</p>
                  <button type="button" @click="fotoInput.click()" class="text-xs text-blue-600 font-medium hover:underline">Cambiar</button>
                </div>
              </div>

              <!-- Placeholder cuando no hay foto -->
              <button v-else type="button" @click="fotoInput.click()" class="w-full flex flex-col items-center gap-2 border-2 border-dashed border-gray-300 rounded-xl p-6 cursor-pointer hover:border-blue-400 hover:bg-blue-50 transition-colors">
                <PhotoIcon class="w-8 h-8 text-gray-300" />
                <span class="text-sm text-gray-500">Toca para seleccionar foto</span>
                <span class="text-xs text-gray-400">JPG, PNG, WEBP · máx 5 MB</span>
              </button>
            </div>

            <!-- Descripción -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Descripción</label>
              <textarea v-model="formProducto.descripcion" rows="2" placeholder="Descripción del producto..." class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none" />
            </div>

            <!-- Personalizable + Tapizado -->
            <div class="space-y-2">
              <label class="flex items-center gap-2 cursor-pointer select-none">
                <input type="checkbox" v-model="formProducto.personalizable" class="rounded w-4 h-4 text-blue-600" />
                <span class="text-sm text-gray-700">Producto personalizable (permite specs al vender)</span>
              </label>
              <label class="flex items-center gap-2 cursor-pointer select-none">
                <input type="checkbox" v-model="formProducto.es_tapizado" class="rounded w-4 h-4 text-amber-600" />
                <span class="text-sm text-gray-700">Lleva tapizado <span class="text-gray-400">(activa selección de tela/color en inventario y surtir)</span></span>
              </label>
            </div>

            <div class="border-t border-gray-100" />

            <!-- ── Tiendas ── -->

            <!-- Supervisor, o quien no tiene tienda: selector de tiendas -->
            <div v-if="escogeTiendas">
              <label class="block text-sm font-medium text-gray-700 mb-2">Disponible en tiendas <span class="text-red-500">*</span></label>

              <!-- Todas -->
              <label class="flex items-center gap-2 cursor-pointer mb-2 select-none">
                <input
                  type="checkbox"
                  :checked="todasTiendasSeleccionadas"
                  :indeterminate="tiendasFormSeleccionadas.length > 0 && !todasTiendasSeleccionadas"
                  @change="toggleTodasTiendas"
                  class="rounded w-4 h-4 text-blue-600"
                />
                <span class="text-sm font-semibold text-gray-800">Todas las tiendas</span>
              </label>

              <!-- Por tienda -->
              <div class="space-y-1.5 pl-6">
                <label
                  v-for="t in tiendas"
                  :key="t.id"
                  class="flex items-center gap-2 cursor-pointer select-none"
                >
                  <input
                    type="checkbox"
                    :value="t.id"
                    v-model="tiendasFormSeleccionadas"
                    class="rounded w-4 h-4 text-blue-600"
                  />
                  <span class="text-sm text-gray-700">{{ t.nombre }}<span v-if="t.ciudad" class="text-gray-400"> · {{ t.ciudad }}</span></span>
                </label>
              </div>
            </div>

            <!-- Vendedor: solo su tienda -->
            <div v-else class="bg-blue-50 rounded-lg px-3 py-2.5 flex items-center gap-2">
              <ArchiveBoxIcon class="w-4 h-4 text-blue-500 flex-shrink-0" />
              <div>
                <p class="text-xs text-blue-500 font-medium">Se creará en tu tienda</p>
                <p class="text-sm font-semibold text-blue-700">
                  {{ tiendas.find(t => t.id == auth.usuario?.tienda_default_id)?.nombre ?? 'Tu tienda' }}
                </p>
              </div>
            </div>

            <p v-if="errCrearProducto" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ errCrearProducto }}</p>
          </div>

          <!-- Pie fijo -->
          <div class="px-5 pb-5 pt-3 border-t border-gray-100 flex-shrink-0">
            <button
              @click="crearProducto"
              :disabled="creandoProducto"
              class="w-full bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
            >
              {{ subiendoFoto ? 'Subiendo foto...' : creandoProducto ? 'Creando...' : 'Crear producto' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal Gestionar -->
    <Transition name="fade">
      <div v-if="mostrarGestionar" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarGestionar = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md flex flex-col max-h-[90vh]">

          <!-- Cabecera fija -->
          <div class="flex items-center gap-3 px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <div
              v-if="itemGestionar?.producto?.foto_url"
              class="w-10 h-10 rounded-lg overflow-hidden bg-gray-100 flex-shrink-0 cursor-pointer hover:opacity-80 transition-opacity"
              @click="verFoto(itemGestionar.producto)"
              title="Ver foto completa"
            >
              <img :src="cloudinaryOpt(itemGestionar.producto.foto_url, 80)" :alt="itemGestionar.producto.nombre" class="w-full h-full object-cover" />
            </div>
            <div class="w-10 h-10 rounded-lg bg-gray-100 flex items-center justify-center flex-shrink-0" v-else>
              <PhotoIcon class="w-5 h-5 text-gray-300" />
            </div>
            <div class="flex-1 min-w-0">
              <h3 class="text-base font-bold text-gray-800 leading-tight">Gestionar producto</h3>
              <p class="text-xs text-gray-500 truncate mt-0.5">{{ itemGestionar?.producto?.nombre }}</p>
            </div>
            <button @click="mostrarGestionar = false" class="text-gray-400 text-2xl leading-none flex-shrink-0 ml-1">&times;</button>
          </div>

          <!-- Cuerpo scrollable -->
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">

            <!-- Precio, nombre, fotos y marcas del producto: solo supervisor (dueño,
                 2026-11-14). El servidor también lo frena. -->
            <!-- Desde la fase 6 es el permiso "editar catálogo" (los supervisores lo traen). -->
            <p v-if="!auth.puedeEditarCatalogo" class="text-xs text-gray-500 bg-gray-50 rounded-lg px-3 py-2">
              El precio, el nombre y las fotos los cambia quien tenga el permiso de editar productos.
            </p>
            <template v-if="auth.puedeEditarCatalogo">
            <!-- Cambiar precio -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Precio base</label>
              <InputPesos
                v-model="nuevoPrecio"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
              <p v-if="gestionError" class="text-xs text-red-600 mt-1">{{ gestionError }}</p>
              <button
                @click="guardarPrecio"
                :disabled="gestionLoading"
                class="mt-2 w-full bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
              >
                {{ gestionLoading ? 'Guardando...' : 'Actualizar precio' }}
              </button>
            </div>

            <div class="border-t border-gray-100" />

            <!-- Nombre y descripción -->
            <div class="space-y-3">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Nombre del producto</label>
                <input
                  v-model="gestionNombre"
                  type="text"
                  maxlength="150"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Nombre del producto"
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Descripción</label>
                <textarea
                  v-model="gestionDescripcion"
                  rows="3"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
                  placeholder="Descripción del producto (opcional)"
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Medidas</label>
                <input
                  v-model="gestionMedidas"
                  type="text"
                  maxlength="200"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Ej: 200x90x80 cm (opcional)"
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Material</label>
                <input
                  v-model="gestionMaterial"
                  type="text"
                  maxlength="200"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Ej: Cuero, madera, tela... (opcional)"
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Categoría</label>
                <select
                  v-model="gestionCategoria"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option value="">Sin categoría</option>
                  <option
                    v-for="cat in categoriasDisponibles"
                    :key="cat"
                    :value="cat"
                  >{{ cat }}</option>
                  <option value="__nueva__">+ Nueva categoría...</option>
                </select>
                <input
                  v-if="gestionCategoria === '__nueva__'"
                  v-model="gestionCategoriaCustom"
                  type="text"
                  maxlength="80"
                  class="mt-1.5 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Nombre de la nueva categoría"
                />
              </div>
              <p v-if="gestionInfoError" class="text-xs text-red-600">{{ gestionInfoError }}</p>
              <button
                @click="guardarNombreDescripcion"
                :disabled="gestionInfoLoading"
                class="w-full bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
              >
                {{ gestionInfoLoading ? 'Guardando...' : 'Guardar información' }}
              </button>
            </div>

            <div class="border-t border-gray-100" />

            <!-- Cambiar foto -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-2">Foto del producto</label>
              <input ref="gestionFotoInput" type="file" accept="image/*" class="hidden" @change="onGestionFotoChange" />

              <div v-if="gestionFotoPreviewUrl" class="space-y-2">
                <div class="relative rounded-xl overflow-hidden border-2 border-blue-300 bg-gray-50">
                  <img :src="gestionFotoPreviewUrl" alt="Nueva foto" class="w-full object-contain max-h-40" />
                  <button type="button" @click="quitarGestionFoto" class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow-lg">
                    <XMarkIcon class="w-4 h-4" />
                  </button>
                </div>
                <p v-if="gestionFotoError" class="text-xs text-red-600">{{ gestionFotoError }}</p>
                <button
                  @click="guardarFotoProducto"
                  :disabled="gestionFotoLoading"
                  class="w-full bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
                >
                  {{ gestionFotoLoading ? 'Subiendo a Cloudinary...' : 'Guardar nueva foto' }}
                </button>
              </div>

              <button
                v-else
                type="button"
                @click="gestionFotoInput.click()"
                class="w-full flex items-center gap-3 border-2 border-dashed border-gray-300 rounded-xl px-4 py-3 hover:border-blue-400 hover:bg-blue-50 transition-colors cursor-pointer"
              >
                <div class="w-9 h-9 rounded-lg overflow-hidden bg-gray-100 flex-shrink-0 flex items-center justify-center">
                  <img v-if="itemGestionar?.producto?.foto_url" :src="cloudinaryOpt(itemGestionar.producto.foto_url, 800)" class="w-full h-full object-cover" />
                  <PhotoIcon v-else class="w-5 h-5 text-gray-300" />
                </div>
                <div class="text-left">
                  <p class="text-sm font-medium text-gray-700">{{ itemGestionar?.producto?.foto_url ? 'Cambiar foto' : 'Agregar foto' }}</p>
                  <p class="text-xs text-gray-400">JPG, PNG, WEBP · se guarda en Cloudinary</p>
                </div>
              </button>
            </div>

            <!-- Segunda foto (para IA) -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Foto adicional <span class="text-xs font-normal text-gray-400">(para la IA de WhatsApp/Instagram)</span></label>
              <input ref="gestionFoto2Input" type="file" accept="image/*" class="hidden" @change="onGestionFoto2Change" />

              <div v-if="gestionFoto2PreviewUrl" class="space-y-2">
                <div class="relative rounded-xl overflow-hidden border-2 border-blue-300 bg-gray-50">
                  <img :src="gestionFoto2PreviewUrl" alt="Segunda foto" class="w-full object-contain max-h-40" />
                  <button type="button" @click="quitarGestionFoto2" class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow-lg">
                    <XMarkIcon class="w-4 h-4" />
                  </button>
                </div>
                <p v-if="gestionFoto2Error" class="text-xs text-red-600">{{ gestionFoto2Error }}</p>
                <button
                  @click="guardarFoto2Producto"
                  :disabled="gestionFoto2Loading"
                  class="w-full bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
                >
                  {{ gestionFoto2Loading ? 'Subiendo...' : 'Guardar segunda foto' }}
                </button>
              </div>

              <button
                v-else
                type="button"
                @click="gestionFoto2Input.click()"
                class="w-full flex items-center gap-3 border-2 border-dashed border-gray-300 rounded-xl px-4 py-3 hover:border-blue-400 hover:bg-blue-50 transition-colors cursor-pointer"
              >
                <div class="w-9 h-9 rounded-lg overflow-hidden bg-gray-100 flex-shrink-0 flex items-center justify-center">
                  <img v-if="itemGestionar?.producto?.foto_url_2" :src="cloudinaryOpt(itemGestionar.producto.foto_url_2, 800)" class="w-full h-full object-cover" />
                  <PhotoIcon v-else class="w-5 h-5 text-gray-300" />
                </div>
                <div class="text-left">
                  <p class="text-sm font-medium text-gray-700">{{ itemGestionar?.producto?.foto_url_2 ? 'Cambiar foto adicional' : 'Agregar foto adicional' }}</p>
                  <p class="text-xs text-gray-400">JPG, PNG, WEBP · ángulo diferente del producto</p>
                </div>
              </button>
              <div v-if="!gestionFoto2PreviewUrl && itemGestionar?.producto?.foto_url_2" class="flex items-start justify-between gap-2 mt-1.5">
                <p class="text-[11px] text-gray-500 leading-snug">
                  Elena manda las dos fotos cuando el cliente pide la del producto y reconoce el mueble con cualquiera de las dos.
                </p>
                <button
                  type="button" @click="borrarFoto2Producto" :disabled="gestionFoto2Loading"
                  class="text-xs text-red-500 font-medium flex-shrink-0 disabled:opacity-50"
                >Quitar</button>
              </div>
              <p v-if="!gestionFoto2PreviewUrl && gestionFoto2Error" class="text-xs text-red-600 mt-1">{{ gestionFoto2Error }}</p>
            </div>

            <div class="border-t border-gray-100" />

            <!-- Toggle personalizable -->
            <div class="flex items-center justify-between">
              <div>
                <p class="text-sm font-medium text-gray-700">Se puede personalizar</p>
                <p class="text-xs text-gray-400">Permite venderlo con medidas, tela o acabados a pedido</p>
              </div>
              <button
                @click="togglePersonalizable"
                :class="[
                  'relative inline-flex h-6 w-11 items-center rounded-full transition-colors',
                  itemGestionar?.producto?.personalizable ? 'bg-blue-600' : 'bg-gray-200'
                ]"
              >
                <span
                  :class="[
                    'inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform',
                    itemGestionar?.producto?.personalizable ? 'translate-x-6' : 'translate-x-1'
                  ]"
                />
              </button>
            </div>

            <!-- Toggle tapizado -->
            <div class="flex items-center justify-between">
              <div>
                <p class="text-sm font-medium text-gray-700">Producto tapizado</p>
                <p class="text-xs text-gray-400">Activa para sofás, sillas y sofacamas</p>
              </div>
              <button
                @click="toggleEsTapizado"
                :class="[
                  'relative inline-flex h-6 w-11 items-center rounded-full transition-colors',
                  itemGestionar?.producto?.es_tapizado ? 'bg-blue-600' : 'bg-gray-200'
                ]"
              >
                <span
                  :class="[
                    'inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform',
                    itemGestionar?.producto?.es_tapizado ? 'translate-x-6' : 'translate-x-1'
                  ]"
                />
              </button>
            </div>

            <!-- Toggle tiene tallas -->
            <div class="flex items-center justify-between">
              <div>
                <p class="text-sm font-medium text-gray-700">Variantes por medida</p>
                <p class="text-xs text-gray-400">Forma antigua. Las medidas van mejor en "Variantes personalizadas", aquí abajo</p>
              </div>
              <button
                @click="toggleTieneTallas"
                :class="[
                  'relative inline-flex h-6 w-11 items-center rounded-full transition-colors',
                  itemGestionar?.producto?.tiene_tallas ? 'bg-blue-600' : 'bg-gray-200'
                ]"
              >
                <span
                  :class="[
                    'inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform',
                    itemGestionar?.producto?.tiene_tallas ? 'translate-x-6' : 'translate-x-1'
                  ]"
                />
              </button>
            </div>
            </template>

            <!-- Lo que sigue (juego, variantes, stock) es de quien maneja esta tienda. -->
            <template v-if="puedeGestionar">
            <!-- Venta en juego (unas mesas de a 2). Cambia cómo se cuenta el
                 stock en todas las tiendas: solo el supervisor lo toca. -->
            <div class="space-y-2">
              <div class="flex items-center justify-between">
                <div>
                  <p class="text-sm font-medium text-gray-700">Se vende en juego</p>
                  <p class="text-xs text-gray-400">
                    <template v-if="juegoGestionar">
                      Juego de {{ juegoGestionar }} piezas · pieza suelta a {{ pesos(precioPieza(itemGestionar?.producto)) }}
                    </template>
                    <template v-else>Para lo que viene de a varios (mesas de a 2, sillas de a 6)</template>
                  </p>
                </div>
                <button
                  v-if="auth.isSupervisor"
                  @click="juegoForm ? (juegoForm = null) : abrirJuego(!!juegoGestionar)"
                  :class="[
                    'relative inline-flex h-6 w-11 items-center rounded-full transition-colors',
                    juegoGestionar ? 'bg-blue-600' : 'bg-gray-200'
                  ]"
                >
                  <span
                    :class="[
                      'inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform',
                      juegoGestionar ? 'translate-x-6' : 'translate-x-1'
                    ]"
                  />
                </button>
              </div>
              <button
                v-if="auth.isSupervisor && juegoGestionar && !juegoForm"
                type="button"
                @click="abrirJuego(false)"
                class="text-xs text-blue-600 hover:underline"
              >Cambiar piezas o precio de la pieza</button>

              <!-- Activar / editar -->
              <div v-if="juegoForm && !juegoForm.quitar" class="bg-blue-50 border border-blue-200 rounded-xl p-3 space-y-3">
                <div class="grid grid-cols-2 gap-2">
                  <div>
                    <label class="text-xs text-gray-600">Piezas por juego</label>
                    <input v-numero="'entero'" v-model.number="juegoForm.piezas" type="number" min="2" max="50"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
                  </div>
                  <div>
                    <label class="text-xs text-gray-600">Precio pieza suelta</label>
                    <InputPesos v-model="juegoForm.precioPieza"
                      :placeholder="pesos(Math.floor((itemGestionar?.producto?.precio_base ?? 0) / (juegoForm.piezas || 1)))"
                      class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
                  </div>
                </div>
                <p class="text-xs text-gray-500">
                  El juego completo sigue a {{ pesos(itemGestionar?.producto?.precio_base) }}. Si no pones precio a la
                  pieza suelta, es el del juego entre {{ juegoForm.piezas || 'N' }}.
                </p>
                <!-- Piezas por opción: unas alas que vienen de a 2 o de a 4 -->
                <div v-if="juegoOpciones.length" class="space-y-1.5">
                  <p class="text-xs font-medium text-gray-700">
                    ¿Alguna opción de "{{ vcTiposAsignados[0]?.tipo?.nombre }}" trae otro número de piezas?
                  </p>
                  <div v-for="o in juegoOpciones" :key="o.id" class="flex items-center gap-2">
                    <span class="text-xs text-gray-600 flex-1 min-w-0 truncate">{{ o.opcion_nombre }}</span>
                    <input v-numero="'entero'" v-model.number="juegoForm.opciones[o.id]" type="number" min="2" max="50"
                      :placeholder="String(juegoForm.piezas || '')"
                      class="w-20 text-xs rounded border border-gray-300 px-2 py-1 text-right focus:outline-none focus:ring-1 focus:ring-blue-500" />
                    <span class="text-xs text-gray-400 w-12">piezas</span>
                  </div>
                  <p class="text-[11px] text-gray-400">Vacío = las mismas del producto ({{ juegoForm.piezas || 'N' }}).</p>
                </div>
                <p v-else-if="vcTiposAsignados.length > 1" class="text-[11px] text-gray-400">
                  Tiene más de un tipo de variante: todo el producto usa el mismo número de piezas.
                </p>

                <!-- Al activarlo: el stock casi siempre está contado en juegos. -->
                <label v-if="!juegoGestionar" class="flex items-start gap-2 text-xs text-gray-700 cursor-pointer">
                  <input v-model="juegoForm.convertir" type="checkbox" class="rounded mt-0.5" />
                  <span>
                    El stock que ya tiene está contado en <strong>juegos</strong>: pasarlo a piezas en todas las tiendas
                    (1 juego → las piezas de su juego).
                    <span class="block text-gray-400">Desmárcalo solo si ya lo cargaste contando cada pieza.</span>
                  </span>
                </label>
                <!-- Ya activo y cambia un número: las piezas que hay son las
                     mismas, salvo que se hayan convertido con el número
                     equivocado. Por eso va desmarcado. -->
                <label v-else-if="juegoCambiaNumeros" class="flex items-start gap-2 text-xs text-gray-700 cursor-pointer">
                  <input v-model="juegoForm.convertir" type="checkbox" class="rounded mt-0.5" />
                  <span>
                    Recalcular el stock de lo que cambió (estaba convertido con el número anterior).
                    <span class="block text-gray-400">
                      Ej: se activó de a 2 y "4 alas" es de a 4 → sus 4 piezas pasan a 8. Déjalo sin marcar si las
                      piezas ya están bien contadas.
                    </span>
                  </span>
                </label>
                <p v-if="juegoError" class="text-xs text-red-600">{{ juegoError }}</p>
                <div class="flex gap-2">
                  <button @click="juegoForm = null" class="flex-1 text-sm text-gray-600 border border-gray-300 rounded-lg py-2">Cancelar</button>
                  <button @click="guardarJuego" :disabled="juegoGuardando"
                    class="flex-1 text-sm font-semibold text-white bg-blue-600 rounded-lg py-2 disabled:opacity-50">
                    {{ juegoGuardando ? 'Guardando...' : (juegoGestionar ? 'Guardar' : 'Activar') }}
                  </button>
                </div>
              </div>

              <!-- Quitar -->
              <div v-if="juegoForm && juegoForm.quitar" class="bg-amber-50 border border-amber-200 rounded-xl p-3 space-y-3">
                <p class="text-sm text-amber-800">Dejará de venderse en juego.</p>
                <label class="flex items-start gap-2 text-xs text-gray-700 cursor-pointer">
                  <input v-model="juegoForm.convertir" type="checkbox" class="rounded mt-0.5" />
                  <span>
                    Volver a contar el stock en juegos ({{ juegoGestionar }} piezas → 1).
                    <span class="block text-gray-400">Si lo desmarcas, cada pieza queda como una unidad que se vende sola.</span>
                  </span>
                </label>
                <p v-if="juegoError" class="text-xs text-red-600">{{ juegoError }}</p>
                <div class="flex gap-2">
                  <button @click="juegoForm = null" class="flex-1 text-sm text-gray-600 border border-gray-300 rounded-lg py-2">Cancelar</button>
                  <button @click="guardarJuego" :disabled="juegoGuardando"
                    class="flex-1 text-sm font-semibold text-white bg-amber-600 rounded-lg py-2 disabled:opacity-50">
                    {{ juegoGuardando ? 'Guardando...' : 'Quitar' }}
                  </button>
                </div>
              </div>
            </div>

            <div class="border-t border-gray-100" />

            <!-- Variantes personalizadas -->
            <div class="space-y-3">
              <div class="flex items-end justify-between gap-2">
                <div>
                  <p class="text-sm font-medium text-gray-700">Variantes personalizadas</p>
                  <p class="text-xs text-gray-400">Lo que el cliente elige al comprar este producto</p>
                </div>
                <span v-if="vcTiposAsignados.length" class="text-xs font-semibold text-gray-500 bg-gray-100 rounded-full px-2 py-0.5 flex-shrink-0">
                  {{ vcTiposAsignados.length }} {{ vcTiposAsignados.length === 1 ? 'tipo' : 'tipos' }}
                </span>
              </div>

              <!-- Cargando -->
              <div v-if="vcCargando && !vcTiposAsignados.length" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>

              <template v-else>
                <!-- Buscador: solo cuando la lista ya es larga -->
                <div v-if="vcTotalOpciones > 4" class="relative">
                  <MagnifyingGlassIcon class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
                  <input
                    v-model="vcBusqueda"
                    type="text"
                    placeholder="Buscar opción…"
                    class="w-full rounded-lg border border-gray-300 pl-9 pr-8 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                  <button v-if="vcBusqueda" @click="vcBusqueda = ''" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                    <XMarkIcon class="w-4 h-4" />
                  </button>
                </div>

                <p v-if="vcBusqueda.trim() && !vcGruposVisibles.length" class="text-sm text-gray-400 text-center py-3">
                  Ninguna opción coincide con "{{ vcBusqueda }}".
                </p>

                <!-- Un tipo asignado = una tarjeta -->
                <div
                  v-for="grupo in vcGruposVisibles"
                  :key="grupo.tipo_variante_id"
                  class="rounded-xl border border-gray-200 overflow-hidden"
                >
                  <div class="flex items-center gap-2 px-3 py-2.5 bg-gray-50 border-b border-gray-200">
                    <span class="text-sm font-semibold text-gray-800 truncate">{{ grupo.tipo.nombre }}</span>
                    <span :class="['text-[11px] font-semibold rounded-full px-2 py-0.5 flex-shrink-0',
                      grupo.tipo.afecta_precio ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-500']">
                      {{ grupo.tipo.afecta_precio ? 'Afecta precio' : 'Solo diferencia' }}
                    </span>
                    <span class="ml-auto text-xs text-gray-400 flex-shrink-0">{{ grupo.items.length }} opc.</span>
                    <button
                      @click="vcQuitarTipo(grupo.tipo_variante_id)"
                      class="p-1 -mr-1 text-gray-400 hover:text-red-500 transition-colors flex-shrink-0"
                      title="Quitar este tipo del producto"
                    ><TrashIcon class="w-4 h-4" /></button>
                  </div>

                  <div class="divide-y divide-gray-100">
                    <!-- Opciones ya guardadas -->
                    <template v-for="item in grupo.items" :key="item.opcion_id">
                      <!-- Renombrando la opción -->
                      <form
                        v-if="vcCoincide(item.opcion_nombre, grupo.tipo.nombre) && vcEdicion?.opcionId === item.opcion_id"
                        @submit.prevent="vcGuardarNombreOpcion"
                        class="px-3 py-2 space-y-1"
                      >
                        <div class="flex items-center gap-2">
                          <input
                            :ref="fijarVcEdicionInput"
                            v-model="vcEdicion.nombre"
                            maxlength="100"
                            @keydown.esc="vcEdicion = null"
                            class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                          />
                          <button type="submit" :disabled="vcEdicionLoading || !vcEdicion.nombre.trim()" title="Guardar nombre"
                            class="p-1.5 rounded-lg bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50 flex-shrink-0">
                            <CheckIcon class="w-4 h-4" />
                          </button>
                          <button type="button" @click="vcEdicion = null" title="Cancelar" class="p-1.5 text-gray-400 hover:text-gray-600 flex-shrink-0">
                            <XMarkIcon class="w-4 h-4" />
                          </button>
                        </div>
                        <p class="text-[11px] text-gray-400">Cambia en todos los productos que usan esta opción. Las órdenes ya hechas no cambian.</p>
                      </form>
                      <div v-else-if="vcCoincide(item.opcion_nombre, grupo.tipo.nombre)" class="flex items-center gap-2 px-3 py-2">
                        <div class="flex-1 min-w-0">
                          <button @click="vcEditarOpcion(item)" class="group flex items-center gap-1.5 max-w-full text-left" title="Cambiar nombre">
                            <span class="text-sm text-gray-700 truncate">{{ item.opcion_nombre }}</span>
                            <PencilIcon class="w-3.5 h-3.5 text-gray-300 group-hover:text-blue-600 flex-shrink-0" />
                          </button>
                          <p v-if="grupo.tipo.afecta_precio" class="text-[11px] text-gray-400">
                            Se vende en {{ pesos(vcPrecioFinal(grupo.tipo_variante_id, item.opcion_id)) }}
                          </p>
                        </div>
                        <div
                          v-if="grupo.tipo.afecta_precio"
                          class="flex items-center w-32 rounded-lg border border-gray-300 bg-white overflow-hidden focus-within:ring-2 focus-within:ring-blue-500 focus-within:border-blue-500 flex-shrink-0"
                        >
                          <span class="pl-2.5 text-xs font-semibold text-gray-400 select-none">$</span>
                          <InputPesos
                            :model-value="vcPrecios[grupo.tipo_variante_id]?.[item.opcion_id] ?? 0"
                            @update:model-value="vcSetPrecio(grupo.tipo_variante_id, item.opcion_id, $event)"
                            placeholder="0"
                            class="w-full min-w-0 bg-transparent px-1.5 py-1.5 text-sm text-right tabular-nums focus:outline-none"
                          />
                        </div>
                        <button
                          v-if="!esVistaGlobal && item.stock_disponible !== null"
                          @click="abrirStockVarConfig(item, grupo)"
                          :class="['flex-shrink-0 text-xs font-semibold rounded-full px-2.5 py-1 border transition-colors tabular-nums',
                            item.stock_disponible > 0
                              ? 'text-emerald-700 border-emerald-200 hover:bg-emerald-50'
                              : 'text-gray-400 border-gray-200 hover:bg-gray-50']"
                          title="Ajustar stock de esta opción"
                        >{{ item.stock_disponible }} uds.</button>
                      </div>
                    </template>

                    <!-- Opciones recién añadidas (sin guardar) -->
                    <template v-for="op in (vcOpcionesAgregadas[grupo.tipo_variante_id] ?? [])" :key="'pend-' + op.opcion_id">
                      <div v-if="vcCoincide(op.opcion_nombre, grupo.tipo.nombre)" class="relative flex items-center gap-2 px-3 py-2">
                        <span class="absolute left-0 inset-y-0 w-0.5 bg-blue-500" />
                        <div class="flex-1 min-w-0">
                          <p class="text-sm text-gray-700 truncate">
                            {{ op.opcion_nombre }}
                            <span class="ml-1 text-[10px] font-semibold uppercase tracking-wide text-blue-600">nueva</span>
                          </p>
                          <p v-if="grupo.tipo.afecta_precio" class="text-[11px] text-gray-400">
                            Se vende en {{ pesos(vcPrecioFinal(grupo.tipo_variante_id, op.opcion_id)) }}
                          </p>
                        </div>
                        <div
                          v-if="grupo.tipo.afecta_precio"
                          class="flex items-center w-32 rounded-lg border border-gray-300 bg-white overflow-hidden focus-within:ring-2 focus-within:ring-blue-500 focus-within:border-blue-500 flex-shrink-0"
                        >
                          <span class="pl-2.5 text-xs font-semibold text-gray-400 select-none">$</span>
                          <InputPesos
                            :model-value="vcPrecios[grupo.tipo_variante_id]?.[op.opcion_id] ?? 0"
                            @update:model-value="vcSetPrecio(grupo.tipo_variante_id, op.opcion_id, $event)"
                            placeholder="0"
                            class="w-full min-w-0 bg-transparent px-1.5 py-1.5 text-sm text-right tabular-nums focus:outline-none"
                          />
                        </div>
                        <button
                          @click="vcQuitarOpcionAgregada(grupo.tipo_variante_id, op.opcion_id)"
                          class="p-1 text-gray-400 hover:text-red-500 flex-shrink-0"
                          title="No agregar"
                        ><XMarkIcon class="w-4 h-4" /></button>
                      </div>
                    </template>
                  </div>

                  <!-- Opciones del tipo que este producto aún no tiene -->
                  <div
                    v-if="vcOpcFaltantesGrupo(grupo).some(o => vcCoincide(o.nombre, grupo.tipo.nombre))"
                    class="px-3 py-2.5 border-t border-dashed border-gray-200"
                  >
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-400 mb-1.5">Agregar a este producto</p>
                    <div class="flex flex-wrap gap-1.5">
                      <button
                        v-for="op in vcOpcFaltantesGrupo(grupo).filter(o => vcCoincide(o.nombre, grupo.tipo.nombre))"
                        :key="op.id"
                        @click="vcAgregarOpcionAGrupo(grupo, op)"
                        class="inline-flex items-center gap-1 text-xs font-medium text-gray-600 border border-dashed border-gray-300 rounded-full px-2.5 py-1 hover:border-blue-400 hover:text-blue-600 transition-colors"
                      ><PlusIcon class="w-3 h-3" />{{ op.nombre }}</button>
                    </div>
                  </div>

                  <!-- Guardar: aparece solo cuando algo cambió -->
                  <div v-if="vcGrupoCambiado(grupo)" class="px-3 py-2.5 border-t border-gray-100 flex items-center justify-end gap-3">
                    <span class="text-xs text-amber-600 font-medium mr-auto">Cambios sin guardar</span>
                    <button
                      @click="vcGuardarTipo(grupo.tipo_variante_id)"
                      :disabled="!!vcGuardando[grupo.tipo_variante_id]"
                      class="bg-blue-600 text-white rounded-lg px-4 py-1.5 text-xs font-semibold hover:bg-blue-700 disabled:opacity-40 transition-colors"
                    >{{ vcGuardando[grupo.tipo_variante_id] ? 'Guardando…' : 'Guardar cambios' }}</button>
                  </div>
                </div>

                <p v-if="!vcTiposAsignados.length && !vcPendingOpciones.length" class="text-sm text-gray-400 text-center py-2">
                  Este producto aún no tiene variantes.
                </p>

                <!-- Agregar un tipo nuevo: lista con buscador -->
                <template v-if="!vcPendingOpciones.length">
                  <button
                    v-if="!vcSelectorAbierto"
                    @click="vcAbrirSelector"
                    class="w-full flex items-center justify-center gap-1.5 text-sm font-semibold text-blue-600 border border-dashed border-blue-300 rounded-xl py-2.5 hover:bg-blue-50 transition-colors"
                  ><PlusIcon class="w-4 h-4" />Agregar tipo de variante</button>

                  <div v-else class="rounded-xl border border-gray-200 overflow-hidden shadow-sm">
                    <div class="flex items-center gap-2 px-3 py-2 border-b border-gray-200">
                      <MagnifyingGlassIcon class="w-4 h-4 text-gray-400 flex-shrink-0" />
                      <input
                        ref="vcSelectorInput"
                        v-model="vcSelectorBusqueda"
                        type="text"
                        placeholder="Buscar tipo u opción…"
                        @keydown.esc="vcSelectorAbierto = false"
                        @keydown.enter.prevent="vcTiposDisponibles.filter(t => t.opciones.length).length === 1 && vcElegirTipo(vcTiposDisponibles.find(t => t.opciones.length))"
                        class="flex-1 min-w-0 text-sm bg-transparent py-1 outline-none border-0"
                      />
                      <button @click="vcSelectorAbierto = false" class="p-1 text-gray-400 hover:text-gray-600 flex-shrink-0" title="Cerrar">
                        <XMarkIcon class="w-4 h-4" />
                      </button>
                    </div>

                    <div class="max-h-64 overflow-y-auto divide-y divide-gray-100">
                      <button
                        v-for="tipo in vcTiposDisponibles"
                        :key="tipo.id"
                        @click="vcElegirTipo(tipo)"
                        :disabled="!tipo.opciones.length"
                        class="w-full flex items-center gap-2 px-3 py-2.5 text-left hover:bg-gray-50 disabled:cursor-not-allowed transition-colors"
                      >
                        <div class="flex-1 min-w-0">
                          <p :class="['text-sm font-medium truncate', tipo.opciones.length ? 'text-gray-800' : 'text-gray-400']">{{ tipo.nombre }}</p>
                          <p class="text-[11px] text-gray-400 truncate">
                            {{ tipo.opciones.length ? tipo.opciones.map(o => o.nombre).join(' · ') : 'Sin opciones: agrégalas en Variantes' }}
                          </p>
                        </div>
                        <span :class="['text-[11px] font-semibold rounded-full px-2 py-0.5 flex-shrink-0 whitespace-nowrap',
                          tipo.afecta_precio ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-500']">
                          {{ tipo.afecta_precio ? 'Afecta precio' : 'Solo diferencia' }}
                        </span>
                        <ChevronRightIcon v-if="tipo.opciones.length" class="w-4 h-4 text-gray-300 flex-shrink-0" />
                      </button>

                      <p v-if="!vcTiposDisponibles.length" class="px-3 py-4 text-sm text-gray-400 text-center">
                        {{ vcSelectorBusqueda.trim()
                          ? `Ningún tipo coincide con "${vcSelectorBusqueda}".`
                          : 'Este producto ya tiene todos los tipos. Crea uno nuevo en Variantes.' }}
                      </p>
                    </div>
                  </div>
                </template>

                <!-- Configurando el tipo nuevo -->
                <div v-if="vcPendingOpciones.length" class="rounded-xl border-2 border-blue-500/30 overflow-hidden">
                  <div class="flex items-center gap-2 px-3 py-2.5 border-b border-gray-200">
                    <span class="text-sm font-semibold text-gray-800 truncate">{{ vcTipoNuevo?.nombre }}</span>
                    <span :class="['text-[11px] font-semibold rounded-full px-2 py-0.5 flex-shrink-0',
                      vcTipoNuevo?.afecta_precio ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-500']">
                      {{ vcTipoNuevo?.afecta_precio ? 'Afecta precio' : 'Solo diferencia' }}
                    </span>
                    <span class="ml-auto text-[10px] font-semibold uppercase tracking-wide text-blue-600 flex-shrink-0">Nuevo</span>
                  </div>
                  <p v-if="vcTipoNuevo?.afecta_precio" class="px-3 pt-2 text-xs text-gray-500">
                    Pon el precio de venta de cada versión y quita con la ✕ las que este producto no tiene.
                    En 0 se vende al precio del producto.
                  </p>
                  <div class="divide-y divide-gray-100">
                    <div v-for="op in vcPendingOpciones" :key="op.opcion_id" class="flex items-center gap-2 px-3 py-2">
                      <div class="flex-1 min-w-0">
                        <p class="text-sm text-gray-700 truncate">{{ op.nombre }}</p>
                        <p v-if="vcTipoNuevo?.afecta_precio" class="text-[11px] text-gray-400">
                          Se vende en {{ pesos(Number(op.precio_adicional) > 0 ? Number(op.precio_adicional) : Number(itemGestionar?.producto?.precio_base ?? 0)) }}
                        </p>
                      </div>
                      <div
                        v-if="vcTipoNuevo?.afecta_precio"
                        class="flex items-center w-32 rounded-lg border border-gray-300 bg-white overflow-hidden focus-within:ring-2 focus-within:ring-blue-500 focus-within:border-blue-500 flex-shrink-0"
                      >
                        <span class="pl-2.5 text-xs font-semibold text-gray-400 select-none">$</span>
                        <InputPesos
                          v-model="op.precio_adicional"
                          placeholder="0"
                          class="w-full min-w-0 bg-transparent px-1.5 py-1.5 text-sm text-right tabular-nums focus:outline-none"
                        />
                      </div>
                      <button
                        v-if="vcPendingOpciones.length > 1"
                        type="button"
                        @click="vcQuitarPendiente(op.opcion_id)"
                        class="p-1 text-gray-400 hover:text-red-500 flex-shrink-0"
                        title="No agregar"
                        :aria-label="`No agregar ${op.nombre}`"
                      ><XMarkIcon class="w-4 h-4" /></button>
                    </div>
                  </div>
                  <!-- Las que se quitaron, por si fue sin querer -->
                  <div v-if="vcOpcionesSinEscoger.length" class="px-3 py-2.5 border-t border-dashed border-gray-200">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-400 mb-1.5">No se agregan</p>
                    <div class="flex flex-wrap gap-1.5">
                      <button
                        v-for="op in vcOpcionesSinEscoger"
                        :key="op.id"
                        type="button"
                        @click="vcPonerPendiente(op)"
                        class="inline-flex items-center gap-1 text-xs font-medium text-gray-600 border border-dashed border-gray-300 rounded-full px-2.5 py-1 hover:border-blue-400 hover:text-blue-600 transition-colors"
                      ><PlusIcon class="w-3 h-3" />{{ op.nombre }}</button>
                    </div>
                  </div>
                  <div class="flex gap-2 px-3 py-2.5 border-t border-gray-100">
                    <button
                      @click="vcAddTipoId = ''; vcPendingOpciones = []"
                      class="flex-1 text-sm text-gray-600 border border-gray-300 rounded-lg py-2 hover:bg-gray-50"
                    >Cancelar</button>
                    <button
                      @click="vcGuardarNuevoTipo"
                      :disabled="!!vcGuardando['nuevo']"
                      class="flex-1 text-sm font-semibold text-white bg-blue-600 rounded-lg py-2 hover:bg-blue-700 disabled:opacity-50"
                    >{{ vcGuardando['nuevo'] ? 'Guardando…' : 'Agregar al producto' }}</button>
                  </div>
                </div>
              </template>
            </div>

            <div class="border-t border-gray-100" />

            <!-- Agregar stock -->
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Agregar stock</label>
              <!-- En juego se escribe como llega (juegos) o pieza por pieza -->
              <div v-if="juegoGestionar" class="flex rounded-lg border border-gray-200 overflow-hidden text-xs font-medium mb-2">
                <button type="button" @click="stockEnJuegos = true"
                  :class="['flex-1 py-1.5', stockEnJuegos ? 'bg-blue-600 text-white' : 'bg-white text-gray-600']">
                  En juegos (de {{ juegoGestionar }})
                </button>
                <button type="button" @click="stockEnJuegos = false"
                  :class="['flex-1 py-1.5', !stockEnJuegos ? 'bg-blue-600 text-white' : 'bg-white text-gray-600']">
                  En piezas sueltas
                </button>
              </div>
              <div class="flex gap-2">
                <input
                  v-numero="'entero'"
                  v-model.number="nuevoStock"
                  type="number"
                  min="1"
                  class="flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Cantidad"
                />
                <button
                  @click="guardarStock"
                  :disabled="stockLoading"
                  class="bg-green-600 text-white rounded-lg px-4 py-2 text-sm font-semibold hover:bg-green-700 disabled:opacity-50 flex items-center gap-1"
                >
                  <PlusIcon class="w-4 h-4" />
                  Agregar
                </button>
              </div>
              <p v-if="juegoGestionar && stockEnJuegos && nuevoStock > 0" class="text-xs text-gray-500 mt-1">
                = {{ nuevoStock * juegoGestionar }} piezas
              </p>
              <p v-if="esVistaGlobal" class="text-xs text-blue-600 mt-1">Se agregará a todas las tiendas donde existe este producto</p>
              <input
                v-model="stockMotivo"
                class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Motivo (opcional)"
              />
              <p v-if="stockError" class="text-xs text-red-600 mt-1">{{ stockError }}</p>
            </div>

            <!-- Quitar stock — solo tienda individual -->
            <template v-if="!esVistaGlobal">
              <div class="border-t border-gray-100" />
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">
                  Quitar stock
                  <span v-if="quitarStockAsignado > 0" class="text-gray-400 font-normal">(máx {{ quitarStockMax }})</span>
                </label>
                <p v-if="quitarStockAsignado > 0" class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-2">
                  {{ quitarStockMax === 0
                    ? `Las ${quitarStockAsignado} unidad(es) de este producto ya están asignadas a una tela/opción concreta. Para quitar de aquí, primero quita stock en su pastilla (arriba) y luego vuelve aquí.`
                    : `${quitarStockAsignado} unidad(es) ya están asignadas a una tela/opción y no se pueden quitar desde aquí — solo hay ${quitarStockMax} sin asignar.` }}
                </p>
                <div class="flex gap-2">
                  <input
                    v-numero="'entero'"
                    v-model.number="quitarStockCant"
                    type="number"
                    min="1"
                    :max="quitarStockAsignado > 0 ? quitarStockMax : undefined"
                    class="flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400"
                    placeholder="Cantidad a quitar"
                  />
                  <button
                    @click="quitarStock"
                    :disabled="quitarStockLoad || (quitarStockAsignado > 0 && quitarStockMax === 0)"
                    class="bg-red-500 text-white rounded-lg px-4 py-2 text-sm font-semibold hover:bg-red-600 disabled:opacity-50 flex items-center gap-1"
                  >
                    <XMarkIcon class="w-4 h-4" />
                    Quitar
                  </button>
                </div>
                <!-- Usa la misma unidad que se eligió arriba en "Agregar stock" -->
                <p v-if="juegoGestionar" class="text-xs text-gray-500 mt-1">
                  {{ stockEnJuegos ? `En juegos de ${juegoGestionar}` : 'En piezas sueltas' }}
                  <template v-if="quitarStockCant > 0"> — se quitan {{ aPiezas(quitarStockCant) }} pieza(s)</template>
                  · hay {{ enJuegos(itemGestionar?.cantidad_disponible, juegoGestionar) }}
                </p>
                <input
                  v-model="quitarStockMotivo"
                  class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400"
                  placeholder="Motivo (ej: Error de conteo, daño...)"
                />
                <p v-if="quitarStockError" class="text-xs text-red-600 mt-1">{{ quitarStockError }}</p>
              </div>
            </template>

            </template>

            <!-- Eliminar producto: solo supervisor (el servidor también lo frena) -->
            <div v-if="auth.isSupervisor" class="border-t border-gray-100" />
            <div v-if="auth.isSupervisor">
              <template v-if="!eliminarConfirm">
                <button
                  @click="eliminarConfirm = true"
                  class="w-full border border-red-300 text-red-600 rounded-lg py-2.5 text-sm font-semibold hover:bg-red-50 transition-colors"
                >
                  Eliminar producto
                </button>
              </template>
              <template v-else>
                <p class="text-sm text-red-700 font-semibold mb-2">¿Seguro que quieres eliminar este producto? Desaparecerá de todo el sistema.</p>
                <div class="flex gap-2">
                  <button
                    @click="eliminarConfirm = false"
                    class="flex-1 border border-gray-300 text-gray-600 rounded-lg py-2 text-sm font-semibold hover:bg-gray-50"
                  >
                    Cancelar
                  </button>
                  <button
                    @click="eliminarProducto"
                    :disabled="eliminarLoading"
                    class="flex-1 bg-red-600 text-white rounded-lg py-2 text-sm font-bold hover:bg-red-700 disabled:opacity-50 transition-colors"
                  >
                    {{ eliminarLoading ? 'Eliminando...' : 'Sí, eliminar' }}
                  </button>
                </div>
              </template>
            </div>

          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Historial de movimientos -->
    <Transition name="fade">
      <div v-if="mostrarHistorial" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarHistorial = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[80vh] flex flex-col">
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <div>
              <h3 class="text-lg font-bold text-gray-800">Historial de movimientos</h3>
              <p class="text-xs text-gray-500 mt-0.5">{{ itemHistorial?.producto_nombre }}</p>
            </div>
            <button @click="mostrarHistorial = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div class="px-5 pt-3 flex-shrink-0">
            <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
              <button type="button" @click="vistaHistorial = 'movimientos'"
                :class="['flex-1 text-xs font-semibold rounded-lg py-1.5', vistaHistorial === 'movimientos' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
                Movimientos
              </button>
              <button type="button" @click="verKardex"
                :class="['flex-1 text-xs font-semibold rounded-lg py-1.5', vistaHistorial === 'kardex' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
                Kardex
              </button>
            </div>
          </div>

          <!-- Kardex: el libro del stock con el saldo que dejó cada movimiento -->
          <div v-if="vistaHistorial === 'kardex'" class="overflow-y-auto flex-1 px-5 py-3 space-y-3">
            <div class="flex flex-wrap gap-1.5">
              <button v-for="n in NIVELES_KARDEX" :key="n.valor" type="button"
                @click="kardexFiltro.nivel = n.valor; cargarKardex()"
                :class="['rounded-full text-xs font-semibold px-3 py-1', kardexFiltro.nivel === n.valor ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']">
                {{ n.label }}
              </button>
              <span class="w-px bg-gray-200 mx-1" />
              <button type="button" @click="kardexFiltro.campo = 'disponible'; cargarKardex()"
                :class="['rounded-full text-xs font-semibold px-3 py-1', kardexFiltro.campo === 'disponible' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']">
                Unidades
              </button>
              <button type="button" @click="kardexFiltro.campo = 'reservada'; cargarKardex()"
                :class="['rounded-full text-xs font-semibold px-3 py-1', kardexFiltro.campo === 'reservada' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600']">
                Apartadas
              </button>
            </div>

            <div v-if="kardexCargando" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>
            <template v-else>
              <p v-if="!kardex.cuadra" class="text-xs font-semibold text-red-700 bg-red-50 rounded-lg px-3 py-2">
                El saldo guardado no coincide con la suma del libro: hubo un cambio que no quedó anotado. Esta noche se anota como "Descuadre".
              </p>
              <p v-else-if="kardex.data.length" class="text-xs text-gray-500">
                El libro cuadra con el saldo guardado.
                <span v-if="kardex.total > kardex.data.length">Se ven los últimos {{ kardex.data.length }} de {{ kardex.total }}.</span>
              </p>

              <div v-if="!kardex.data.length" class="text-sm text-gray-400 text-center py-8">Sin movimientos en el libro</div>
              <div v-for="k in kardex.data" :key="k.id" class="flex items-start gap-3 py-2 border-b border-gray-50 last:border-0">
                <span class="mt-0.5 text-xs font-bold px-2 py-0.5 rounded-full shrink-0" :class="TIPO_KARDEX[k.tipo]?.clase">
                  {{ TIPO_KARDEX[k.tipo]?.label ?? k.tipo }}
                </span>
                <div class="flex-1 min-w-0">
                  <p class="text-sm text-gray-800">
                    <span :class="['font-semibold', k.cantidad < 0 ? 'text-red-600' : 'text-green-700']">{{ cantidadKardex(k.cantidad) }}</span>
                    <span class="text-gray-400"> · queda </span>
                    <span class="font-semibold">{{ cantidadKardex(k.saldo).replace('+', '') }}</span>
                  </p>
                  <p v-if="k.detalle || (esVistaGlobal && k.tienda)" class="text-xs text-gray-600 truncate">
                    {{ [esVistaGlobal ? k.tienda : null, k.detalle].filter(Boolean).join(' · ') }}
                  </p>
                  <p class="text-xs text-gray-500 break-words">
                    <button v-if="k.documento_tipo === 'orden' && k.documento_id" type="button"
                      @click="mostrarHistorial = false; router.push({ name: 'orden-detalle', params: { id: k.documento_id } })"
                      class="font-semibold text-blue-600 underline">{{ k.documento_ref || 'Orden' }}</button>
                    <span v-else-if="k.documento_tipo">{{ DOCUMENTO_KARDEX[k.documento_tipo] ?? k.documento_tipo }}{{ k.documento_id ? ' #' + k.documento_id : '' }}</span>
                    <span v-if="k.motivo">{{ k.documento_tipo ? ' · ' : '' }}{{ k.motivo }}</span>
                  </p>
                  <p class="text-xs text-gray-400">
                    {{ new Date(k.fecha).toLocaleString('es-CO', { timeZone: 'America/Bogota', day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) }}
                    <span v-if="k.usuario"> · {{ k.usuario }}</span>
                    <span v-else-if="k.origen !== 'web'"> · automático</span>
                  </p>
                </div>
              </div>
            </template>
          </div>

          <div v-else class="overflow-y-auto flex-1 px-5 py-4 space-y-2">
            <div v-if="movimientosLoading" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>
            <div v-else-if="movimientos.length === 0" class="text-sm text-gray-400 text-center py-8">Sin movimientos registrados</div>
            <div v-else v-for="m in movimientos" :key="m.id" class="flex items-start gap-3 py-2 border-b border-gray-50 last:border-0">
              <span
                class="mt-0.5 text-xs font-bold px-2 py-0.5 rounded-full shrink-0"
                :class="m.tipo === 'entrada' ? 'bg-green-100 text-green-700' : m.tipo === 'reserva' ? 'bg-amber-100 text-amber-700' : m.tipo === 'salida' ? 'bg-red-100 text-red-700' : 'bg-blue-100 text-blue-700'"
              >
                {{ m.tipo === 'entrada' ? 'Entrada' : m.tipo === 'salida' ? 'Salida' : m.tipo === 'reserva' ? 'Reserva' : 'Liberación' }}
              </span>
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800">{{ m.cantidad }} unidad(es)</p>
                <p v-if="m.variante" class="text-xs text-gray-600 truncate">
                  {{ [m.variante.marca, m.variante.marca_tela, m.variante.nombre_color].filter(Boolean).join(' · ') }}
                </p>
                <!-- El motivo guardado nombra la orden por su id de tabla
                     ("Orden #12"), que no es el número que lleva la orden ni
                     se puede buscar. El servidor manda la referencia de
                     verdad; se muestra esa y se deja abrir la orden. -->
                <p class="text-xs text-gray-500 truncate">
                  <button
                    v-if="m.orden_id"
                    type="button"
                    @click="mostrarHistorial = false; router.push({ name: 'orden-detalle', params: { id: m.orden_id } })"
                    class="font-semibold text-blue-600 underline"
                  >{{ m.orden_referencia }}</button>
                  {{ m.orden_id ? textoSinLaOrden(m.motivo) : (m.motivo ?? '—') }}
                </p>
                <p class="text-xs text-gray-400">{{ new Date(m.created_at).toLocaleString('es-CO', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) }}</p>
              </div>
            </div>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: quién tiene reservado -->
    <Transition name="fade">
      <div v-if="mostrarReservas" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarReservas = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[80vh] flex flex-col">
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <div>
              <h3 class="text-lg font-bold text-gray-800">Apartado</h3>
              <p class="text-xs text-gray-500 mt-0.5">
                {{ itemReservas?.producto_nombre }}<span v-if="itemReservas?.tienda_nombre"> · {{ itemReservas.tienda_nombre }}</span>
              </p>
            </div>
            <button @click="mostrarReservas = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-2">
            <div v-if="reservasLoading" class="flex justify-center py-10"><IconoS class="w-8 h-8 text-blue-500" /></div>

            <!-- El servidor atrapó un error suyo y lo manda escrito. Se
                 muestra tal cual: es para copiarlo y arreglarlo, no para
                 que el usuario lo entienda. -->
            <div v-else-if="itemReservas?.error_interno"
                 class="text-sm text-red-800 bg-red-50 border border-red-200 rounded-lg px-3 py-3 space-y-2">
              <p class="font-semibold">El servidor falló al armar esta lista.</p>
              <p class="text-xs font-mono break-all bg-white/60 rounded px-2 py-1">{{ itemReservas.error_interno }}</p>
              <p class="text-xs">Copia ese texto y pásalo: dice exactamente qué se rompió.</p>
            </div>

            <!-- La consulta falló: no es que no haya nada, es que no se pudo
                 preguntar. Va antes que todo lo demás porque de una respuesta
                 que no llegó no se puede concluir nada. -->
            <div v-else-if="itemReservas?.error_consulta"
                 class="text-sm text-red-800 bg-red-50 border border-red-200 rounded-lg px-3 py-3 space-y-2">
              <p>
                No se pudo consultar quién lo tiene apartado:
                {{ itemReservas.error_consulta }}.
              </p>
              <button type="button" @click="abrirReservas(
                        { producto_id: itemReservas.producto_id, producto: { nombre: itemReservas.producto_nombre } },
                        itemReservas.tienda_id, itemReservas.tienda_nombre, itemReservas.reservado_en_pantalla)"
                      class="font-medium underline">Reintentar →</button>
            </div>

            <!-- Si el servidor no dice de qué tienda habla, ningún otro aviso
                 de abajo puede sostenerse — un cero suyo podría ser el dos de
                 otra tienda. -->
            <div v-else-if="! itemReservas?.respuesta_fiable && !hayQuienLoAparte && itemReservas?.reservado_en_pantalla > 0"
                 class="text-sm text-gray-700 bg-gray-50 border border-gray-200 rounded-lg px-3 py-3">
              La pantalla dice {{ itemReservas.reservado_en_pantalla }} apartado(s)
              y el servidor no devolvió de quién son. No quiere decir que no haya
              nada: quiere decir que desde aquí no se puede saber todavía.
              El servidor se está actualizando — vuelve a intentarlo en unos minutos.
            </div>
            <!-- El contador de inventario (fresco, no el de la tarjeta) dice
                 > 0 y no encontramos ninguna orden que lo sostenga: no es que
                 no haya nada, es que el número está mal. -->
            <!-- El detalle que se pudo traer no es el de la tienda que se
                 preguntó: un vendedor ve el número de cualquier tienda (es el
                 mismo de la tarjeta) pero las órdenes solo de la suya. Decirlo
                 es lo que evita el viejo "dice apartado y aquí dice que no hay
                 nada". -->
            <div v-else-if="itemReservas?.detalle_limitado && itemReservas?.reservado_actual > 0"
                 class="text-sm text-blue-800 bg-blue-50 border border-blue-200 rounded-lg px-3 py-3 space-y-2">
              <p>
                Hay <span class="font-semibold">{{ itemReservas.reservado_actual }} apartado(s)</span>
                <span v-if="itemReservas.tienda_nombre"> en {{ itemReservas.tienda_nombre }}</span>.
                Ver de qué orden y de qué cliente es solo lo puede un supervisor.
              </p>
              <p v-if="itemReservas.por_tienda?.length" class="text-xs">
                Dónde está:
                <span v-for="(t, i) in itemReservas.por_tienda" :key="t.tienda_id">
                  {{ i ? ' · ' : '' }}{{ t.tienda_nombre }}: {{ t.reservado }}
                </span>
              </p>
              <p v-if="hayQuienLoAparte" class="text-xs">Abajo salen solo las de tu tienda.</p>
            </div>

            <div v-else-if="!hayQuienLoAparte && itemReservas?.reservado_actual > 0" class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-3 space-y-2">
              <!-- En qué tienda está ese apartado que nadie sostiene. Sin esto
                   había que salir a buscarlo tienda por tienda, que es justo lo
                   que uno quiere saber al abrir esto desde el total. -->
              <p v-if="itemReservas.por_tienda?.length" class="text-xs font-semibold">
                Está en:
                <span v-for="(t, i) in itemReservas.por_tienda" :key="t.tienda_id">
                  {{ i ? ' · ' : '' }}{{ t.tienda_nombre }}: {{ t.reservado }}
                </span>
              </p>
              <p>
                <span class="font-semibold">Descuadre:</span> el inventario dice
                {{ itemReservas.reservado_actual }} apartado, pero ninguna orden lo sostiene.
              </p>

              <!-- La pregunta que seguía: ¿la unidad sigue en la tienda o ya
                   se la llevó el cliente? Si hay una entrega sin descontar, ya
                   salió, y entonces "En tienda" también está de más. -->
              <template v-if="itemReservas.entregas_sin_descontar?.length">
                <p class="font-semibold">Ya se entregó y nunca descontó:</p>
                <p v-for="e in itemReservas.entregas_sin_descontar" :key="e.orden_id" class="text-xs">
                  <button type="button"
                          @click="mostrarReservas = false; router.push({ name: 'orden-detalle', params: { id: e.orden_id } })"
                          class="font-semibold underline">{{ e.referencia }}</button>
                  — {{ e.cantidad }} unidad(es). Esa ya salió de la tienda, así que
                  "En tienda" también está de más.
                </p>
                <p class="text-xs">
                  El botón de abajo solo suelta el Apartado; para bajar también el
                  "En tienda" hay que corregirlo desde el panel de descuadres.
                </p>
              </template>

              <p v-else-if="itemReservas.sabe_de_entregas">
                Ninguna orden entregada de este producto quedó sin descontar, así
                que la unidad sigue en la tienda: lo único que sobra es el
                Apartado. Suele ser una orden vieja que se canceló sin liberar.
              </p>
              <div v-if="auth.isSupervisor" class="flex items-center gap-3 flex-wrap">
                <button
                  v-if="itemReservas?.tienda_id"
                  type="button"
                  :disabled="corrigiendoDescuadre"
                  @click="corregirDesdeReservas"
                  class="bg-amber-600 text-white text-xs font-semibold px-3 py-1.5 rounded-lg hover:bg-amber-700 disabled:opacity-50 transition-colors"
                >{{ corrigiendoDescuadre ? 'Corrigiendo...' : 'Corregir solo el Apartado' }}</button>
                <button type="button" @click="mostrarReservas = false; abrirDescuadres()" class="text-amber-900 font-medium underline text-xs">
                  Revisar todos los descuadres del catálogo →
                </button>
              </div>
            </div>

            <!-- El producto no tiene nada apartado pero una tela o medida suya
                 sí: son dos contadores distintos y se mueven aparte. -->
            <div v-else-if="!hayQuienLoAparte && itemReservas?.reservado_variantes > 0"
                 class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-3">
              <p>
                El producto no tiene nada apartado, pero sus tapizados o medidas
                suman <span class="font-semibold">{{ itemReservas.reservado_variantes }}</span>.
                Los dos contadores se mueven aparte, así que ese sobra: revísalo en
                <button type="button" @click="mostrarReservas = false; abrirDescuadres()" class="font-medium underline">
                  los descuadres del catálogo →
                </button>
              </p>
            </div>

            <!-- La tarjeta decía un número y el inventario ya dice otro: el
                 de la tarjeta quedó viejo. Decirlo es la diferencia entre
                 entender lo que pasa y quedarse mirando un "no hay nada
                 apartado" con un 1 dibujado al lado. -->
            <div v-else-if="!hayQuienLoAparte && itemReservas?.reservado_en_pantalla > 0"
                 class="text-sm text-blue-800 bg-blue-50 border border-blue-200 rounded-lg px-3 py-3">
              Ya no hay nada apartado
              <span v-if="itemReservas.tienda_nombre">en {{ itemReservas.tienda_nombre }}</span>.
              La pantalla decía {{ itemReservas.reservado_en_pantalla }}, pero el
              inventario ahora mismo dice 0: ese número se soltó después de que
              cargó la lista.
              <button type="button" @click="mostrarReservas = false; cargarInventario(true)"
                      class="font-medium underline">Actualizar la lista →</button>
            </div>

            <div v-else-if="!hayQuienLoAparte" class="text-sm text-gray-400 text-center py-8">No hay nada apartado</div>

            <!-- Hay órdenes, pero no alcanzan a explicar todo el contador:
                 parte del apartado sobra y sin esto no se notaba. -->
            <div v-if="apartadoSinOrden > 0 && hayQuienLoAparte"
                 class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 space-y-1">
              <p>
                De los {{ itemReservas.reservado_actual }} apartados,
                <span class="font-semibold">{{ apartadoSinOrden }}</span> no los sostiene ninguna orden ni surtido.
              </p>
              <!-- La misma pregunta de siempre, también cuando el apartado
                   sobra solo en parte: ¿esa unidad sigue en la tienda o ya se
                   la llevó el cliente? -->
              <p v-for="e in itemReservas.entregas_sin_descontar" :key="e.orden_id" class="text-xs">
                <button type="button"
                        @click="mostrarReservas = false; router.push({ name: 'orden-detalle', params: { id: e.orden_id } })"
                        class="font-semibold underline">{{ e.referencia }}</button>
                se entregó y nunca descontó ({{ e.cantidad }}): esa ya salió, así que
                "En tienda" también está de más.
              </p>
              <p v-if="itemReservas.sabe_de_entregas && ! itemReservas.entregas_sin_descontar?.length" class="text-xs">
                Ninguna orden entregada quedó sin descontar, así que esas unidades
                siguen en la tienda: lo único que sobra es el apartado.
              </p>
              <button v-if="auth.isSupervisor" type="button"
                      @click="mostrarReservas = false; abrirDescuadres()"
                      class="font-medium underline text-xs">Revisar los descuadres →</button>
            </div>

            <FilasApartado
              :ordenes="reservas"
              :surtidos="surtidosApartan"
              :mostrar-tienda="!itemReservas?.tienda_nombre"
              @ir-orden="irAOrdenReservada"
            />
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: descuadres de todo el catálogo (solo supervisor) -->
    <Transition name="fade">
      <div v-if="mostrarDescuadres" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarDescuadres = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[80vh] flex flex-col">
          <div class="flex items-center justify-between px-5 pt-5 pb-3 border-b border-gray-100 flex-shrink-0">
            <div>
              <h3 class="text-lg font-bold text-gray-800">Descuadres de inventario</h3>
              <p class="text-xs text-gray-500 mt-0.5">Dos tipos: reservas fantasma y entregas que no descontaron</p>
            </div>
            <button @click="mostrarDescuadres = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <div v-if="totalDescuadres > 0" class="px-5 pt-3 flex-shrink-0">
            <button
              type="button"
              :disabled="corrigiendoDescuadre"
              @click="corregirDescuadre()"
              class="w-full bg-amber-600 text-white text-sm font-semibold py-2 rounded-lg hover:bg-amber-700 disabled:opacity-50 transition-colors"
            >{{ corrigiendoDescuadre ? 'Corrigiendo...' : `Corregir los ${totalDescuadres} de una vez` }}</button>
          </div>
          <div class="overflow-y-auto flex-1 px-5 py-4 space-y-4">
            <div v-if="descuadresLoading" class="text-sm text-gray-400 text-center py-8">Buscando en todo el catálogo...</div>
            <template v-else>
              <div v-if="totalDescuadres === 0" class="text-sm text-gray-400 text-center py-8">Ningún descuadre — todo cuadra</div>

              <!-- Entregas que nunca descontaron: la unidad SÍ salió de la
                   tienda — baja Disponible y Reservado juntos. Va primero
                   porque es la más delicada: mientras no se corrija, la
                   tienda cree tener stock que ya vendió. -->
              <div v-if="descuadresEntregas.length" class="space-y-2">
                <p class="text-xs font-semibold text-red-700 uppercase">Ya se entregaron, nunca descontaron ({{ descuadresEntregas.length }})</p>
                <div v-for="d in descuadresEntregas" :key="'e-' + d.producto_id + '-' + d.tienda_id" class="flex items-center justify-between gap-3 py-2 border-b border-gray-50 last:border-0">
                  <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-gray-800 truncate">{{ d.producto_nombre }}</p>
                    <p class="text-xs text-gray-500">{{ d.tienda_nombre }} · {{ d.ordenes.join(', ') }}</p>
                    <p class="text-xs text-gray-400">En tienda {{ d.disponible_actual }} → <span class="font-semibold text-red-600">{{ d.disponible_despues }}</span></p>
                  </div>
                  <button
                    type="button"
                    :disabled="corrigiendoDescuadre"
                    @click="corregirDescuadre(d, 'entrega')"
                    class="flex-shrink-0 text-xs font-semibold text-red-700 border border-red-300 bg-red-50 px-2.5 py-1.5 rounded-lg hover:bg-red-100 disabled:opacity-50 transition-colors"
                  >Corregir</button>
                </div>
              </div>

              <!-- Reservado sin ninguna orden real detrás: la unidad nunca
                   salió — solo se suelta el contador. -->
              <div v-if="descuadresReservados.length" class="space-y-2">
                <p class="text-xs font-semibold text-amber-700 uppercase">Apartado sin orden que lo sostenga ({{ descuadresReservados.length }})</p>
                <div v-for="d in descuadresReservados" :key="'r-' + d.producto_id + '-' + d.tienda_id" class="flex items-center justify-between gap-3 py-2 border-b border-gray-50 last:border-0">
                  <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-gray-800 truncate">{{ d.producto_nombre }}</p>
                    <p class="text-xs text-gray-500">{{ d.tienda_nombre }}</p>
                    <p class="text-xs text-gray-400">Contador {{ d.contador }} · Real {{ d.real }}
                      <span class="font-semibold" :class="d.diferencia > 0 ? 'text-amber-600' : 'text-red-600'">({{ d.diferencia > 0 ? '+' : '' }}{{ d.diferencia }})</span>
                    </p>
                  </div>
                  <button
                    type="button"
                    :disabled="corrigiendoDescuadre"
                    @click="corregirDescuadre(d, 'reservado')"
                    class="flex-shrink-0 text-xs font-semibold text-amber-700 border border-amber-300 bg-amber-50 px-2.5 py-1.5 rounded-lg hover:bg-amber-100 disabled:opacity-50 transition-colors"
                  >Corregir</button>
                </div>
              </div>

              <!-- Reservado a nivel de UNA variante (tela/medida), aparte del
                   total del producto — el mismo problema, pero en la otra
                   tabla que nadie más auditaba. -->
              <div v-if="descuadresVariante.length" class="space-y-2">
                <p class="text-xs font-semibold text-violet-700 uppercase">Apartado en una variante, sin orden ({{ descuadresVariante.length }})</p>
                <div v-for="d in descuadresVariante" :key="'v-' + d.variante_id + '-' + d.tienda_id" class="flex items-center justify-between gap-3 py-2 border-b border-gray-50 last:border-0">
                  <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-gray-800 truncate">{{ d.producto_nombre }} <span class="text-gray-400 font-normal">· {{ d.variante_nombre }}</span></p>
                    <p class="text-xs text-gray-500">{{ d.tienda_nombre }}</p>
                    <p class="text-xs text-gray-400">Contador {{ d.contador }} · Real {{ d.real }}
                      <span class="font-semibold" :class="d.diferencia > 0 ? 'text-violet-600' : 'text-red-600'">({{ d.diferencia > 0 ? '+' : '' }}{{ d.diferencia }})</span>
                    </p>
                  </div>
                  <button
                    type="button"
                    :disabled="corrigiendoDescuadre"
                    @click="corregirDescuadre(d, 'reservado_variante')"
                    class="flex-shrink-0 text-xs font-semibold text-violet-700 border border-violet-300 bg-violet-50 px-2.5 py-1.5 rounded-lg hover:bg-violet-100 disabled:opacity-50 transition-colors"
                  >Corregir</button>
                </div>
              </div>
            </template>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Agregar/Quitar stock a variante -->
    <Transition name="fade">
      <div v-if="mostrarStockVariante" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarStockVariante = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">{{ varianteStockModo === 'agregar' ? 'Agregar' : 'Quitar' }} stock · variante</h3>
              <p class="text-xs text-gray-500 mt-0.5">
                {{ [varianteStockItem?.variante?.marca, varianteStockItem?.variante?.marca_tela, varianteStockItem?.variante?.nombre_color].filter(Boolean).join(' · ') }}
              </p>
            </div>
            <button @click="mostrarStockVariante = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <!-- Toggle agregar / quitar -->
          <div class="flex rounded-lg border border-gray-200 overflow-hidden text-sm font-medium">
            <button @click="varianteStockModo = 'agregar'; varianteStockCantidad = 1"
              :class="['flex-1 py-2 transition-colors', varianteStockModo === 'agregar' ? 'bg-green-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              + Agregar
            </button>
            <button @click="varianteStockModo = 'quitar'; varianteStockCantidad = 1"
              :class="['flex-1 py-2 transition-colors', varianteStockModo === 'quitar' ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              − Quitar
            </button>
          </div>
          <div class="space-y-3">
            <!-- Info agregar -->
            <template v-if="varianteStockModo === 'agregar'">
              <div class="bg-gray-50 rounded-lg px-3 py-2 text-xs space-y-0.5">
                <div class="flex justify-between text-gray-600">
                  <span>Stock base del producto</span>
                  <span class="font-semibold">{{ varianteStockItem?.item?.cantidad_disponible ?? 0 }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                  <span>Sin asignar a variantes</span>
                  <span class="font-semibold" :class="varianteStockSinAsignar > 0 ? 'text-green-700' : 'text-red-600'">
                    {{ varianteStockSinAsignar }}
                  </span>
                </div>
              </div>
              <p v-if="varianteStockSinAsignar === 0" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">
                No hay unidades sin asignar. Agrega más stock base primero en "Gestionar".
              </p>
            </template>
            <!-- Info quitar -->
            <div v-else class="bg-gray-50 rounded-lg px-3 py-2 text-xs space-y-0.5">
              <div class="flex justify-between text-gray-600">
                <span>Stock de esta variante</span>
                <span class="font-semibold">{{ varianteStockItem?.variante?.stock_disponible ?? 0 }}</span>
              </div>
              <div class="flex justify-between text-gray-600">
                <span>Disponible (sin reservar)</span>
                <span class="font-semibold" :class="(varianteStockItem?.variante?.stock_libre ?? 0) > 0 ? 'text-green-700' : 'text-red-600'">
                  {{ varianteStockItem?.variante?.stock_libre ?? 0 }}
                </span>
              </div>
            </div>

            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">
                Cantidad
                <span v-if="varianteStockModo === 'agregar'" class="text-gray-400 font-normal">(máx {{ varianteStockSinAsignar }})</span>
                <span v-else class="text-gray-400 font-normal">(máx {{ varianteStockItem?.variante?.stock_libre ?? 0 }})</span>
              </label>
              <input v-numero="'entero'" v-model.number="varianteStockCantidad" type="number" min="1"
                :max="varianteStockModo === 'agregar' ? varianteStockSinAsignar : (varianteStockItem?.variante?.stock_libre ?? 0)"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
              <input v-model="varianteStockMotivo"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                :placeholder="varianteStockModo === 'agregar' ? 'Entrada de bodega...' : 'Ajuste de inventario...'" />
            </div>
            <p v-if="varianteStockError" class="text-xs text-red-600">{{ varianteStockError }}</p>
            <button @click="guardarStockVariante"
              :disabled="varianteStockLoading || (varianteStockModo === 'agregar' ? varianteStockSinAsignar === 0 : (varianteStockItem?.variante?.stock_libre ?? 0) === 0)"
              :class="['w-full text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50', varianteStockModo === 'agregar' ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700']">
              {{ varianteStockLoading ? 'Guardando...' : varianteStockModo === 'agregar' ? 'Agregar stock' : 'Quitar stock' }}
            </button>

            <!-- Eliminar variante (solo variantes base, no combinaciones) -->
            <button
              v-if="auth.isSupervisor && !varianteStockItem?.variante?._config_id"
              @click="abrirEliminarVariante"
              class="w-full text-xs text-red-500 font-medium hover:text-red-700 pt-1"
            >
              Eliminar esta variante
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Confirmar eliminación de variante (con advertencia de uso) -->
    <Transition name="fade">
      <div v-if="mostrarEliminarVariante" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center" @click.self="mostrarEliminarVariante = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4 max-h-[88vh] overflow-y-auto">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">Eliminar variante</h3>
            <button @click="mostrarEliminarVariante = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <p class="text-sm text-gray-600 -mt-1">
            {{ [varianteStockItem?.variante?.marca, varianteStockItem?.variante?.marca_tela, varianteStockItem?.variante?.nombre_color, varianteStockItem?.variante?.medida].filter(Boolean).join(' · ') }}
          </p>

          <div v-if="eliminarVarianteCargando" class="text-xs text-gray-400 py-4 text-center">Revisando dónde se usa...</div>

          <template v-else-if="eliminarVarianteUso">
            <!-- Advertencia de uso -->
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 space-y-2 text-xs">
              <p class="font-semibold text-amber-800 flex items-center gap-1">⚠︎ Esta variante está en uso:</p>
              <div class="flex justify-between text-amber-900">
                <span>Stock total</span>
                <span class="font-bold">{{ eliminarVarianteUso.stock_total }} unidad(es)</span>
              </div>
              <div v-if="eliminarVarianteUso.stock?.length" class="pl-2 space-y-0.5 text-amber-700">
                <div v-for="(s, si) in eliminarVarianteUso.stock" :key="si" class="flex justify-between">
                  <span>{{ s.tienda }}</span><span>{{ s.cantidad }}</span>
                </div>
              </div>
              <div class="flex justify-between text-amber-900">
                <span>Combinaciones (tela × variante)</span>
                <span class="font-bold">{{ eliminarVarianteUso.combos }}</span>
              </div>
              <div class="flex justify-between text-amber-900">
                <span>Órdenes que la usan</span>
                <span class="font-bold">{{ eliminarVarianteUso.ordenes_count }}</span>
              </div>
              <div v-if="eliminarVarianteUso.ordenes?.length" class="pl-2 flex flex-wrap gap-1 pt-0.5">
                <span v-for="o in eliminarVarianteUso.ordenes" :key="o.id"
                  class="bg-white border border-amber-300 text-amber-800 px-1.5 py-0.5 rounded-full">
                  {{ o.serie ? `${o.serie}-${o.serie_numero}` : `#${o.numero_orden ?? o.id}` }}
                </span>
              </div>
            </div>

            <fieldset class="space-y-2 min-w-0">
              <legend class="text-sm font-semibold text-gray-700 mb-1.5">¿Qué pasa con lo que tiene?</legend>
              <div :class="['rounded-xl border-2 transition-colors', eliminarVarianteModo === 'reemplazar' ? 'border-blue-500 bg-blue-50' : 'border-gray-200', eliminarVarianteUso.otras?.length ? '' : 'opacity-50']">
                <label :class="['flex gap-3 px-3 py-2.5', eliminarVarianteUso.otras?.length ? 'cursor-pointer' : '']">
                  <input v-model="eliminarVarianteModo" type="radio" value="reemplazar" :disabled="!eliminarVarianteUso.otras?.length" class="mt-0.5 accent-blue-600" />
                  <span class="flex-1 min-w-0">
                    <span class="block text-sm font-medium text-gray-800">Reemplazarla por otra variante</span>
                    <span class="block text-xs text-gray-500">
                      <template v-if="eliminarVarianteUso.otras?.length">Su stock (y lo apartado) se suma a la otra en cada tienda, y las órdenes sin entregar, surtidos, traslados y promociones pasan a la otra. Lo ya entregado no cambia.</template>
                      <template v-else>Este producto no tiene otra variante. Créala primero si la quieres usar.</template>
                    </span>
                  </span>
                </label>
                <div v-if="eliminarVarianteModo === 'reemplazar' && eliminarVarianteUso.otras?.length" class="px-3 pb-3">
                  <ListaEscoger v-model="eliminarVarianteReemplazo" :opciones="opcionesReemplazoVariante"
                    placeholder="Buscar tela, color o medida…" etiqueta="Variante que la reemplaza" />
                </div>
              </div>
              <label :class="['flex gap-3 rounded-xl border-2 px-3 py-2.5 cursor-pointer transition-colors', eliminarVarianteModo === 'dejar' ? 'border-blue-500 bg-blue-50' : 'border-gray-200']">
                <input v-model="eliminarVarianteModo" type="radio" value="dejar" class="mt-0.5 accent-blue-600" />
                <span>
                  <span class="block text-sm font-medium text-gray-800">Solo eliminarla</span>
                  <span class="block text-xs text-gray-500">Se oculta del inventario y del selector de órdenes, pero se conserva para el historial. Su stock deja de verse. Se recupera creándola otra vez con la misma tela y color.</span>
                </span>
              </label>
            </fieldset>

            <label class="flex items-start gap-2.5 text-sm text-gray-700 cursor-pointer select-none">
              <input v-model="eliminarVarianteSeguro" type="checkbox" class="mt-0.5 accent-red-600" />
              <span>Sí, estoy seguro de eliminar esta variante.</span>
            </label>

            <div class="flex gap-2">
              <button @click="mostrarEliminarVariante = false"
                class="flex-1 rounded-lg border border-gray-300 py-2.5 text-sm font-semibold text-gray-600 hover:bg-gray-50">
                Cancelar
              </button>
              <button @click="confirmarEliminarVariante" :disabled="!puedeEliminarVariante"
                class="flex-1 rounded-lg bg-red-600 text-white py-2.5 text-sm font-semibold hover:bg-red-700 disabled:opacity-50">
                {{ eliminarVarianteLoading ? 'Eliminando...' : (eliminarVarianteDestino ? 'Reemplazar y eliminar' : 'Eliminar') }}
              </button>
            </div>
          </template>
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
              <h3 class="text-base font-bold text-gray-800">{{ combModalModo === 'agregar' ? 'Asignar' : 'Quitar' }} stock de tela</h3>
              <p class="text-xs text-indigo-600 mt-0.5">
                {{ combModalConfigId ? 'Tela dentro de una medida' : 'Tela del producto, sin medida' }}
              </p>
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
            <!-- Seleccionar tipo de tela (catálogo completo) -->
            <div>
              <p class="text-sm font-semibold text-gray-700 mb-2">Tela / Color</p>
              <div class="space-y-1.5 max-h-52 overflow-y-auto pr-1">
                <p v-if="!combModalCatalogoTelas.length" class="text-xs text-gray-400 italic px-2 py-1">Cargando telas...</p>
                <button
                  v-for="ct in combModalCatalogoTelas"
                  :key="ct.id"
                  @click="seleccionarCatalogoTela(ct)"
                  :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors',
                    combModalSelectedTelaId === ct.id
                      ? 'border-indigo-500 bg-indigo-50 text-indigo-700 font-medium'
                      : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
                >
                  <span class="font-medium">{{ ct.tipo }}</span>
                  <span class="text-gray-500"> · {{ ct.color }}</span>
                  <span class="text-xs ml-1 opacity-60">{{ ct.marca }}</span>
                  <span :class="['text-xs ml-2 font-bold', ct.metros_libres > 0 ? 'text-green-700' : 'text-red-500']">
                    {{ ct.metros_libres }}m
                  </span>
                </button>
              </div>
            </div>

            <!-- Seleccionar variante personalizada -->
            <div>
              <p class="text-sm font-semibold text-gray-700 mb-2">¿A qué variante va?</p>

              <!-- Que el producto tenga medidas no obliga a que toda su tela sea
                   de alguna: el sofá puede entrar con la tela del producto de
                   siempre, como se creó al principio. -->
              <button
                @click="combModalConfigId = null; combModalCant = 1"
                :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors mb-3',
                  !combModalConfigId
                    ? 'border-green-500 bg-green-50 text-green-800 font-medium'
                    : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
              >
                Ninguna — va al producto tal cual
                <span class="block text-xs font-normal opacity-70 mt-0.5">
                  Para la tela que no pertenece a ninguna medida
                </span>
              </button>

              <template v-for="grupo in (vcConfigsCard[combModalProdId] ?? [])" :key="grupo.tipo_variante_id">
                <p class="text-xs font-bold text-gray-400 uppercase tracking-wide mb-1">{{ grupo.tipo.nombre }}</p>
                <div class="space-y-1.5 mb-3">
                  <button
                    v-for="opt in grupo.items"
                    :key="opt.id"
                    @click="combModalConfigId = opt.id; combModalCant = 1"
                    :class="['w-full text-left px-3 py-2 rounded-lg border text-sm transition-colors',
                      combModalConfigId === opt.id
                        ? 'border-indigo-500 bg-indigo-50 text-indigo-700 font-medium'
                        : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
                  >
                    {{ opt.opcion_nombre }}
                    <span class="text-xs text-gray-400 ml-2">{{ opt.stock_disponible ?? 0 }} asignadas</span>
                  </button>
                </div>
              </template>
            </div>

            <!-- Info de capacidad -->
            <template v-if="combModalSelectedTelaId">
              <div v-if="combModalModo === 'agregar'" class="bg-indigo-50 rounded-lg px-3 py-2 text-xs text-indigo-700">
                {{ combModalConfigId ? 'Disponible para asignar en esta opción' : 'Del producto, sin repartir todavía' }}:
                <strong>{{ combModalMaxCant }}</strong>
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
            <button
              @click="guardarCombinacion"
              :disabled="combModalLoad || !combModalSelectedTelaId || (combModalModo === 'agregar' ? combModalMaxCant === 0 : combModalQuitarMax === 0)"
              :class="['w-full text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50', combModalModo === 'agregar' ? 'bg-indigo-600 hover:bg-indigo-700' : 'bg-red-600 hover:bg-red-700']"
            >
              {{ combModalLoad ? 'Guardando...' : combModalModo === 'agregar' ? 'Asignar' : 'Quitar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Stock de variante personalizada -->
    <Transition name="fade">
      <div v-if="vcStockModal" class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center" @click.self="vcStockModal = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-gray-800">{{ vcStockModo === 'agregar' ? 'Agregar' : 'Quitar' }} stock · variante</h3>
              <p class="text-xs text-gray-500 mt-0.5">
                {{ vcStockItem?.grupo?.tipo?.nombre }} — {{ vcStockItem?.config?.opcion_nombre }}
              </p>
            </div>
            <button @click="vcStockModal = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>
          <!-- Toggle agregar / quitar -->
          <div class="flex rounded-lg border border-gray-200 overflow-hidden text-sm font-medium">
            <button @click="vcStockModo = 'agregar'; vcStockCant = 1"
              :class="['flex-1 py-2 transition-colors', vcStockModo === 'agregar' ? 'bg-green-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              + Agregar
            </button>
            <button @click="vcStockModo = 'quitar'; vcStockCant = 1"
              :class="['flex-1 py-2 transition-colors', vcStockModo === 'quitar' ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
              − Quitar
            </button>
          </div>
          <div class="space-y-3">
            <!-- Info agregar -->
            <template v-if="vcStockModo === 'agregar'">
              <div class="bg-gray-50 rounded-lg px-3 py-2 text-xs space-y-0.5">
                <div class="flex justify-between text-gray-600">
                  <span>Stock base del producto</span>
                  <span class="font-semibold">{{ itemGestionar?.cantidad_disponible ?? 0 }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                  <span>Sin asignar ({{ vcStockItem?.grupo?.tipo?.nombre }})</span>
                  <span class="font-semibold" :class="vcStockSinAsignar > 0 ? 'text-green-700' : 'text-red-600'">
                    {{ vcStockSinAsignar }}
                  </span>
                </div>
                <div class="flex justify-between text-gray-600">
                  <span>Ya asignadas a esta opción</span>
                  <span class="font-semibold">{{ vcStockItem?.config?.stock_disponible ?? 0 }}</span>
                </div>
              </div>
              <p v-if="vcStockSinAsignar === 0" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">
                No hay unidades sin asignar. Agrega más stock base primero en "Gestionar".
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
                {{ piezasPorJuego(vcStockBaseItem?.producto) ? 'Piezas' : 'Cantidad' }}
                <span v-if="piezasPorJuego(vcStockBaseItem?.producto)" class="text-gray-400 font-normal">
                  (juego de {{ vcStockItem?.config?.piezas_por_juego || piezasPorJuego(vcStockBaseItem?.producto) }})
                </span>
                <span v-if="vcStockModo === 'agregar'" class="text-gray-400 font-normal">(máx {{ vcStockSinAsignar }})</span>
                <span v-else class="text-gray-400 font-normal">(máx {{ vcStockItem?.config?.stock_disponible ?? 0 }})</span>
              </label>
              <input v-numero="'entero'" v-model.number="vcStockCant" type="number" min="1"
                :max="vcStockModo === 'agregar' ? vcStockSinAsignar : (vcStockItem?.config?.stock_disponible ?? 0)"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">Motivo (opcional)</label>
              <input v-model="vcStockMotivo"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                :placeholder="vcStockModo === 'agregar' ? 'Entrada de bodega...' : 'Ajuste de inventario...'" />
            </div>
            <p v-if="vcStockError" class="text-xs text-red-600">{{ vcStockError }}</p>
            <button @click="guardarStockVarConfig"
              :disabled="vcStockLoad || (vcStockModo === 'agregar' ? vcStockSinAsignar === 0 : (vcStockItem?.config?.stock_disponible ?? 0) === 0)"
              :class="['w-full text-white rounded-lg py-2.5 text-sm font-semibold disabled:opacity-50', vcStockModo === 'agregar' ? 'bg-green-600 hover:bg-green-700' : 'bg-red-600 hover:bg-red-700']">
              {{ vcStockLoad ? 'Guardando...' : vcStockModo === 'agregar' ? 'Agregar stock' : 'Quitar stock' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Modal: Nueva variante (supervisor) -->
    <Transition name="fade">
      <div v-if="mostrarNuevaVariante" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="mostrarNuevaVariante = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-base font-bold text-gray-800">{{ varianteTipoTalla ? 'Nueva talla' : 'Nueva variante de tela' }}</h3>
            <button @click="mostrarNuevaVariante = false" class="text-gray-400 text-2xl leading-none">&times;</button>
          </div>

          <div class="space-y-3">
            <!-- Formulario talla -->
            <template v-if="varianteTipoTalla">
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Medida <span class="text-red-500">*</span></label>
                <input
                  v-model="formVarianteTalla.medida"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Ej: 1.60x1.90, Queen, King..."
                />
              </div>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Precio (opcional)</label>
                <InputPesos
                  v-model="formVarianteTalla.precio_variante"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  placeholder="Precio en pesos..."
                />
              </div>
            </template>

            <!-- Formulario tela (sin opción manual) -->
            <template v-else>
              <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Marca fabricante <span class="text-red-500">*</span></label>
                <select
                  v-model="formVariante.marca"
                  @change="formVariante.marca_tela = ''; formVariante.nombre_color = ''"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option value="">Seleccionar...</option>
                  <option v-for="m in marcasOrdenadas" :key="m" :value="m">{{ m }}</option>
                </select>
              </div>

              <div v-if="formVariante.marca">
                <label class="block text-sm font-medium text-gray-700 mb-1">Tipo de tela <span class="text-red-500">*</span></label>
                <select
                  v-model="formVariante.marca_tela"
                  @change="formVariante.nombre_color = ''"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option value="">Seleccionar...</option>
                  <option v-for="t in tiposTelaOpciones" :key="t" :value="t">{{ t }}</option>
                </select>
              </div>

              <div v-if="formVariante.marca && formVariante.marca_tela">
                <label class="block text-sm font-medium text-gray-700 mb-1">Color <span class="text-red-500">*</span></label>
                <select
                  v-model="formVariante.nombre_color"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option value="">Seleccionar...</option>
                  <option v-for="c in coloresOpciones" :key="c" :value="c">{{ c }}</option>
                </select>
              </div>

              <div v-if="marcaFinal && telaFinal && colorFinal" class="bg-blue-50 rounded-lg px-3 py-2 text-xs text-blue-700 font-medium flex items-center gap-2">
                <img
                  v-if="fotoDeTela(marcaFinal, telaFinal, colorFinal)"
                  :src="fotoDeTela(marcaFinal, telaFinal, colorFinal)"
                  class="w-9 h-9 rounded-lg object-cover border border-blue-200"
                />
                <span>Variante: {{ marcaFinal }} · {{ telaFinal }} · {{ colorFinal }}</span>
              </div>
            </template>

            <p v-if="varianteCreandoError" class="text-xs text-red-600">{{ varianteCreandoError }}</p>
            <button @click="guardarNuevaVariante" :disabled="varianteCreandoLoad"
              class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
              {{ varianteCreandoLoad ? 'Guardando...' : varianteTipoTalla ? 'Crear talla' : 'Crear variante' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
.slide-enter-active, .slide-leave-active { transition: all 0.18s ease; }
.slide-enter-from, .slide-leave-to       { opacity: 0; transform: translateY(-6px); }
</style>
