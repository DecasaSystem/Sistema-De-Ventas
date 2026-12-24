<script setup>
import { coincide } from '@/utils/nombresBuscador'
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
import IconoS from '@/components/common/IconoS.vue'
import BotonAtras from '@/components/common/BotonAtras.vue'
import { fechaHoraBogota } from '@/utils/fechas'
import { ref, computed, watch, onMounted, markRaw } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import {
  MagnifyingGlassIcon,
  PlusIcon,
  XMarkIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
  CheckIcon,
  ArchiveBoxArrowDownIcon,
  ChevronDownIcon,
  ChevronUpIcon,
  DocumentArrowDownIcon,
} from '@heroicons/vue/24/outline'
import {
  crearSurtido,
  getSurtidos,
  getSurtido,
  cancelarSurtido,
  descargarPdfSurtido,
  getVendedoresTienda,
  getRecomendaciones,
} from '@/api/surtidos'
import { getStockTienda, crearTraslado, getTraslados } from '@/api/traslados'
import { getTiendasConCerradas } from '@/api/ordenes'
import { getReservaInfo, getReservaStockLote } from '@/api/reserva'
import { getVariantes } from '@/api/inventario'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import ComboInput from '@/components/common/ComboInput.vue'
import EscogerTela from '@/components/common/EscogerTela.vue'
import { useTelaFotos } from '@/composables/useTelaFotos'
import { asegurarCatalogoDB } from '@/data/telasCatalogo'
import { pesos } from '@/utils/pesos'
// Las telas de la base se piden al entrar (las usa el selector de tela).
asegurarCatalogoDB()

const toast = useToast()
const auth  = useAuthStore()
const route = useRoute()

// Fotos de tela (cargadas una sola vez, cacheadas y optimizadas)
const { cargarFotosTela } = useTelaFotos()
cargarFotosTela()

function thumbUrl(url, size = 80) {
  if (!url || !url.includes('cloudinary.com')) return url
  return url.replace('/upload/', `/upload/w_${size},h_${size},c_fill,q_auto,f_auto/`)
}

// ── Recomendaciones ───────────────────────────────────────────────────────────
const recomendaciones    = ref([])
const cargandoRecom      = ref(false)
const recomAbiertas      = ref({})    // { tienda_id: bool }
const recomPaginas       = ref({})    // { tienda_id: pageNumber }
const recomCargandoPag   = ref({})    // { tienda_id: bool }
const recomVisible       = ref(false)
const PER_PAGE           = 10

// Productos sin stock y sin rotación: no se listan porque son catálogo que esa
// tienda no maneja, pero se informa cuántos son.
const sinRotacion  = ref(0)
const ventanaDias  = ref(90)
const horizonteDias = ref(30)

async function cargarRecomendaciones() {
  cargandoRecom.value = true
  try {
    const { data } = await getRecomendaciones({ per_page: PER_PAGE, page: 1 })
    const tiendas = data.tiendas ?? []
    recomendaciones.value = tiendas.map(t => markRaw(t))
    sinRotacion.value   = data.sin_rotacion ?? 0
    ventanaDias.value   = data.ventana_dias ?? 90
    horizonteDias.value = data.horizonte_dias ?? 30
    tiendas.forEach(t => {
      recomPaginas.value[t.tienda_id] = 1
    })
  } catch {} finally {
    cargandoRecom.value = false
  }
}

async function cambiarPaginaRecom(tiendaId, nuevaPag) {
  recomCargandoPag.value[tiendaId] = true
  try {
    const { data } = await getRecomendaciones({ per_page: PER_PAGE, page: nuevaPag })
    const tienda = (data.tiendas ?? []).find(t => t.tienda_id === tiendaId)
    if (tienda) {
      const idx = recomendaciones.value.findIndex(t => t.tienda_id === tiendaId)
      if (idx !== -1) recomendaciones.value[idx] = markRaw(tienda)
      recomPaginas.value[tiendaId] = nuevaPag
    }
  } catch {} finally {
    recomCargandoPag.value[tiendaId] = false
  }
}

const MOTIVO_INFO = {
  perdiendo_venta: { texto: 'Perdiendo venta', cls: 'bg-red-100 text-red-700' },
  por_agotarse:    { texto: 'Por agotarse',    cls: 'bg-amber-100 text-amber-700' },
  bajo_minimo:     { texto: 'Bajo el mínimo',  cls: 'bg-gray-100 text-gray-600' },
}

function motivoInfo(m) {
  return MOTIVO_INFO[m] ?? { texto: m, cls: 'bg-gray-100 text-gray-600' }
}

/**
 * Cuánto llevar de una recomendación: lo que falta, sin pasar de lo que hay en la Reserva
 * (2026-12-22, reabastecimiento; antes entraba de a 1 y había que subirlo a mano).
 */
function cantidadRecom(prod) {
  const falta = Math.max(1, Number(prod.faltante) || 1)
  return prod.en_reserva > 0 ? Math.min(falta, prod.en_reserva) : falta
}

function agregarDesdeRecom(prod, cantidad = null) {
  const yaEsta = productosAgr.value.some(p => p.producto.id === prod.producto_id)
  if (!yaEsta) {
    if (prod.en_reserva != null) fabricaStockMap.value[prod.producto_id] = prod.en_reserva
    productosAgr.value.push({
      producto: {
        id:        prod.producto_id,
        nombre:    prod.producto_nombre,
        categoria: prod.categoria,
        foto_url:  prod.foto_url,
      },
      cantidad: cantidad ?? cantidadRecom(prod),
      especificaciones: { marca: '', tela: '', color: '', medidas: '', acabado: '', medida: '' },
    })
  }
}

/**
 * "Pasar al surtido": todo lo que esa tienda necesita y hay en la Reserva, desde la fábrica y con
 * la tienda ya escogida. Queda en el paso 1 para revisarlo: no se manda nada solo.
 */
function pasarTiendaAlSurtido(tienda) {
  if (!desdeFabrica.value) {
    desdeFabrica.value = true
    productosAgr.value = []
    resultados.value = []
    busquedaProd.value = ''
    fabricaStockMap.value = {}
  }
  for (const p of tienda.para_surtir ?? []) agregarDesdeRecom(p, p.cantidad)
  tiendasSelec.value = [tienda.tienda_id]
  mismasCantidades.value = true
  tabActivo.value = 'nuevo'
  paso.value = 1
  recomVisible.value = false
  const n = tienda.para_surtir.length
  toast.success(`${n} ${n === 1 ? 'producto' : 'productos'} para ${tienda.tienda_nombre}: revisa las cantidades y sigue.`)
}

// ── Telas — solo para productos tapizados ────────────────────────────────────
function necesitaTela(prod) {
  return !!prod?.es_tapizado
}

function necesitaTalla(prod) {
  return !!prod?.tiene_tallas
}

const variantesTallaMap = ref({})  // { producto_id: variante[] }

async function cargarTallas(prodId) {
  if (variantesTallaMap.value[prodId]) return
  try {
    const { data } = await getVariantes(prodId)
    variantesTallaMap.value[prodId] = data.filter(v => v.medida)
  } catch {}
}

function tallaSeleccionadaPrecio(item) {
  const pid = item.producto.id
  const medida = item.especificaciones.medida
  if (!medida || !variantesTallaMap.value[pid]) return null
  const v = variantesTallaMap.value[pid].find(x => x.medida === medida)
  return v?.precio_variante ? Number(v.precio_variante) : null
}

// ── Tabs ─────────────────────────────────────────────────────────────────────
// El botón "Traslado" del Home llega con ?tab=traslado para abrir directo
// ahí, en vez de aterrizar siempre en "Nuevo surtido" y obligar a buscarla.
// Surtir (de la fábrica) y Traslado (entre tiendas) son permisos aparte
// desde la fase 7: cada uno ve sus pestañas, tenga el rol que tenga.
// Un enlace con ?tab= de algo que no tiene (ej. ?tab=nuevo sin Surtir) cae en lo suyo.
const tabsDeSurtir = ['nuevo', 'historial']
const tabPedida = route.query.tab
const tabActivo = ref(
  tabPedida && (tabsDeSurtir.includes(tabPedida) ? auth.puedeSurtir : auth.puedeTrasladar)
    ? tabPedida
    : (auth.puedeSurtir ? 'nuevo' : 'traslado'),
)

// ── Wizard paso ──────────────────────────────────────────────────────────────
const paso = ref(1)

// ── Desde fábrica ─────────────────────────────────────────────────────────────
const desdeFabrica   = ref(false)
const fabricaId      = ref(null)
const fabricaStockMap = ref({})   // { producto_id: stock_libre }
const fabricaNombre  = ref('Bodega Fábrica')

onMounted(async () => {
  try {
    const { data } = await getReservaInfo()
    fabricaId.value     = data.id
    fabricaNombre.value = data.nombre || fabricaNombre.value
  } catch {}
})

// ── Paso 1 — Productos ────────────────────────────────────────────────────────
const busquedaProd  = ref('')
const resultados    = ref([])   // máx 10 resultados del servidor
const buscandoProd  = ref(false)
const productosAgr  = ref([])   // [{producto, cantidad, especificaciones}]
const especAbiertos = ref({})   // { index: bool }
let _busqTimer      = null

watch(busquedaProd, (val) => {
  clearTimeout(_busqTimer)
  const term = val.trim()
  if (term.length < 2) { resultados.value = []; return }
  _busqTimer = setTimeout(() => buscarProductos(term), 220)
})

async function buscarProductos(term) {
  buscandoProd.value = true
  try {
    const params = { search: term, limit: 10 }
    if (desdeFabrica.value && fabricaId.value) params.tienda_id = fabricaId.value
    const { data } = await api.get('/productos', { params })
    if (busquedaProd.value.trim() !== term) return  // respuesta tardía, ignorar
    const yaAgregados = new Set(productosAgr.value.map(p => p.producto.id))
    let lista = (Array.isArray(data) ? data : (data.data ?? []))
      .filter(p => !yaAgregados.has(p.id))
      .map(p => markRaw(p))

    if (desdeFabrica.value) {
      lista = lista.filter(p => (p.stock_disponible ?? 0) - (p.stock_reservado ?? 0) > 0)
      lista.forEach(p => { fabricaStockMap.value[p.id] = (p.stock_disponible ?? 0) - (p.stock_reservado ?? 0) })
    } else if (fabricaId.value && lista.length) {
      const ids = lista.map(p => p.id)
      const { data: stocks } = await getReservaStockLote(ids)
      fabricaStockMap.value = stocks
    }

    resultados.value = lista
  } catch {
    resultados.value = []
  } finally {
    buscandoProd.value = false
  }
}

// ── Picker variantes fábrica (tapizado) ──────────────────────────────────────
const mostrarVariantesFabrica  = ref(false)
const prodParaVariantes        = ref(null)
const variantesFabrica         = ref([])      // variantes con stock en fábrica
const cargandoVariantesFab     = ref(false)
const selecVariantesFab        = ref({})      // { variante_id: cantidad }

// ── Picker variantes personalizadas fábrica ───────────────────────────────────
const mostrarVCPicker   = ref(false)
const vcPickerProd      = ref(null)
const vcPickerGrupos    = ref([])   // [{ tipo_variante_id, tipo, items:[{id, opcion_nombre, stock_disponible}] }]
const vcPickerCargando  = ref(false)
const vcPickerSelec     = ref({})   // { config_id: cantidad }

// ── "Sin escoger variante" ───────────────────────────────────────────────────
// Escoger la variante al surtir desde la fábrica es opcional (usuario,
// 2026-12-04): en Inventario un producto no tiene que tener variante marcada,
// así que tampoco para mandarlo. Antes el selector solo dejaba agregar
// variantes, y si ninguna tenía stock quedaba "No hay variantes con stock" sin
// salida aunque la Reserva sí tuviera el producto. Esta fila agrega el
// producto sin variante; null = no está marcada.
const sinVarianteCant = ref(null)

/** Lo libre del producto en la fábrica (todo, marcado o no). */
function libreEnFabrica(prod) {
  const n = fabricaStockMap.value[prod?.id]
  return n == null ? null : Math.max(0, Number(n) || 0)
}

function toggleSinVariante(prod) {
  sinVarianteCant.value = sinVarianteCant.value === null ? 1 : null
  const max = libreEnFabrica(prod)
  if (sinVarianteCant.value !== null && max === 0) sinVarianteCant.value = null
}

function ajustarSinVariante(prod, delta) {
  const max = libreEnFabrica(prod) ?? Infinity
  sinVarianteCant.value = Math.min(max, Math.max(1, (Number(sinVarianteCant.value) || 1) + delta))
}

/** Agrega el producto tal cual, sin variante (o le suma a la fila que ya estaba). */
function agregarSinVariante(prod, cantidad = 1) {
  const cant = Math.max(1, Number(cantidad) || 1)
  const ya = productosAgr.value.find(p => p.producto.id === prod.id && !p._variante_id && !p._config_id)
  if (ya) { ya.cantidad += cant; return }
  productosAgr.value.push({ producto: prod, cantidad: cant, especificaciones: { marca: '', tela: '', color: '', medidas: '', acabado: '', medida: '' } })
}

async function agregarProducto(prod) {
  resultados.value = []
  busquedaProd.value = ''
  sinVarianteCant.value = null
  if (desdeFabrica.value && (prod.es_tapizado || prod.tiene_tallas)) {
    prodParaVariantes.value    = prod
    selecVariantesFab.value    = {}
    cargandoVariantesFab.value = true
    mostrarVariantesFabrica.value = true
    try {
      const { data } = await getVariantes(prod.id, fabricaId.value)
      variantesFabrica.value = data.filter(v => v.stock_libre > 0)
    } catch {
      variantesFabrica.value = []
    } finally {
      cargandoVariantesFab.value = false
    }
    // Sin ninguna variante con stock no hay nada que escoger: se agrega
    // directo, como un producto sin variantes (lo mismo que ya pasaba con
    // las variantes personalizadas, más abajo).
    if (variantesFabrica.value.length === 0) {
      mostrarVariantesFabrica.value = false
      if (productosAgr.value.some(p => p.producto.id === prod.id && !p._variante_id && !p._config_id)) return
      agregarSinVariante(prod)
    }
    return
  }

  if (desdeFabrica.value && fabricaId.value) {
    // Se consulta ANTES de abrir el modal, no después. Antes se abría siempre
    // — con spinner y todo — y si el producto no tenía ninguna variante
    // configurada (o la tenía pero sin stock, como pasa con productos que
    // llevan un tipo de variante viejo/sin uso mientras su stock real vive en
    // el inventario base), el modal mostraba "No hay variantes con stock
    // disponible" y parecía un callejón sin salida: el producto SÍ se
    // terminaba agregando por detrás, pero para quien lo usa se veía como que
    // no dejaba seleccionarlo. Así, si no hay nada que elegir, ni se nota:
    // se agrega directo, igual que cualquier producto sin variante.
    let gruposConStock = []
    try {
      const { data } = await api.get(`/productos/${prod.id}/variante-configs`, {
        params: { tienda_id: fabricaId.value }
      })
      gruposConStock = data.filter(g => g.items.some(i => (i.stock_disponible ?? 0) > 0))
    } catch {
      gruposConStock = []
    }

    if (gruposConStock.length > 0) {
      vcPickerProd.value     = prod
      vcPickerSelec.value    = {}
      vcPickerGrupos.value   = gruposConStock
      vcPickerCargando.value = false
      mostrarVCPicker.value  = true
      return
    }
  }

  if (productosAgr.value.some(p => p.producto.id === prod.id && !p._variante_id && !p._config_id)) return
  agregarSinVariante(prod)
}

function confirmarVCPicker() {
  const prod = vcPickerProd.value
  if (sinVarianteCant.value !== null) agregarSinVariante(prod, sinVarianteCant.value)
  Object.entries(vcPickerSelec.value).forEach(([cidStr, cant]) => {
    const cid = parseInt(cidStr)
    let found = null, tipoNombre = ''
    for (const g of vcPickerGrupos.value) {
      const it = g.items.find(i => i.id === cid)
      if (it) { found = it; tipoNombre = g.tipo.nombre; break }
    }
    if (!found || cant <= 0) return
    const yaEsta = productosAgr.value.some(p => p.producto.id === prod.id && p._config_id === cid)
    if (!yaEsta) {
      productosAgr.value.push({
        producto: prod,
        _config_id: cid,
        _config_label: `${tipoNombre}: ${found.opcion_nombre}`,
        cantidad: Math.max(1, cant),
        especificaciones: { config_id: cid, variante: `${tipoNombre}: ${found.opcion_nombre}` },
      })
    }
  })
  mostrarVCPicker.value = false
}

function vKey(v) { return v._config_id !== undefined ? 'cfg' + v._config_id + 'v' + v.id : String(v.id) }

function toggleVarianteFab(v) {
  const k = vKey(v)
  if (selecVariantesFab.value[k] !== undefined) {
    const { [k]: _, ...rest } = selecVariantesFab.value
    selecVariantesFab.value = rest
  } else {
    selecVariantesFab.value = { ...selecVariantesFab.value, [k]: v.stock_libre }
  }
}

function seleccionarTodasVariantesFab() {
  const todas = {}
  variantesFabrica.value.forEach(v => { todas[vKey(v)] = v.stock_libre })
  selecVariantesFab.value = todas
}

function confirmarVariantesFab() {
  const prod = prodParaVariantes.value
  if (sinVarianteCant.value !== null) agregarSinVariante(prod, sinVarianteCant.value)
  Object.entries(selecVariantesFab.value).forEach(([k, cant]) => {
    const v = variantesFabrica.value.find(x => vKey(x) === k)
    if (!v) return
    const esTalla = !!v.medida
    const yaEsta = productosAgr.value.some(p =>
      p.producto.id === prod.id &&
      p._variante_id === v.id &&
      (p._combo_config_id ?? null) === (v._config_id ?? null)
    )
    if (!yaEsta) {
      productosAgr.value.push({
        producto: prod,
        _variante_id: v.id,
        _combo_config_id: v._config_id ?? null,
        _variante_label: esTalla
          ? v.medida
          : [v.marca, v.marca_tela, v.nombre_color, v._config_label].filter(Boolean).join(' · '),
        cantidad: Math.max(1, cant),
        especificaciones: esTalla
          ? { marca: '', tela: '', color: '', medidas: '', acabado: '', medida: v.medida }
          : { marca: v.marca ?? '', tela: v.marca_tela ?? '', color: v.nombre_color ?? '', medidas: '', acabado: '', medida: '' },
      })
    }
  })
  mostrarVariantesFabrica.value = false
}

function quitarProducto(idx) {
  productosAgr.value.splice(idx, 1)
}

function toggleEspec(idx) {
  especAbiertos.value[idx] = !especAbiertos.value[idx]
  if (especAbiertos.value[idx]) {
    const item = productosAgr.value[idx]
    if (item?.producto?.tiene_tallas) cargarTallas(item.producto.id)
  }
}

const paso1Valido    = computed(() => productosAgr.value.length > 0 && productosAgr.value.every(p => p.cantidad >= 1))
const productosAgrIds = computed(() => new Set(productosAgr.value.map(p =>
  p._variante_id && p._combo_config_id ? `${p.producto.id}-${p._variante_id}-cc${p._combo_config_id}` :
  p._config_id   ? `${p.producto.id}-vc-${p._config_id}` :
  p._variante_id ? `${p.producto.id}-${p._variante_id}` :
  p.producto.id
)))

// ── Paso 2 — Tiendas ──────────────────────────────────────────────────────────
const tiendas              = ref([])
// Cerradas con algo adentro: solo como origen de un traslado (supervisor), para
// sacar lo que quedó (Circunvalar cerró con 109 unidades que no se podían mover).
const tiendasCerradas      = ref([])
const tiendasSelec         = ref([])     // [tienda_id, ...]
const mismasCantidades     = ref(true)
const cantidadesPorTienda  = ref({})     // { tienda_id: [{producto_id, cantidad}] }

const todasSelec = computed(() =>
  tiendas.value.length > 0 && tiendasSelec.value.length === tiendas.value.length
)

function toggleTodas() {
  tiendasSelec.value = todasSelec.value ? [] : tiendas.value.map(t => t.id)
}

watch(mismasCantidades, (v) => {
  if (!v) inicializarCantidadesPorTienda()
})

watch(tiendasSelec, () => {
  if (!mismasCantidades.value) inicializarCantidadesPorTienda()
})

function inicializarCantidadesPorTienda() {
  tiendasSelec.value.forEach(tid => {
    if (!cantidadesPorTienda.value[tid]) {
      cantidadesPorTienda.value[tid] = productosAgr.value.map(p => ({
        producto_id:     p.producto.id,
        nombre:          p.producto.nombre,
        cantidad:        p.cantidad,
        _variante_id:    p._variante_id    ?? null,
        _combo_config_id: p._combo_config_id ?? null,
        especificaciones: p.especificaciones,
      }))
    }
  })
}

const paso2Valido = computed(() => tiendasSelec.value.length > 0)

// ── Paso 3 — Vendedores validadores ──────────────────────────────────────────
const vendedoresPorTienda  = ref({})    // { tienda_id: [usuarios] }
const validadoresPorTienda = ref({})    // { tienda_id: usuario_id }
const cargandoVendedores   = ref(false)

async function cargarVendedores() {
  cargandoVendedores.value = true
  try {
    await Promise.all(
      tiendasSelec.value.map(async (tid) => {
        if (!vendedoresPorTienda.value[tid]) {
          const { data } = await getVendedoresTienda(tid)
          vendedoresPorTienda.value[tid] = data
        }
      })
    )
  } finally {
    cargandoVendedores.value = false
  }
}

const paso3Valido = computed(() =>
  tiendasSelec.value.every(tid => validadoresPorTienda.value[tid])
)

function nombreTienda(id) {
  return tiendas.value.find(t => t.id === id)?.nombre ?? `Tienda #${id}`
}

/**
 * Lo que va al lado del nombre de quien puede recibir en la tienda `tid`.
 * Quien hoy cubre o apoya ahí sale con los de la tienda ("cubriendo aquí"), y
 * quien hoy está en otra tienda lo dice ("hoy en Norte"): ese no está para
 * recibir (usuario, 2026-12-22). `trabaja_aqui` y `tienda_hoy_nombre` los manda
 * el servidor; uno viejo no los trae y se ve como antes.
 */
function dondeEstaReceptor(v, tid) {
  if (v.rol === 'supervisor') return 'Supervisor'
  if (v.trabaja_aqui === undefined) {
    return Number(v.tienda_default_id) !== Number(tid) ? (v.tienda_default?.nombre ?? 'otra tienda') : ''
  }
  if (v.trabaja_aqui) return v.tienda_hoy_nombre ? 'cubriendo aquí' : ''
  return v.tienda_hoy_nombre ? `hoy en ${v.tienda_hoy_nombre}` : (v.tienda_default?.nombre ?? 'otra tienda')
}

// ── Paso 4 — Revisión ────────────────────────────────────────────────────────
const notasSurtido   = ref('')
const enviando       = ref(false)
const errEnvio       = ref('')
const programarActivo = ref(false)
const programadoPara  = ref('')

const minDatetime = computed(() => {
  const d = new Date(Date.now() + 5 * 60 * 1000)
  return fechaHoraBogota(d)
})

function itemsPorTienda(tid) {
  if (mismasCantidades.value) {
    return productosAgr.value.map(p => ({
      producto_id:    p.producto.id,
      nombre:         p.producto.nombre,
      cantidad:       p.cantidad,
      variante_id:    p._variante_id    ?? null,
      combo_config_id: p._combo_config_id ?? null,
      especificaciones: especificacionesLimpias(p.especificaciones),
    }))
  }
  return (cantidadesPorTienda.value[tid] ?? []).map(p => ({
    producto_id:    p.producto_id,
    nombre:         p.nombre,
    cantidad:       p.cantidad,
    variante_id:    p._variante_id    ?? null,
    combo_config_id: p._combo_config_id ?? null,
    especificaciones: especificacionesLimpias(p.especificaciones),
  }))
}

function especificacionesLimpias(esp) {
  const clean = Object.fromEntries(Object.entries(esp ?? {}).filter(([, v]) => {
    if (typeof v === 'number') return true
    return typeof v === 'string' && v.trim()
  }))
  return Object.keys(clean).length ? clean : null
}

async function enviarSurtido() {
  enviando.value = true
  errEnvio.value = ''
  try {
    const payload = {
      notas: notasSurtido.value || null,
      fuente_fabrica: desdeFabrica.value,
      programado_para: (programarActivo.value && programadoPara.value) ? programadoPara.value : null,
      tiendas: tiendasSelec.value.map(tid => ({
        tienda_id:               tid,
        vendedor_validador_id:   validadoresPorTienda.value[tid],
        items: itemsPorTienda(tid).map(({ producto_id, cantidad, variante_id, combo_config_id, especificaciones }) => ({
          producto_id,
          cantidad,
          variante_id:     variante_id    || undefined,
          combo_config_id: combo_config_id || undefined,
          especificaciones,
        })),
      })),
    }
    await crearSurtido(payload)
    if (programarActivo.value && programadoPara.value) {
      const fecha = new Date(programadoPara.value).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
      toast.success(`Surtido programado para el ${fecha}. Los vendedores serán notificados en ese momento.`)
    } else {
      toast.success('Surtido enviado correctamente. Los vendedores han sido notificados.')
    }
    resetWizard()
    tabActivo.value = 'historial'
    await cargarHistorial()
  } catch (e) {
    errEnvio.value = e.response?.data?.message ?? 'Error al enviar el surtido.'
  } finally {
    enviando.value = false
  }
}

function resetWizard() {
  paso.value               = 1
  productosAgr.value       = []
  tiendasSelec.value        = []
  mismasCantidades.value    = true
  cantidadesPorTienda.value = {}
  vendedoresPorTienda.value = {}
  validadoresPorTienda.value = {}
  notasSurtido.value        = ''
  errEnvio.value            = ''
  busquedaProd.value        = ''
  programarActivo.value     = false
  programadoPara.value      = ''
  desdeFabrica.value        = false
  fabricaStockMap.value     = {}
}

async function avanzar() {
  if (paso.value === 2 && !paso2Valido.value) return
  if (paso.value === 2) await cargarVendedores()
  if (paso.value < 4) paso.value++
}

function retroceder() {
  if (paso.value > 1) paso.value--
}

// ── Historial ─────────────────────────────────────────────────────────────────
const historial      = ref([])
const cargandoHist   = ref(false)
const detalleAbierto = ref({})
const detalleData    = ref({})

async function cargarHistorial() {
  cargandoHist.value = true
  try {
    const { data } = await getSurtidos()
    historial.value = (data.data ?? data).map(s => markRaw(s))
  } catch {} finally {
    cargandoHist.value = false
  }
}

// ── Cancelar un surtido ───────────────────────────────────────────────────────
// Lo que ninguna tienda ha respondido (usuario, 2026-12-04). Antes no había
// cómo: si el validador nunca contestaba, lo apartado en la fábrica quedaba
// apartado para siempre. Lo ya aceptado o rechazado se queda como está.
const cancelando       = ref(null)   // surtido que se está cancelando
const motivoCancelar   = ref('')
const enviandoCancelar = ref(false)
const errCancelar      = ref('')

function puedeCancelar(s) {
  return ['programado', 'enviado'].includes(s.estado) && (s.tiendas ?? []).some(t => t.estado === 'pendiente')
}

function abrirCancelar(s) {
  cancelando.value = s
  motivoCancelar.value = ''
  errCancelar.value = ''
}

async function confirmarCancelar() {
  if (motivoCancelar.value.trim().length < 3) { errCancelar.value = 'Escribe por qué se cancela.'; return }
  enviandoCancelar.value = true
  errCancelar.value = ''
  try {
    const id = cancelando.value.id
    const { data } = await cancelarSurtido(id, motivoCancelar.value.trim())
    detalleData.value[id] = data
    cancelando.value = null
    toast.success(`Surtido #${id} cancelado. Lo apartado volvió a quedar libre.`)
    await cargarHistorial()
  } catch (e) {
    errCancelar.value = e.response?.data?.message ?? 'No se pudo cancelar el surtido.'
  } finally {
    enviandoCancelar.value = false
  }
}

async function toggleDetalle(id) {
  detalleAbierto.value[id] = !detalleAbierto.value[id]
  if (detalleAbierto.value[id] && !detalleData.value[id]) {
    try {
      const { data } = await getSurtido(id)
      detalleData.value[id] = data
    } catch {}
  }
}

// ── Remisión en PDF ───────────────────────────────────────────────────────────
// La hoja que viaja con la mercancía: la arma el servidor y puede tardar unos
// segundos, así que el botón dice en qué va. Sin eso se toca dos y tres veces.
const generandoPdf = ref(null)

async function pdfSurtido(surtidoId, surtidoTiendaId = null) {
  const clave = surtidoTiendaId ? `${surtidoId}-${surtidoTiendaId}` : String(surtidoId)
  if (generandoPdf.value) return
  generandoPdf.value = clave
  try {
    const res  = await descargarPdfSurtido(surtidoId, surtidoTiendaId)
    const blob = new Blob([res.data], { type: 'application/pdf' })
    const url  = URL.createObjectURL(blob)
    const a    = document.createElement('a')
    a.href = url
    a.download = `surtido-${surtidoId}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  } catch {
    toast.error('No se pudo generar la remisión')
  } finally {
    generandoPdf.value = null
  }
}

function badgeEstado(estado) {
  const map = {
    programado:        'bg-purple-100 text-purple-700',
    enviado:           'bg-amber-100 text-amber-700',
    completado:        'bg-green-100 text-green-700',
    rechazado_parcial: 'bg-red-100 text-red-700',
    cancelado:         'bg-gray-100 text-gray-600',
  }
  return map[estado] ?? 'bg-gray-100 text-gray-600'
}

function labelEstado(estado) {
  return {
    programado:        'Programado',
    enviado:           'Enviado',
    completado:        'Completado',
    rechazado_parcial: 'Rechazado parcial',
    cancelado:         'Cancelado',
  }[estado] ?? estado
}

function badgeEstadoTraslado(estado) {
  const map = {
    pendiente:  'bg-amber-100 text-amber-700',
    programado: 'bg-purple-100 text-purple-700',
    completado: 'bg-green-100 text-green-700',
    rechazado:  'bg-red-100 text-red-700',
    fallido:    'bg-red-100 text-red-700',
  }
  return map[estado] ?? 'bg-gray-100 text-gray-600'
}

function labelEstadoTraslado(estado) {
  return { pendiente: 'Pendiente', programado: 'Programado', completado: 'Completado', rechazado: 'Rechazado', fallido: 'Fallido' }[estado] ?? estado
}

function badgeEstadoTienda(estado) {
  const map = { pendiente: 'bg-amber-100 text-amber-700', aceptado: 'bg-green-100 text-green-700', rechazado: 'bg-red-100 text-red-700', cancelado: 'bg-gray-100 text-gray-600' }
  return map[estado] ?? 'bg-gray-100 text-gray-600'
}

function fmtFecha(iso) {
  return iso ? new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''
}

// ── Traslados entre tiendas ───────────────────────────────────────────────────
const tPaso              = ref(1)
const tOrigenId          = ref('')
const tDestinoId         = ref('')
const tStockOrigen       = ref([])
const tCargandoStock     = ref(false)
const tBusqueda          = ref('')
const tItems             = ref([])
const tNotas             = ref('')
const tEnviando          = ref(false)
const tError             = ref('')
const tProgramarActivo   = ref(false)
const tProgramadoPara    = ref('')
const tValidadorId       = ref(null)
const tVendedoresDest    = ref([])
const tCargandoValidador = ref(false)

// Vendedor: número de pasos = 4 (incluye paso 3 de validador)
// Supervisor: 3 pasos
// "Vendedor" aquí es todo el que no es supervisor (igual que el servidor):
// con acceso_surtir también entra quien no tiene el rol vendedor, y a él el
// servidor le exige quién recibe. Antes la pantalla le saltaba ese paso y el
// traslado se caía con un 422.
const tEsVendedor = computed(() => !auth.isSupervisor)

// Las pestañas según los permisos: Surtir y/o Traslado (fase 7).
const pestanas = computed(() => [
  ...(auth.puedeSurtir ? [{ k: 'nuevo', label: 'Nuevo surtido' }] : []),
  ...(auth.puedeTrasladar ? [{ k: 'traslado', label: auth.puedeSurtir ? 'Traslado' : 'Nuevo traslado' }] : []),
  ...(auth.puedeSurtir ? [{ k: 'historial', label: 'Surtidos' }] : []),
  ...(auth.puedeTrasladar ? [{ k: 'historial-traslados', label: auth.isSupervisor ? 'Traslados' : 'Mis traslados' }] : []),
])

// historial traslados
const tHistorial      = ref([])
const tCargandoHist   = ref(false)
const tDetalleAbierto = ref({})

const tStockFiltrado = computed(() => {
  const yaAgregados = new Set(tItems.value.map(i => i.producto.producto_id))
  return tStockOrigen.value
    .filter(p => !yaAgregados.has(p.producto_id) &&
      coincide(tBusqueda.value, p.nombre, p.categoria))
    .slice(0, 30)
})

async function tSeleccionarOrigen(tiendaId) {
  tOrigenId.value  = tiendaId
  tDestinoId.value = ''
  tItems.value     = []
  tBusqueda.value  = ''
  if (!tiendaId) { tStockOrigen.value = []; return }
  tCargandoStock.value = true
  try {
    const { data } = await getStockTienda(tiendaId)
    tStockOrigen.value = data.map(p => markRaw(p))
  } catch {} finally {
    tCargandoStock.value = false
  }
}

// Cuando el vendedor elige destino → cargar vendedores de esa tienda para el validador
watch(tDestinoId, async (tid) => {
  if (!tEsVendedor.value || !tid) return
  tValidadorId.value    = null
  tVendedoresDest.value = []
  tCargandoValidador.value = true
  try {
    const { data } = await getVendedoresTienda(tid)
    // Quien manda no puede ser quien recibe (el servidor también lo frena).
    tVendedoresDest.value = data.filter(v => v.id !== auth.usuario?.id)
  } catch {} finally {
    tCargandoValidador.value = false
  }
})

/** De un ítem ya elegido: qué tela se manda, o null si no se especificó. */
function tTela(item) {
  return (item.producto.telas ?? []).find(t => t.variante_id === item.variante_id) ?? null
}

/**
 * Cuántas se pueden mandar de ese ítem: del producto, o de la tela si se
 * eligió una. Lo apartado nunca entra — esa unidad la espera un cliente donde
 * está, y el servidor rechaza el traslado si se intenta.
 */
function tMaximo(item) {
  return tTela(item)?.libre ?? item.producto.stock_libre
}

function tAgregarProducto(prod) {
  if (tItems.value.some(i => i.producto.producto_id === prod.producto_id)) return
  tItems.value.push({ producto: prod, cantidad: 1, variante_id: null })
  tBusqueda.value = ''
}

function tQuitarProducto(idx) {
  tItems.value.splice(idx, 1)
}

const tPaso1Valido = computed(() => tOrigenId.value && tItems.value.length > 0 && tItems.value.every(i => i.cantidad >= 1))
const tPaso2Valido = computed(() => tDestinoId.value && tDestinoId.value !== tOrigenId.value)

// Lo que se devuelve a la Bodega Fábrica queda en la Reserva y de ahí se
// vuelve a surtir. `/tiendas` no la trae, por eso se agrega aparte.
const tAReserva = computed(() => !!fabricaId.value && String(tDestinoId.value) === String(fabricaId.value))

function tNombreTienda(id) {
  if (fabricaId.value && String(id) === String(fabricaId.value)) return `${fabricaNombre.value} (Reserva)`
  return [...tiendas.value, ...tiendasCerradas.value].find(t => String(t.id) === String(id))?.nombre
}
const tOrigenCerrado = computed(() => tiendasCerradas.value.some(t => String(t.id) === String(tOrigenId.value)))
const tPaso3Valido = computed(() => !tEsVendedor.value || !!tValidadorId.value)

// Paso de confirmación: 3 para supervisor, 4 para vendedor
const tPasoConfirm = computed(() => tEsVendedor.value ? 4 : 3)

async function tEnviar() {
  tEnviando.value = true
  tError.value    = ''
  try {
    await crearTraslado({
      tienda_origen_id:       tOrigenId.value,
      tienda_destino_id:      tDestinoId.value,
      notas:                  tNotas.value || null,
      programado_para:        (!tEsVendedor.value && tProgramarActivo.value && tProgramadoPara.value) ? tProgramadoPara.value : null,
      vendedor_validador_id:  tValidadorId.value || null,
      items: tItems.value.map(i => ({
        producto_id: i.producto.producto_id,
        cantidad:    i.cantidad,
        // Qué tela se manda. Sin esto, en el origen se recortaba el color que
        // quedara —a veces el que una orden esperaba— y al destino llegaban
        // unidades sin color, que ya no se podían vender por su tela.
        variante_id: i.variante_id ?? null,
      })),
    })
    if (tEsVendedor.value) {
      toast.success('Solicitud de traslado enviada. El vendedor de destino recibirá la notificación para aceptarla.')
    } else if (tProgramarActivo.value && tProgramadoPara.value) {
      const fecha = new Date(tProgramadoPara.value).toLocaleString('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
      toast.success(`Traslado programado para el ${fecha}. El inventario se actualizará en ese momento.`)
    } else {
      toast.success('Traslado realizado correctamente. El inventario fue actualizado.')
    }
    tResetear()
    tabActivo.value = 'historial-traslados'
    await cargarHistorialTraslados()
  } catch (e) {
    tError.value = e.response?.data?.message ?? 'Error al realizar el traslado.'
  } finally {
    tEnviando.value = false
  }
}

function tResetear() {
  tPaso.value              = 1
  tOrigenId.value          = tEsVendedor.value ? (auth.usuario?.tienda_default_id ?? '') : ''
  tDestinoId.value         = ''
  tStockOrigen.value       = []
  tItems.value             = []
  tNotas.value             = ''
  tError.value             = ''
  tBusqueda.value          = ''
  tProgramarActivo.value   = false
  tProgramadoPara.value    = ''
  tValidadorId.value       = null
  tVendedoresDest.value    = []
}

async function cargarHistorialTraslados() {
  tCargandoHist.value = true
  try {
    const { data } = await getTraslados()
    tHistorial.value = (data.data ?? data).map(t => markRaw(t))
  } catch {} finally {
    tCargandoHist.value = false
  }
}

onMounted(async () => {
  const { data } = await getTiendasConCerradas()
  // Un servidor viejo no conoce `con_cerradas` y manda solo abiertas, sin el
  // campo: `activa !== false` las deja todas como abiertas.
  tiendas.value         = data.filter(t => !t.es_fabrica && t.activa !== false)
  tiendasCerradas.value = auth.isSupervisor ? data.filter(t => !t.es_fabrica && t.activa === false) : []
  if (tEsVendedor.value && auth.usuario?.tienda_default_id) {
    await tSeleccionarOrigen(auth.usuario.tienda_default_id)
  } else if (route.query.origen && [...tiendas.value, ...tiendasCerradas.value].some(t => String(t.id) === String(route.query.origen))) {
    // Desde "Cerrar tienda" de Gestión o desde Inventario ("En tiendas cerradas"):
    // el stock de esa tienda ya escogido. La de Gestión ya está cerrada cuando
    // llega aquí; antes no estaba en la lista y abría vacío.
    await tSeleccionarOrigen(Number(route.query.origen))
  } else {
    cargarRecomendaciones()
  }
})
</script>

<template>
  <div>
  <div class="p-4 pantalla space-y-4 pb-10">

    <!-- Header -->
    <div class="flex items-center gap-2">
      <BotonAtras />
      <ArchiveBoxArrowDownIcon class="w-6 h-6 text-blue-600" />
      <h2 class="text-lg font-bold text-gray-800 flex-1">{{ auth.puedeSurtir ? 'Surtir tiendas' : 'Traslados' }}</h2>
    </div>

    <!-- Tabs -->
    <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
      <button
        v-for="tab in pestanas"
        :key="tab.k"
        @click="tabActivo = tab.k;
          tab.k === 'historial' && cargarHistorial();
          tab.k === 'historial-traslados' && cargarHistorialTraslados()"
        :class="[
          'flex-1 py-2 rounded-lg text-xs font-semibold transition-colors',
          tabActivo === tab.k ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500',
        ]"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- ═══════════════ PANEL: RECOMENDACIONES (solo supervisor) ═══════════════ -->
    <div v-if="auth.puedeSurtir && tabActivo === 'nuevo'" class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
      <!-- Header toggle -->
      <button
        @click="recomVisible = !recomVisible"
        class="w-full flex items-center justify-between px-4 py-3 hover:bg-gray-50 transition-colors"
      >
        <div class="flex items-center gap-2">
          <span class="text-sm font-semibold text-gray-800">Recomendaciones de reabastecimiento</span>
          <span
            v-if="!cargandoRecom && recomendaciones.length"
            class="text-xs bg-amber-100 text-amber-700 px-2 py-0.5 rounded-full font-semibold"
          >
            {{ recomendaciones.length }} tienda(s)
          </span>
          <IconoS v-if="cargandoRecom" class="w-3.5 h-3.5 text-blue-400 inline-block" />
        </div>
        <component :is="recomVisible ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-400 flex-shrink-0" />
      </button>

      <Transition name="slide">
        <div v-if="recomVisible" class="border-t border-gray-100">

          <!-- Cargando -->
          <div v-if="cargandoRecom" class="flex justify-center py-8">
            <IconoS class="w-6 h-6 text-blue-500" />
          </div>

          <template v-else>
            <!-- Qué se está listando y por qué -->
            <p class="px-4 py-2 text-xs text-gray-500 bg-gray-50 border-b border-gray-100">
              Productos que <strong>se venden</strong> y no alcanzan para los próximos
              {{ horizonteDias }} días, según lo vendido en {{ ventanaDias }} días.
              <span v-if="sinRotacion" class="block mt-0.5 text-gray-400">
                No se listan {{ sinRotacion.toLocaleString('es-CO') }} productos sin stock y sin rotación en su tienda.
              </span>
            </p>

            <!-- Sin alertas -->
            <div v-if="recomendaciones.length === 0" class="text-center py-8 text-sm text-gray-400">
              Ninguna tienda está en riesgo de quedarse sin lo que vende
            </div>

            <!-- Lista de tiendas -->
            <div v-else class="divide-y divide-gray-100">
            <div v-for="tienda in recomendaciones" :key="tienda.tienda_id">

              <!-- Cabecera de tienda -->
              <button
                @click="recomAbiertas[tienda.tienda_id] = !recomAbiertas[tienda.tienda_id]"
                class="w-full flex items-center justify-between px-4 py-2.5 hover:bg-gray-50 transition-colors"
              >
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="text-sm font-semibold text-gray-700">{{ tienda.tienda_nombre }}</span>
                  <span v-if="tienda.perdiendo_venta" class="text-[10px] bg-red-100 text-red-700 px-1.5 py-0.5 rounded-full font-semibold">{{ tienda.perdiendo_venta }} perdiendo venta</span>
                  <span v-if="tienda.por_agotarse"    class="text-[10px] bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-full font-semibold">{{ tienda.por_agotarse }} por agotarse</span>
                  <span v-if="tienda.bajo_minimo"     class="text-[10px] bg-gray-100 text-gray-600 px-1.5 py-0.5 rounded-full font-semibold">{{ tienda.bajo_minimo }} bajo el mínimo</span>
                  <span v-if="tienda.unidades_faltantes" class="text-[10px] text-gray-500">faltan {{ tienda.unidades_faltantes }} uds</span>
                </div>
                <component :is="recomAbiertas[tienda.tienda_id] ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-400 flex-shrink-0 ml-2" />
              </button>

              <!-- Productos de la tienda -->
              <div v-if="recomAbiertas[tienda.tienda_id]" class="px-3 pb-3 bg-gray-50">
                <button v-if="tienda.para_surtir?.length && auth.puedeSurtir" @click="pasarTiendaAlSurtido(tienda)"
                  class="mt-2 w-full bg-blue-600 text-white text-xs font-semibold rounded-lg py-2 hover:bg-blue-700">
                  Pasar al surtido desde la Reserva ({{ tienda.para_surtir.length }})
                </button>

                <!-- Cargando página -->
                <div v-if="recomCargandoPag[tienda.tienda_id]" class="flex justify-center py-5">
                  <IconoS class="w-5 h-5 text-blue-400" />
                </div>

                <div v-else>
                  <!-- Grid de productos -->
                  <div class="grid grid-cols-2 gap-2 pt-2">
                    <div
                      v-for="prod in tienda.productos"
                      :key="prod.producto_id"
                      class="bg-white rounded-lg p-2.5 border border-gray-200 flex flex-col gap-1.5"
                    >
                      <div class="flex items-start gap-1.5">
                        <img v-if="prod.foto_url" :src="thumbUrl(prod.foto_url, 80)" loading="lazy" class="w-8 h-8 rounded object-cover flex-shrink-0" />
                        <div class="flex-1 min-w-0">
                          <p class="text-xs font-medium text-gray-800 leading-snug line-clamp-2">{{ prod.producto_nombre }}</p>
                          <p class="text-[10px] text-gray-400 mt-0.5 truncate">{{ prod.categoria }}</p>
                        </div>
                      </div>

                      <!-- Cuánto llevar y por qué -->
                      <p class="text-xs font-bold text-gray-800">
                        Llevar {{ prod.faltante }}
                        <span class="font-normal text-gray-400">
                          · quedan {{ prod.stock_libre }}
                        </span>
                      </p>
                      <p v-if="prod.ventas_periodo" class="text-[10px] text-gray-500 leading-tight">
                        Vendió {{ prod.ventas_periodo }} en {{ ventanaDias }} días
                      </p>
                      <p v-if="prod.en_reserva != null" :class="['text-[10px] leading-tight', prod.en_reserva > 0 ? 'text-purple-700' : 'text-gray-400']">
                        {{ prod.en_reserva > 0 ? `En la Reserva: ${prod.en_reserva}` : 'No hay en la Reserva' }}
                      </p>

                      <div class="flex items-center justify-between gap-1">
                        <!-- Badge motivo -->
                        <span :class="['text-[10px] font-semibold px-1.5 py-0.5 rounded-full truncate', motivoInfo(prod.motivo).cls]">
                          {{ motivoInfo(prod.motivo).texto }}
                        </span>

                        <!-- Botón agregar -->
                        <button
                          @click="agregarDesdeRecom(prod); tabActivo = 'nuevo'"
                          :disabled="productosAgrIds.has(prod.producto_id)"
                          class="w-6 h-6 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center hover:bg-blue-200 disabled:opacity-40 disabled:cursor-not-allowed flex-shrink-0"
                          title="Agregar al surtido"
                        >
                          <PlusIcon class="w-3.5 h-3.5" />
                        </button>
                      </div>
                    </div>
                  </div>

                  <!-- Paginación -->
                  <div v-if="tienda.last_page > 1" class="flex items-center justify-between mt-3 px-1">
                    <button
                      @click="cambiarPaginaRecom(tienda.tienda_id, recomPaginas[tienda.tienda_id] - 1)"
                      :disabled="recomPaginas[tienda.tienda_id] <= 1"
                      class="p-1.5 rounded-lg hover:bg-gray-200 disabled:opacity-30 disabled:cursor-not-allowed transition-colors"
                    >
                      <ChevronLeftIcon class="w-4 h-4 text-gray-600" />
                    </button>
                    <span class="text-xs text-gray-500 font-medium">
                      Pág. {{ recomPaginas[tienda.tienda_id] }} / {{ tienda.last_page }}
                    </span>
                    <button
                      @click="cambiarPaginaRecom(tienda.tienda_id, recomPaginas[tienda.tienda_id] + 1)"
                      :disabled="recomPaginas[tienda.tienda_id] >= tienda.last_page"
                      class="p-1.5 rounded-lg hover:bg-gray-200 disabled:opacity-30 disabled:cursor-not-allowed transition-colors"
                    >
                      <ChevronRightIcon class="w-4 h-4 text-gray-600" />
                    </button>
                  </div>
                </div>
              </div>

            </div>
            </div>
          </template>
        </div>
      </Transition>
    </div>

    <!-- ═══════════════ TAB: NUEVO SURTIDO (WIZARD) ═══════════════ -->
    <template v-if="tabActivo === 'nuevo'">

      <!-- Stepper -->
      <div class="flex items-center gap-0">
        <div
          v-for="(label, i) in ['Productos', 'Tiendas', 'Validadores', 'Revisión']"
          :key="i"
          class="flex items-center gap-0 flex-1"
        >
          <div class="flex flex-col items-center flex-shrink-0">
            <div :class="[
              'w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold transition-colors',
              paso > i + 1 ? 'bg-green-500 text-white' : paso === i + 1 ? 'bg-blue-600 text-white' : 'bg-gray-200 text-gray-400'
            ]">
              <CheckIcon v-if="paso > i + 1" class="w-4 h-4" />
              <span v-else>{{ i + 1 }}</span>
            </div>
            <p class="text-[10px] mt-0.5 font-medium" :class="paso === i + 1 ? 'text-blue-600' : 'text-gray-400'">
              {{ label }}
            </p>
          </div>
          <div v-if="i < 3" :class="['flex-1 h-0.5 mb-4', paso > i + 1 ? 'bg-green-400' : 'bg-gray-200']" />
        </div>
      </div>

      <!-- ── PASO 1: Productos ── -->
      <div v-if="paso === 1" class="rejilla">
        <h3 class="col-span-full text-sm font-semibold text-gray-700">¿Qué productos vas a enviar?</h3>

        <!-- Toggle Desde fábrica -->
        <label class="col-span-full flex items-center gap-3 bg-purple-50 rounded-xl px-4 py-3 cursor-pointer select-none border border-purple-100">
          <button
            type="button"
            @click="desdeFabrica = !desdeFabrica; productosAgr = []; resultados = []; busquedaProd = ''; fabricaStockMap = {}"
            :class="['relative inline-flex h-6 w-11 items-center rounded-full transition-colors flex-shrink-0',
              desdeFabrica ? 'bg-purple-600' : 'bg-gray-300']"
          >
            <span :class="['inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform',
              desdeFabrica ? 'translate-x-6' : 'translate-x-1']" />
          </button>
          <div>
            <p class="text-sm font-semibold text-purple-800">Surtir desde Reserva (Fábrica)</p>
            <p class="text-xs text-purple-600">Los productos se toman del stock de fábrica. Se reservan al enviar y se descuentan al aceptar.</p>
          </div>
        </label>

        <!-- Buscador -->
        <div class="col-span-full relative">
          <MagnifyingGlassIcon class="absolute left-3 top-3 w-4 h-4 text-gray-400" />
          <input
            v-model="busquedaProd"
            placeholder="Buscar producto por nombre o categoría..."
            class="w-full rounded-lg border border-gray-300 pl-9 pr-10 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <!-- Spinner búsqueda -->
          <div v-if="buscandoProd" class="absolute right-3 top-3">
            <IconoS class="w-4 h-4 text-blue-400" />
          </div>
          <!-- X para limpiar -->
          <button
            v-else-if="busquedaProd"
            @click="busquedaProd = ''; resultados = []"
            class="absolute right-3 top-3 text-gray-400 hover:text-gray-600"
          >
            <XMarkIcon class="w-4 h-4" />
          </button>

          <!-- Resultados del servidor -->
          <div v-if="resultados.length" class="mt-1 bg-white rounded-xl border border-gray-200 max-h-72 overflow-y-auto divide-y divide-gray-100">
            <button
              v-for="p in resultados"
              :key="p.id"
              @click="agregarProducto(p)"
              class="w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-blue-50 transition-colors"
            >
              <img v-if="p.foto_url" :src="thumbUrl(p.foto_url, 80)" loading="lazy" class="w-8 h-8 rounded object-cover flex-shrink-0" />
              <div class="w-8 h-8 rounded bg-gray-100 flex-shrink-0" v-else />
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800 truncate">{{ p.nombre }}</p>
                <p class="text-xs text-gray-400">{{ p.categoria }}</p>
              </div>
              <div class="flex items-center gap-1.5 flex-shrink-0">
                <span v-if="desdeFabrica && (p.stock_disponible - p.stock_reservado) > 0"
                  class="text-xs font-medium px-1.5 py-0.5 rounded-full bg-purple-100 text-purple-700">
                  {{ p.stock_disponible - p.stock_reservado }} fab.
                </span>
                <span v-else-if="!desdeFabrica && fabricaStockMap[p.id] > 0"
                  class="text-xs font-medium px-1.5 py-0.5 rounded-full bg-purple-100 text-purple-700">
                  Fab: {{ fabricaStockMap[p.id] }}
                </span>
                <PlusIcon class="w-4 h-4 text-blue-500" />
              </div>
            </button>
          </div>
          <!-- Pista mínimo 2 letras -->
          <div v-else-if="busquedaProd.length === 1"
            class="absolute inset-x-0 top-full mt-1 bg-white rounded-xl shadow-lg border border-gray-200 z-20 px-4 py-3 text-xs text-gray-400 text-center">
            Escribe al menos 2 letras...
          </div>
          <!-- Sin resultados -->
          <div v-else-if="busquedaProd.length >= 2 && !buscandoProd && resultados.length === 0"
            class="mt-1 bg-white rounded-xl border border-gray-200 px-4 py-3 text-sm text-gray-500 space-y-2">
            <p>Sin resultados para "{{ busquedaProd }}"{{ desdeFabrica ? ' con unidades en la fábrica' : '' }}</p>
            <QuisisteDecir :texto="busquedaProd" fuente="productos" @usar="busquedaProd = $event" />
          </div>
        </div>

        <!-- Lista de productos agregados -->
        <div v-if="productosAgr.length === 0" class="col-span-full text-center py-8 text-sm text-gray-400">
          Busca y agrega productos para surtir
        </div>

        <div
          v-for="(item, idx) in productosAgr"
          :key="`${item.producto.id}-${item._variante_id ?? item._config_id ?? idx}`"
          v-memo="[item.cantidad, !!especAbiertos[idx], item.especificaciones.marca, item.especificaciones.tela, item.especificaciones.color, item.especificaciones.medidas, item.especificaciones.acabado, item.especificaciones.medida, variantesTallaMap[item.producto.id]?.length]"
          class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden"
        >
          <!-- Fila principal -->
          <div class="flex items-center gap-3 px-3 py-3">
            <img v-if="item.producto.foto_url" :src="thumbUrl(item.producto.foto_url, 80)" loading="lazy" class="w-10 h-10 rounded-lg object-cover flex-shrink-0" />
            <div class="w-10 h-10 rounded-lg bg-gray-100 flex-shrink-0" v-else />
            <div class="flex-1 min-w-0">
              <p class="text-sm font-medium text-gray-800 truncate">{{ item.producto.nombre }}</p>
              <p class="text-xs text-gray-400">
                {{ item.producto.categoria }}
                <span v-if="item._variante_label || item._config_label" class="ml-1 text-purple-600 font-medium">· {{ item._variante_label || item._config_label }}</span>
              </p>
            </div>
            <!-- Cantidad -->
            <div class="flex items-center gap-1 flex-shrink-0">
              <button @click="item.cantidad > 1 && item.cantidad--" class="w-7 h-7 rounded-full bg-gray-100 text-gray-600 text-lg leading-none flex items-center justify-center hover:bg-gray-200">−</button>
              <input
                v-numero="'entero'"
                v-model.number="item.cantidad"
                type="number"
                min="1"
                class="w-12 text-center rounded border border-gray-300 py-1 text-sm font-bold focus:outline-none focus:ring-1 focus:ring-blue-500"
              />
              <button @click="item.cantidad++" class="w-7 h-7 rounded-full bg-gray-100 text-gray-600 text-lg leading-none flex items-center justify-center hover:bg-gray-200">+</button>
            </div>
            <button @click="quitarProducto(idx)" class="text-red-400 hover:text-red-600 flex-shrink-0 ml-1">
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>

          <!-- Toggle especificaciones -->
          <button
            @click="toggleEspec(idx)"
            class="w-full flex items-center justify-between px-3 py-1.5 border-t border-gray-100 text-xs text-gray-500 hover:bg-gray-50"
          >
            <span>Especificaciones opcionales (tela, color, medidas...)</span>
            <component :is="especAbiertos[idx] ? ChevronUpIcon : ChevronDownIcon" class="w-3.5 h-3.5" />
          </button>

          <Transition name="slide">
            <div v-if="especAbiertos[idx]" class="px-3 pb-3 pt-2 bg-gray-50 border-t border-gray-100 space-y-2">

              <!-- Tela/color — solo para productos tapizados -->
              <template v-if="necesitaTela(item.producto)">
                <EscogerTela :form="item.especificaciones" :claves="{ marca: 'marca', tipo: 'tela', color: 'color' }" compacto />
              </template>

              <!-- Talla — solo para productos con tallas (ej: colchones) -->
              <template v-else-if="necesitaTalla(item.producto)">
                <div>
                  <label class="text-[11px] font-medium text-gray-500">Talla / Medida</label>
                  <ComboInput
                    :model-value="item.especificaciones.medida"
                    :options="(variantesTallaMap[item.producto.id] ?? []).map(v => v.medida)"
                    placeholder="Ej: 1.00 x 1.80, 1.40 x 1.90…"
                    class="mt-0.5"
                    @update:model-value="v => item.especificaciones.medida = v"
                  />
                  <p v-if="tallaSeleccionadaPrecio(item)" class="text-[10px] text-purple-600 mt-0.5 font-medium">
                    Precio: {{ pesos(tallaSeleccionadaPrecio(item)) }}
                  </p>
                  <p v-else class="text-[10px] text-gray-400 mt-0.5">El precio varía por talla.</p>
                </div>
              </template>

              <!-- Fila 3: Medidas + Acabado -->
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="text-[11px] font-medium text-gray-500">Medidas</label>
                  <input
                    v-model="item.especificaciones.medidas"
                    type="text"
                    placeholder="Ej: 2.20 x 1.10 m"
                    class="mt-0.5 w-full rounded border border-gray-300 px-2 py-1 text-xs focus:outline-none focus:ring-1 focus:ring-blue-500"
                  />
                </div>
                <div>
                  <label class="text-[11px] font-medium text-gray-500">Acabado</label>
                  <input
                    v-model="item.especificaciones.acabado"
                    type="text"
                    placeholder="Ej: madera, negro…"
                    class="mt-0.5 w-full rounded border border-gray-300 px-2 py-1 text-xs focus:outline-none focus:ring-1 focus:ring-blue-500"
                  />
                </div>
              </div>

            </div>
          </Transition>
        </div>

        <!-- Botón siguiente -->
        <button
          @click="avanzar"
          :disabled="!paso1Valido"
          class="col-span-full w-full flex items-center justify-center gap-2 bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
        >
          Siguiente: seleccionar tiendas
          <ChevronRightIcon class="w-4 h-4" />
        </button>
      </div>

      <!-- ── PASO 2: Tiendas ── -->
      <div v-else-if="paso === 2" class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-700">¿A qué tiendas vas a enviar?</h3>

        <!-- Toggle mismas cantidades -->
        <label class="flex items-center gap-3 bg-blue-50 rounded-xl px-4 py-3 cursor-pointer">
          <div class="cursor-pointer"
            @click="mismasCantidades = !mismasCantidades"
            :class="[
              'relative w-10 h-6 rounded-full transition-colors flex-shrink-0',
              mismasCantidades ? 'bg-blue-600' : 'bg-gray-300'
            ]"
          >
            <span :class="['absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform', mismasCantidades ? 'translate-x-4' : '']" />
          </div>
          <div>
            <p class="text-sm font-semibold text-gray-700">Misma cantidad para todas las tiendas</p>
            <p class="text-xs text-gray-500">{{ mismasCantidades ? 'Cada tienda recibirá exactamente lo mismo' : 'Puedes ajustar la cantidad por tienda' }}</p>
          </div>
        </label>

        <!-- Selector de tiendas -->
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm divide-y divide-gray-100">
          <!-- Seleccionar todas -->
          <label class="flex items-center gap-3 px-4 py-3 cursor-pointer select-none">
            <input
              type="checkbox"
              :checked="todasSelec"
              :indeterminate="tiendasSelec.length > 0 && !todasSelec"
              @change="toggleTodas"
              class="w-4 h-4 rounded text-blue-600"
            />
            <span class="text-sm font-semibold text-gray-800">Todas las tiendas</span>
          </label>

          <label
            v-for="t in tiendas"
            :key="t.id"
            class="flex items-start gap-3 px-4 py-3 cursor-pointer select-none"
          >
            <input
              type="checkbox"
              :value="t.id"
              v-model="tiendasSelec"
              class="mt-0.5 w-4 h-4 rounded text-blue-600"
            />
            <div class="flex-1">
              <p class="text-sm font-medium text-gray-800">{{ t.nombre }}</p>
              <p v-if="t.ciudad" class="text-xs text-gray-400">{{ t.ciudad }}</p>

              <!-- Cantidades por tienda (si mismasCantidades = false) -->
              <div
                v-if="!mismasCantidades && tiendasSelec.includes(t.id) && cantidadesPorTienda[t.id]"
                class="mt-2 space-y-1.5"
              >
                <div
                  v-for="pi in cantidadesPorTienda[t.id]"
                  :key="pi.producto_id"
                  class="flex items-center gap-2 bg-gray-50 rounded-lg px-2 py-1.5"
                >
                  <p class="text-xs text-gray-700 flex-1 truncate">{{ pi.nombre }}</p>
                  <div class="flex items-center gap-1">
                    <button @click.prevent="pi.cantidad > 1 && pi.cantidad--" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm leading-none">−</button>
                    <input
                      v-numero="'entero'"
                      v-model.number="pi.cantidad"
                      type="number"
                      min="1"
                      @click.stop
                      class="w-10 text-center rounded border border-gray-300 py-0.5 text-xs font-bold focus:outline-none"
                    />
                    <button @click.prevent="pi.cantidad++" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm leading-none">+</button>
                  </div>
                </div>
              </div>
            </div>
          </label>
        </div>

        <div class="flex gap-2">
          <button @click="retroceder" class="flex items-center gap-1 border border-gray-300 text-gray-600 rounded-xl px-4 py-3 text-sm font-semibold hover:bg-gray-50">
            <ChevronLeftIcon class="w-4 h-4" />
            Atrás
          </button>
          <button
            @click="avanzar"
            :disabled="!paso2Valido"
            class="flex-1 flex items-center justify-center gap-2 bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
          >
            Siguiente: elegir validadores
            <ChevronRightIcon class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- ── PASO 3: Validadores ── -->
      <div v-else-if="paso === 3" class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-700">¿Quién valida la recepción en cada tienda?</h3>
        <p class="text-xs text-gray-500">Selecciona el vendedor de cada tienda que confirmará que los productos llegaron correctamente.</p>

        <div v-if="cargandoVendedores" class="text-center py-8">
          <IconoS class="w-6 h-6 text-blue-500 mx-auto" />
        </div>

        <div v-else class="rejilla">
          <div
            v-for="tid in tiendasSelec"
            :key="tid"
            class="bg-white rounded-xl border border-gray-200 shadow-sm p-4"
          >
            <p class="text-sm font-semibold text-gray-800 mb-2">{{ nombreTienda(tid) }}</p>
            <select
              v-model="validadoresPorTienda[tid]"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            >
              <option :value="undefined">Seleccionar vendedor validador...</option>
              <option
                v-for="v in (vendedoresPorTienda[tid] ?? [])"
                :key="v.id"
                :value="v.id"
              >
                {{ v.nombre }}{{ dondeEstaReceptor(v, tid) ? ` — ${dondeEstaReceptor(v, tid)}` : '' }}
              </option>
            </select>
            <p v-if="cargandoVendedores" class="text-xs text-gray-400 mt-1.5">Cargando vendedores...</p>
            <p v-else-if="!(vendedoresPorTienda[tid]?.length)" class="text-xs text-amber-600 mt-1.5">
              No se encontraron vendedores activos en el sistema.
            </p>
          </div>
        </div>

        <div class="flex gap-2">
          <button @click="retroceder" class="flex items-center gap-1 border border-gray-300 text-gray-600 rounded-xl px-4 py-3 text-sm font-semibold hover:bg-gray-50">
            <ChevronLeftIcon class="w-4 h-4" />
            Atrás
          </button>
          <button
            @click="avanzar"
            :disabled="!paso3Valido"
            class="flex-1 flex items-center justify-center gap-2 bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
          >
            Revisar y enviar
            <ChevronRightIcon class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- ── PASO 4: Revisión y envío ── -->
      <div v-else-if="paso === 4" class="rejilla">
        <h3 class="col-span-full text-sm font-semibold text-gray-700">Revisa el surtido antes de enviar</h3>

        <div v-if="desdeFabrica" class="col-span-full flex items-center gap-2 bg-purple-50 rounded-xl px-4 py-2.5 border border-purple-100">
          <span class="text-purple-700 text-sm font-semibold">Origen: Reserva de Fábrica</span>
          <span class="text-xs text-purple-500">— el stock de fábrica se reserva al enviar y se descuenta al aceptar</span>
        </div>

        <!-- Resumen por tienda -->
        <div
          v-for="tid in tiendasSelec"
          :key="tid"
          class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 space-y-2"
        >
          <div class="flex items-center justify-between">
            <p class="text-sm font-bold text-gray-800">{{ nombreTienda(tid) }}</p>
            <p class="text-xs text-gray-500">
              Valida: <span class="font-medium text-gray-700">
                {{ vendedoresPorTienda[tid]?.find(v => v.id === validadoresPorTienda[tid])?.nombre }}
              </span>
            </p>
          </div>
          <div class="space-y-1">
            <div
              v-for="item in itemsPorTienda(tid)"
              :key="item.producto_id"
              class="flex items-center gap-2 bg-gray-50 rounded-lg px-2.5 py-1.5 text-xs"
            >
              <span class="flex-1 text-gray-700 font-medium truncate">{{ item.nombre }}</span>
              <span v-if="item.especificaciones" class="text-gray-400 truncate max-w-[140px]">
                {{ [item.especificaciones.medida, item.especificaciones.marca, item.especificaciones.tela, item.especificaciones.color, item.especificaciones.medidas, item.especificaciones.acabado].filter(Boolean).join(' · ') }}
              </span>
              <span class="font-bold text-green-700 flex-shrink-0">× {{ item.cantidad }}</span>
            </div>
          </div>
        </div>

        <!-- Notas -->
        <div class="col-span-full">
          <label class="block text-sm font-medium text-gray-700 mb-1">Notas generales (opcional)</label>
          <textarea
            v-model="notasSurtido"
            rows="2"
            placeholder="Instrucciones especiales, referencia de guía, etc."
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
          />
        </div>

        <!-- Toggle programar -->
        <div class="col-span-full bg-purple-50 rounded-xl border border-purple-100 overflow-hidden">
          <label class="flex items-center gap-3 px-4 py-3 cursor-pointer">
            <div class="cursor-pointer"
              @click="programarActivo = !programarActivo"
              :class="['relative w-10 h-6 rounded-full transition-colors flex-shrink-0', programarActivo ? 'bg-purple-600' : 'bg-gray-300']"
            >
              <span :class="['absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform', programarActivo ? 'translate-x-4' : '']" />
            </div>
            <div>
              <p class="text-sm font-semibold text-gray-700">Programar para más tarde</p>
              <p class="text-xs text-gray-500">El mensaje llega al vendedor en el momento que elijas</p>
            </div>
          </label>
          <Transition name="slide">
            <div v-if="programarActivo" class="px-4 pb-3 border-t border-purple-100">
              <label class="block text-xs font-medium text-gray-600 mb-1.5 mt-2">Fecha y hora de envío</label>
              <input
                v-model="programadoPara"
                type="datetime-local"
                :min="minDatetime"
                class="w-full rounded-lg border border-purple-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500"
              />
            </div>
          </Transition>
        </div>

        <p v-if="errEnvio" class="col-span-full text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ errEnvio }}</p>

        <div class="col-span-full flex gap-2">
          <button @click="retroceder" class="flex items-center gap-1 border border-gray-300 text-gray-600 rounded-xl px-4 py-3 text-sm font-semibold hover:bg-gray-50">
            <ChevronLeftIcon class="w-4 h-4" />
            Atrás
          </button>
          <button
            @click="enviarSurtido"
            :disabled="enviando || (programarActivo && !programadoPara)"
            :class="[
              'flex-1 flex items-center justify-center gap-2 rounded-xl py-3 text-sm font-bold disabled:opacity-50 transition-colors',
              programarActivo ? 'bg-purple-600 hover:bg-purple-700 text-white' : 'bg-green-600 hover:bg-green-700 text-white'
            ]"
          >
            <ArchiveBoxArrowDownIcon class="w-4 h-4" />
            {{ enviando ? (programarActivo ? 'Programando...' : 'Enviando...') : (programarActivo ? 'Programar surtido' : 'Enviar surtido') }}
          </button>
        </div>
      </div>
    </template>

    <!-- ═══════════════ TAB: TRASLADO ═══════════════ -->
    <template v-if="tabActivo === 'traslado'">

      <!-- Paso 1: Seleccionar origen + productos -->
      <div v-if="tPaso === 1" class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-700">¿Qué productos vas a trasladar?</h3>

        <!-- Supervisor: selector de tienda origen -->
        <select
          v-if="!tEsVendedor"
          :value="tOrigenId"
          @change="tSeleccionarOrigen($event.target.value)"
          class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
        >
          <option value="">Seleccionar tienda origen...</option>
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
          <optgroup v-if="tiendasCerradas.length" label="Tiendas cerradas (sacar lo que quedó)">
            <option v-for="t in tiendasCerradas" :key="t.id" :value="t.id">{{ t.nombre }} (cerrada)</option>
          </optgroup>
        </select>
        <p v-if="tOrigenCerrado" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
          Esta tienda está cerrada. Pasa lo que quedó a la tienda donde de verdad está el mueble (o a la Reserva);
          si ya no existe, dale salida desde Inventario.
        </p>

        <!-- Vendedor: muestra su tienda como origen (auto) -->
        <div v-else class="flex items-center gap-2 bg-blue-50 rounded-xl px-4 py-2.5 border border-blue-100">
          <span class="text-sm text-blue-700 font-semibold">Desde: {{ tiendas.find(t => t.id == tOrigenId)?.nombre ?? '...' }}</span>
        </div>

        <!-- Stock disponible -->
        <template v-if="tOrigenId">
          <div v-if="tCargandoStock" class="flex justify-center py-6">
            <IconoS class="w-5 h-5 text-blue-500" />
          </div>

          <template v-else>
            <div v-if="tStockOrigen.length === 0" class="text-center py-6 text-sm text-gray-400">
              Esta tienda no tiene stock disponible para trasladar.
            </div>

            <template v-else>
              <!-- Buscador -->
              <div class="relative">
                <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
                <input
                  v-model="tBusqueda"
                  placeholder="Buscar producto..."
                  class="w-full rounded-lg border border-gray-300 pl-9 pr-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>

              <!-- Lista de stock disponible -->
              <div class="bg-white rounded-xl border border-gray-200 shadow-sm divide-y divide-gray-100 max-h-64 overflow-y-auto">
                <button
                  v-for="prod in tStockFiltrado"
                  :key="prod.producto_id"
                  @click="tAgregarProducto(prod)"
                  class="w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-blue-50 transition-colors"
                >
                  <img v-if="prod.foto_url" :src="thumbUrl(prod.foto_url, 80)" loading="lazy" class="w-9 h-9 rounded-lg object-cover flex-shrink-0" />
                  <div class="w-9 h-9 rounded-lg bg-gray-100 flex-shrink-0" v-else />
                  <div class="flex-1 min-w-0">
                    <p class="text-sm font-medium text-gray-800 truncate">{{ prod.nombre }}</p>
                    <p class="text-xs text-gray-400">{{ prod.categoria }}</p>
                  </div>
                  <span class="text-xs font-semibold text-green-700 bg-green-50 px-2 py-0.5 rounded-full flex-shrink-0">
                    {{ prod.stock_libre }} libres
                  </span>
                  <PlusIcon class="w-4 h-4 text-blue-500 flex-shrink-0" />
                </button>
                <p v-if="tBusqueda && !tStockFiltrado.length" class="px-4 py-3 text-xs text-gray-400 text-center">
                  Sin resultados para "{{ tBusqueda }}"
                </p>
                <QuisisteDecir v-if="!tStockFiltrado.length" class="px-4 pb-3" :texto="tBusqueda" :nombres="tStockOrigen" @usar="tBusqueda = $event" />
              </div>
            </template>
          </template>
        </template>

        <!-- Productos seleccionados -->
        <div v-if="tItems.length" class="rejilla">
          <p class="col-span-full text-xs font-semibold text-gray-500 uppercase tracking-wide">Productos a trasladar</p>
          <div v-for="(item, idx) in tItems" :key="item.producto.producto_id"
            class="bg-white rounded-xl border border-gray-200 shadow-sm flex items-center gap-3 px-3 py-3">
            <img v-if="item.producto.foto_url" :src="thumbUrl(item.producto.foto_url, 80)" loading="lazy" class="w-10 h-10 rounded-lg object-cover flex-shrink-0" />
            <div class="w-10 h-10 rounded-lg bg-gray-100 flex-shrink-0" v-else />
            <div class="flex-1 min-w-0">
              <p class="text-sm font-medium text-gray-800 truncate">{{ item.producto.nombre }}</p>
              <p class="text-xs text-gray-400">Máx. {{ tMaximo(item) }} unidades</p>
              <!-- Lo apartado no se puede mandar: esa unidad la espera un
                   cliente en esta tienda. Se dice aquí para que nadie tenga
                   que descubrirlo cuando el traslado se rechace. -->
              <p v-if="item.producto.cantidad_reservada > 0" class="text-xs text-amber-700">
                De {{ item.producto.cantidad_disponible }} en tienda,
                {{ item.producto.cantidad_reservada }} ya {{ item.producto.cantidad_reservada === 1 ? 'está apartada' : 'están apartadas' }}
                para una orden: {{ item.producto.stock_libre }} se {{ item.producto.stock_libre === 1 ? 'puede' : 'pueden' }} trasladar.
              </p>
            </div>
            <div class="flex items-center gap-1 flex-shrink-0">
              <button @click="item.cantidad > 1 && item.cantidad--" class="w-7 h-7 rounded-full bg-gray-100 text-gray-600 flex items-center justify-center hover:bg-gray-200">−</button>
              <input
                v-numero="'entero'"
                v-model.number="item.cantidad"
                type="number"
                :min="1"
                :max="tMaximo(item)"
                class="w-12 text-center rounded border border-gray-300 py-1 text-sm font-bold focus:outline-none focus:ring-1 focus:ring-blue-500"
              />
              <button
                @click="item.cantidad < tMaximo(item) && item.cantidad++"
                class="w-7 h-7 rounded-full bg-gray-100 text-gray-600 flex items-center justify-center hover:bg-gray-200">+</button>
            </div>
            <button @click="tQuitarProducto(idx)" class="text-red-400 hover:text-red-600 flex-shrink-0 ml-1">
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>

          <!-- Qué tela se manda. Solo sale si el producto tiene: sin esto la
               tela no viajaba, en el origen se recortaba el color que quedara
               y al destino llegaban unidades sin color. -->
          <div class="col-span-full" v-for="(item, idx) in tItems" :key="'tela-' + item.producto.producto_id">
            <div v-if="item.producto.telas?.length" class="-mt-1 pl-3 pr-3 pb-2">
              <label class="block text-xs font-medium text-gray-500 mb-1">
                ¿De qué tela/medida? — {{ item.producto.nombre }}
              </label>
              <select
                v-model="item.variante_id"
                @change="item.cantidad = Math.min(item.cantidad, tMaximo(item)) || 1"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                <option :value="null">Sin especificar</option>
                <option
                  v-for="t in item.producto.telas"
                  :key="t.variante_id"
                  :value="t.variante_id"
                  :disabled="t.libre < 1"
                >
                  {{ t.nombre }} — {{ t.libre }} libre(s){{ t.apartado ? ` · ${t.apartado} apartada(s)` : '' }}
                </option>
              </select>
              <p v-if="tTela(item) && tTela(item).apartado > 0" class="text-xs text-amber-700 mt-1">
                De esa tela hay {{ tTela(item).hay }} y {{ tTela(item).apartado }} está apartada para una
                orden: solo se {{ tTela(item).libre === 1 ? 'puede' : 'pueden' }} mandar {{ tTela(item).libre }}.
              </p>
              <p v-else-if="item.variante_id === null" class="text-xs text-gray-400 mt-1">
                Sin especificar, la tienda destino recibe las unidades sin color asignado.
              </p>
            </div>
          </div>
        </div>

        <button
          @click="tPaso = 2"
          :disabled="!tPaso1Valido"
          class="w-full flex items-center justify-center gap-2 bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
        >
          Siguiente: elegir destino
          <ChevronRightIcon class="w-4 h-4" />
        </button>
      </div>

      <!-- Paso 2: Seleccionar destino -->
      <div v-else-if="tPaso === 2" class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-700">¿A qué tienda se envían los productos?</h3>

        <div class="bg-white rounded-xl border border-gray-200 shadow-sm divide-y divide-gray-100">
          <label
            v-for="t in tiendas.filter(t => String(t.id) !== String(tOrigenId))"
            :key="t.id"
            class="flex items-center gap-3 px-4 py-3 cursor-pointer"
          >
            <input type="radio" :value="String(t.id)" v-model="tDestinoId" class="w-4 h-4 text-blue-600" />
            <span class="text-sm font-medium text-gray-800">{{ t.nombre }}</span>
            <span v-if="t.ciudad" class="text-xs text-gray-400">{{ t.ciudad }}</span>
          </label>
        </div>

        <!-- Devolver a la fábrica: no es otro almacén, es la Reserva. Desde
             ahí se vuelve a mandar a cualquier tienda con Surtir. -->
        <label
          v-if="fabricaId && String(fabricaId) !== String(tOrigenId)"
          :class="['flex items-center gap-3 px-4 py-3 cursor-pointer rounded-xl border shadow-sm',
            tAReserva ? 'bg-amber-50 border-amber-300' : 'bg-white border-gray-200']"
        >
          <input type="radio" :value="String(fabricaId)" v-model="tDestinoId" class="w-4 h-4 text-amber-600" />
          <div class="min-w-0">
            <p class="text-sm font-medium text-gray-800">🏭 {{ fabricaNombre }} <span class="text-xs font-semibold text-amber-700">(Reserva)</span></p>
            <p class="text-xs text-gray-500">Queda en el inventario de la Reserva y de ahí se surte a otro almacén cuando haga falta.</p>
          </div>
        </label>

        <div class="flex gap-2">
          <button @click="tPaso = 1" class="flex items-center gap-1 border border-gray-300 text-gray-600 rounded-xl px-4 py-3 text-sm font-semibold hover:bg-gray-50">
            <ChevronLeftIcon class="w-4 h-4" />Atrás
          </button>
          <button
            @click="tPaso = tEsVendedor ? 3 : tPasoConfirm"
            :disabled="!tPaso2Valido"
            class="flex-1 flex items-center justify-center gap-2 bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
          >
            {{ tEsVendedor ? 'Siguiente: validador' : 'Revisar traslado' }}
            <ChevronRightIcon class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- Paso 3 (solo vendedor): Seleccionar validador en tienda destino -->
      <div v-else-if="tPaso === 3 && tEsVendedor" class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-700">¿Quién confirma la llegada en destino?</h3>
        <p class="text-xs text-gray-500">
          {{ tAReserva
            ? 'Selecciona quién maneja la Reserva: esa persona confirma que los productos llegaron a la fábrica.'
            : 'Selecciona el vendedor de la tienda destino que validará que los productos llegaron.' }}
        </p>

        <div v-if="tCargandoValidador" class="flex justify-center py-6">
          <IconoS class="w-5 h-5 text-blue-500" />
        </div>

        <div v-else class="bg-white rounded-xl border border-gray-200 shadow-sm divide-y divide-gray-100">
          <label
            v-for="v in tVendedoresDest"
            :key="v.id"
            class="flex items-center gap-3 px-4 py-3 cursor-pointer"
          >
            <input type="radio" :value="v.id" v-model="tValidadorId" class="w-4 h-4 text-blue-600" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-medium text-gray-800">{{ v.nombre }}</p>
              <p v-if="v.rol !== 'supervisor' && dondeEstaReceptor(v, Number(tDestinoId))" class="text-xs text-gray-400">{{ dondeEstaReceptor(v, Number(tDestinoId)) }}</p>
              <p v-else-if="v.tienda_default?.nombre" class="text-xs text-gray-400">{{ v.tienda_default.nombre }}</p>
            </div>
            <span v-if="v.rol === 'supervisor'" class="rounded-full text-xs font-semibold px-2 py-0.5 bg-purple-100 text-purple-700 flex-shrink-0">Supervisor</span>
          </label>
          <p v-if="!tCargandoValidador && !tVendedoresDest.length" class="px-4 py-3 text-xs text-gray-400 text-center">
            {{ tAReserva ? 'No hay nadie activo con acceso a Reserva.' : 'No hay vendedores activos en la tienda destino.' }}
          </p>
        </div>

        <div class="flex gap-2">
          <button @click="tPaso = 2" class="flex items-center gap-1 border border-gray-300 text-gray-600 rounded-xl px-4 py-3 text-sm font-semibold hover:bg-gray-50">
            <ChevronLeftIcon class="w-4 h-4" />Atrás
          </button>
          <button
            @click="tPaso = 4"
            :disabled="!tPaso3Valido"
            class="flex-1 flex items-center justify-center gap-2 bg-blue-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-blue-700 disabled:opacity-50 transition-colors"
          >
            Revisar traslado
            <ChevronRightIcon class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- Paso de confirmación: 3 para supervisor, 4 para vendedor -->
      <div v-else-if="tPaso === tPasoConfirm" class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-700">Revisa el traslado antes de confirmar</h3>

        <!-- Resumen origen → destino -->
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 space-y-3">
          <div class="flex items-center justify-between text-sm">
            <div class="text-center flex-1">
              <p class="text-xs text-gray-400 mb-0.5">Origen</p>
              <p class="font-bold text-gray-800">{{ tiendas.find(t => String(t.id) === String(tOrigenId))?.nombre }}</p>
            </div>
            <div class="flex flex-col items-center px-3">
              <ChevronRightIcon class="w-5 h-5 text-blue-500" />
            </div>
            <div class="text-center flex-1">
              <p class="text-xs text-gray-400 mb-0.5">Destino</p>
              <p :class="['font-bold', tAReserva ? 'text-amber-700' : 'text-blue-700']">{{ tNombreTienda(tDestinoId) }}</p>
            </div>
          </div>

          <!-- Validador (solo vendedor) -->
          <div v-if="tEsVendedor && tValidadorId" class="flex items-center gap-2 border-t border-gray-100 pt-2">
            <span class="text-xs text-gray-400">Valida:</span>
            <span class="text-xs font-semibold text-gray-700">
              {{ tVendedoresDest.find(v => v.id === tValidadorId)?.nombre }}
            </span>
          </div>

          <div class="space-y-1 border-t border-gray-100 pt-3">
            <div v-for="item in tItems" :key="item.producto.producto_id"
              class="flex items-center gap-2 bg-gray-50 rounded-lg px-2.5 py-1.5 text-xs">
              <span class="flex-1 min-w-0 text-gray-700 font-medium truncate">
                {{ item.producto.nombre }}
                <!-- Qué tela se manda: es lo que va a recibir la otra tienda,
                     y conviene verlo antes de confirmar, no después. -->
                <span v-if="tTela(item)" class="text-blue-700">· {{ tTela(item).nombre }}</span>
              </span>
              <span class="text-gray-400">{{ item.producto.categoria }}</span>
              <span class="font-bold text-green-700 flex-shrink-0">× {{ item.cantidad }}</span>
            </div>
          </div>
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Notas (opcional)</label>
          <textarea
            v-model="tNotas"
            rows="2"
            placeholder="Motivo del traslado, instrucciones especiales..."
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
          />
        </div>

        <!-- Toggle programar (solo supervisor) -->
        <div v-if="!tEsVendedor" class="bg-purple-50 rounded-xl border border-purple-100 overflow-hidden">
          <label class="flex items-center gap-3 px-4 py-3 cursor-pointer">
            <div class="cursor-pointer"
              @click="tProgramarActivo = !tProgramarActivo"
              :class="['relative w-10 h-6 rounded-full transition-colors flex-shrink-0', tProgramarActivo ? 'bg-purple-600' : 'bg-gray-300']"
            >
              <span :class="['absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform', tProgramarActivo ? 'translate-x-4' : '']" />
            </div>
            <div>
              <p class="text-sm font-semibold text-gray-700">Programar para más tarde</p>
              <p class="text-xs text-gray-500">El inventario se moverá en el momento que elijas</p>
            </div>
          </label>
          <Transition name="slide">
            <div v-if="tProgramarActivo" class="px-4 pb-3 border-t border-purple-100">
              <label class="block text-xs font-medium text-gray-600 mb-1.5 mt-2">Fecha y hora del traslado</label>
              <input
                v-model="tProgramadoPara"
                type="datetime-local"
                :min="minDatetime"
                class="w-full rounded-lg border border-purple-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500"
              />
            </div>
          </Transition>
        </div>

        <!-- Aviso para vendedor: traslado quedará pendiente -->
        <div v-else class="flex items-start gap-2 bg-amber-50 rounded-xl px-4 py-3 border border-amber-100">
          <span class="text-amber-600 text-xs leading-relaxed">
            El traslado quedará <strong>pendiente</strong> hasta que el validador lo acepte en la tienda destino. El inventario se moverá en ese momento.
          </span>
        </div>

        <p v-if="tError" class="text-xs text-red-600 bg-red-50 rounded-lg px-3 py-2">{{ tError }}</p>

        <div class="flex gap-2">
          <button @click="tPaso--" class="flex items-center gap-1 border border-gray-300 text-gray-600 rounded-xl px-4 py-3 text-sm font-semibold hover:bg-gray-50">
            <ChevronLeftIcon class="w-4 h-4" />Atrás
          </button>
          <button
            @click="tEnviar"
            :disabled="tEnviando || (!tEsVendedor && tProgramarActivo && !tProgramadoPara)"
            class="flex-1 flex items-center justify-center gap-2 bg-green-600 text-white rounded-xl py-3 text-sm font-bold hover:bg-green-700 disabled:opacity-50 transition-colors"
          >
            <ArchiveBoxArrowDownIcon class="w-4 h-4" />
            {{ tEnviando ? 'Enviando...' : (tEsVendedor ? 'Enviar solicitud' : (tProgramarActivo ? 'Programar traslado' : 'Confirmar traslado')) }}
          </button>
        </div>
      </div>
    </template>

    <!-- ═══════════════ TAB: HISTORIAL TRASLADOS ═══════════════ -->
    <template v-else-if="tabActivo === 'historial-traslados'">
      <div v-if="tCargandoHist" class="flex justify-center py-10">
        <IconoS class="w-6 h-6 text-blue-500" />
      </div>
      <div v-else-if="tHistorial.length === 0" class="text-center py-10 text-sm text-gray-400">
        No hay traslados registrados.
      </div>
      <div v-else class="rejilla">
        <div v-for="tr in tHistorial" :key="tr.id" class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
          <button
            @click="tDetalleAbierto[tr.id] = !tDetalleAbierto[tr.id]"
            class="w-full flex items-center justify-between px-4 py-3 text-left"
          >
            <div class="flex-1 min-w-0">
              <div class="flex items-center gap-2 flex-wrap">
                <p class="text-sm font-semibold text-gray-800">Traslado #{{ tr.id }}</p>
                <span class="text-xs text-gray-500">
                  {{ tr.tienda_origen?.nombre }} → {{ tr.tienda_destino?.nombre }}
                </span>
                <span v-if="tr.estado" :class="['px-2 py-0.5 rounded-full text-xs font-semibold', badgeEstadoTraslado(tr.estado)]">
                  {{ labelEstadoTraslado(tr.estado) }}
                </span>
              </div>
              <p class="text-xs text-gray-400 mt-0.5">
                <template v-if="tr.estado === 'programado' && tr.programado_para">
                  Programado para {{ fmtFecha(tr.programado_para) }} ·
                </template>
                <template v-else>
                  {{ fmtFecha(tr.created_at) }} ·
                </template>
                {{ tr.items?.length ?? 0 }} producto(s)
                <template v-if="tr.vendedor_validador?.nombre"> · Valida: {{ tr.vendedor_validador.nombre }}</template>
                <template v-else-if="tr.supervisor?.nombre"> · {{ tr.supervisor.nombre }}</template>
              </p>
            </div>
            <component :is="tDetalleAbierto[tr.id] ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-400 flex-shrink-0 ml-2" />
          </button>

          <Transition name="slide">
            <div v-if="tDetalleAbierto[tr.id]" class="border-t border-gray-100 px-4 pb-4 pt-3 space-y-2">
              <div v-for="item in tr.items" :key="item.id"
                class="flex items-center gap-2 bg-gray-50 rounded-lg px-2.5 py-1.5 text-xs">
                <span class="flex-1 text-gray-700 font-medium truncate">{{ item.producto?.nombre }}</span>
                <span class="text-gray-400 text-[10px]">{{ item.producto?.categoria }}</span>
                <span class="font-bold text-green-700 flex-shrink-0">× {{ item.cantidad }}</span>
              </div>
              <p v-if="tr.notas" class="text-xs text-gray-500 italic pt-1">Notas: "{{ tr.notas }}"</p>
            </div>
          </Transition>
        </div>
      </div>
    </template>

    <!-- ═══════════════ TAB: HISTORIAL SURTIDOS ═══════════════ -->
    <template v-else-if="tabActivo === 'historial'">
      <div v-if="cargandoHist" class="flex justify-center py-10">
        <IconoS class="w-6 h-6 text-blue-500" />
      </div>

      <div v-else-if="historial.length === 0" class="text-center py-10 text-sm text-gray-400">
        No hay surtidos registrados.
      </div>

      <div v-else class="rejilla">
        <div
          v-for="s in historial"
          :key="s.id"
          class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden"
        >
          <!-- Cabecera -->
          <div class="flex items-center gap-1 px-4 py-3">
            <button @click="toggleDetalle(s.id)" class="flex-1 min-w-0 text-left">
              <div class="flex items-center gap-2 flex-wrap">
                <p class="text-sm font-semibold text-gray-800">Surtido #{{ s.id }}</p>
                <span :class="['px-2 py-0.5 rounded-full text-xs font-semibold', badgeEstado(s.estado)]">
                  {{ labelEstado(s.estado) }}
                </span>
              </div>
              <p class="text-xs text-gray-400 mt-0.5">
                <template v-if="s.estado === 'programado' && s.programado_para">
                  Programado para {{ fmtFecha(s.programado_para) }} ·
                </template>
                <template v-else>
                  {{ fmtFecha(s.created_at) }} ·
                </template>
                {{ s.tiendas?.length ?? 0 }} tienda(s)
                <template v-if="s.supervisor?.nombre"> · envió {{ s.supervisor.nombre }}</template>
              </p>
            </button>
            <!-- La remisión completa. Si va a varias tiendas, dentro del
                 detalle hay una por tienda: es la que se imprime para cada
                 camión. -->
            <button
              v-if="puedeCancelar(s)"
              @click.stop="abrirCancelar(s)"
              class="text-xs font-semibold text-red-600 hover:text-red-700 px-2 py-1.5 flex-shrink-0"
            >
              Cancelar
            </button>
            <button
              @click.stop="pdfSurtido(s.id)"
              :disabled="generandoPdf !== null"
              class="flex items-center gap-1 text-xs font-semibold text-blue-600 hover:text-blue-700 disabled:opacity-40 px-2 py-1.5 flex-shrink-0"
              title="Remisión en PDF"
            >
              <IconoS v-if="generandoPdf === String(s.id)" class="w-3.5 h-3.5" />
              <DocumentArrowDownIcon v-else class="w-4 h-4" />
              PDF
            </button>
            <button @click="toggleDetalle(s.id)" class="flex-shrink-0 p-1">
              <component :is="detalleAbierto[s.id] ? ChevronUpIcon : ChevronDownIcon" class="w-4 h-4 text-gray-400" />
            </button>
          </div>

          <!-- Detalle expandible -->
          <Transition name="slide">
            <div v-if="detalleAbierto[s.id] && detalleData[s.id]" class="border-t border-gray-100 px-4 pb-4 pt-3 space-y-3">
              <div
                v-for="st in detalleData[s.id].tiendas"
                :key="st.id"
                class="rounded-lg border border-gray-100 overflow-hidden"
              >
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50">
                  <p class="text-xs font-semibold text-gray-700">{{ st.tienda?.nombre }}</p>
                  <div class="flex items-center gap-2">
                    <span class="text-xs text-gray-500">{{ st.vendedor_validador?.nombre }}</span>
                    <span :class="['px-1.5 py-0.5 rounded-full text-xs font-semibold', badgeEstadoTienda(st.estado)]">
                      {{ st.estado }}
                    </span>
                    <!-- La remisión de ESTA tienda: es la que se imprime y
                         viaja con su parte del envío. -->
                    <button
                      v-if="detalleData[s.id].tiendas.length > 1"
                      @click.stop="pdfSurtido(s.id, st.id)"
                      :disabled="generandoPdf !== null"
                      class="text-xs font-semibold text-blue-600 hover:text-blue-700 disabled:opacity-40"
                      title="Remisión de esta tienda"
                    >
                      <IconoS v-if="generandoPdf === `${s.id}-${st.id}`" class="w-3.5 h-3.5" />
                      <span v-else>PDF</span>
                    </button>
                  </div>
                </div>
                <div class="divide-y divide-gray-50">
                  <div v-for="item in st.items" :key="item.id" class="flex items-center gap-2 px-3 py-1.5 text-xs">
                    <span class="flex-1 text-gray-600 truncate">{{ item.producto?.nombre }}</span>
                    <!-- Lo que llegó de verdad, cuando ya se respondió: es la
                         única forma de ver desde acá que faltó algo. -->
                    <span
                      v-if="st.estado === 'aceptado' && (item.cantidad_aceptada ?? item.cantidad) < item.cantidad"
                      class="text-red-600 font-semibold"
                    >{{ item.cantidad_aceptada ?? 0 }} de</span>
                    <span class="font-bold text-gray-700">× {{ item.cantidad }}</span>
                  </div>
                </div>
                <p v-if="st.notas_vendedor && st.estado === 'rechazado'" class="px-3 pb-2 text-xs text-red-600 italic">
                  Motivo rechazo: "{{ st.notas_vendedor }}"
                </p>
                <p v-else-if="st.notas_vendedor && st.estado === 'aceptado'" class="px-3 pb-2 text-xs text-green-700 italic">
                  Nota de recepción: "{{ st.notas_vendedor }}"
                </p>
              </div>

              <p v-if="detalleData[s.id].motivo_cancelacion" class="text-xs text-gray-600">
                <span class="font-semibold">Cancelado</span>
                <template v-if="detalleData[s.id].cancelado_at"> el {{ fmtFecha(detalleData[s.id].cancelado_at) }}</template>:
                "{{ detalleData[s.id].motivo_cancelacion }}"
              </p>
              <p v-if="detalleData[s.id].notas" class="text-xs text-gray-500 italic">
                Notas: "{{ detalleData[s.id].notas }}"
              </p>
            </div>
          </Transition>
        </div>
      </div>
    </template>

  </div>

  <!-- ── Modal: cancelar surtido ── -->
  <Teleport to="body">
    <Transition name="fade">
      <div v-if="cancelando" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40" @click.self="cancelando = null">
        <div class="bg-white w-full max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl p-4 space-y-3">
          <div>
            <p class="text-sm font-bold text-gray-800">Cancelar surtido #{{ cancelando.id }}</p>
            <p class="text-xs text-gray-500 mt-1">
              Se cancela lo que las tiendas todavía no han recibido<template v-if="cancelando.estado === 'programado'"> y el envío programado ya no sale</template>.
              Lo que una tienda ya aceptó o rechazó se queda como está.
              <template v-if="cancelando.fuente_fabrica"> Lo apartado en la Reserva vuelve a quedar libre.</template>
            </p>
          </div>
          <textarea
            v-model="motivoCancelar"
            rows="3"
            maxlength="500"
            placeholder="¿Por qué se cancela?"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-500"
          />
          <p v-if="errCancelar" class="text-xs text-red-600">{{ errCancelar }}</p>
          <div class="flex gap-2">
            <button
              @click="cancelando = null"
              class="flex-1 border border-gray-300 text-gray-600 rounded-xl py-2.5 text-sm font-semibold hover:bg-gray-50"
            >Volver</button>
            <button
              @click="confirmarCancelar"
              :disabled="enviandoCancelar"
              class="flex-1 flex items-center justify-center gap-2 bg-red-600 text-white rounded-xl py-2.5 text-sm font-bold hover:bg-red-700 disabled:opacity-50"
            >
              <IconoS v-if="enviandoCancelar" class="w-4 h-4" />
              Cancelar surtido
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>

  <!-- ── Modal: picker variantes personalizadas fábrica ── -->
  <Transition name="fade">
    <div v-if="mostrarVCPicker" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-4">
      <div class="absolute inset-0 bg-black/40" @click="mostrarVCPicker = false" />
      <div class="relative bg-white rounded-2xl shadow-xl w-full max-w-md max-h-[80vh] flex flex-col overflow-hidden">

        <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
          <div class="min-w-0">
            <p class="text-sm font-bold text-gray-800">Variantes disponibles en fábrica <span class="font-normal text-gray-400">(opcional)</span></p>
            <p class="text-xs text-gray-400 truncate">{{ vcPickerProd?.nombre }}</p>
          </div>
          <button @click="mostrarVCPicker = false" class="text-gray-400 hover:text-gray-600 ml-3 flex-shrink-0">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="flex-1 overflow-y-auto px-4 py-3 space-y-4">
          <!-- Sin escoger variante: opcional, igual que en Inventario -->
          <div
            v-if="!vcPickerCargando"
            @click="toggleSinVariante(vcPickerProd)"
            :class="[
              'flex items-center gap-3 rounded-xl border px-3 py-2.5 cursor-pointer transition-colors',
              sinVarianteCant !== null ? 'border-indigo-400 bg-indigo-50' : 'border-gray-200 bg-white hover:bg-gray-50',
            ]"
          >
            <div :class="[
              'w-5 h-5 rounded border-2 flex items-center justify-center flex-shrink-0 transition-colors',
              sinVarianteCant !== null ? 'border-indigo-500 bg-indigo-500' : 'border-gray-300',
            ]">
              <CheckIcon v-if="sinVarianteCant !== null" class="w-3 h-3 text-white" />
            </div>
            <div class="flex-1 min-w-0">
              <p class="text-sm font-medium text-gray-800">Sin escoger variante</p>
              <p class="text-xs text-gray-500">
                Sale del stock general<template v-if="libreEnFabrica(vcPickerProd) !== null"> · {{ libreEnFabrica(vcPickerProd) }} libres en total</template>
              </p>
            </div>
            <div v-if="sinVarianteCant !== null" class="flex items-center gap-1 flex-shrink-0" @click.stop>
              <button
                @click="ajustarSinVariante(vcPickerProd, -1)"
                class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
              >−</button>
              <input
                v-numero="'entero'"
                v-model.number="sinVarianteCant"
                type="number"
                :min="1"
                :max="libreEnFabrica(vcPickerProd) ?? undefined"
                class="w-12 text-center rounded border border-gray-300 py-0.5 text-xs font-bold focus:outline-none focus:ring-1 focus:ring-indigo-500"
              />
              <button
                @click="ajustarSinVariante(vcPickerProd, 1)"
                class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
              >+</button>
            </div>
          </div>

          <div v-if="vcPickerCargando" class="flex justify-center py-8">
            <IconoS class="w-6 h-6 text-indigo-500" />
          </div>

          <div v-else-if="vcPickerGrupos.length === 0" class="text-center py-8 text-sm text-gray-400">
            No hay variantes con stock en fábrica. Puedes mandarlo sin escoger variante.
          </div>

          <template v-else>
            <div v-for="grupo in vcPickerGrupos" :key="grupo.tipo_variante_id" class="rejilla">
              <p class="col-span-full text-xs font-bold text-gray-500 uppercase tracking-wide">{{ grupo.tipo.nombre }}</p>
              <div
                v-for="item in grupo.items"
                :key="item.id"
                @click="vcPickerSelec[item.id] !== undefined ? (delete vcPickerSelec[item.id], vcPickerSelec = {...vcPickerSelec}) : (vcPickerSelec = {...vcPickerSelec, [item.id]: item.stock_disponible})"
                :class="[
                  'flex items-center gap-3 rounded-xl border px-3 py-2.5 cursor-pointer transition-colors',
                  vcPickerSelec[item.id] !== undefined
                    ? 'border-indigo-400 bg-indigo-50'
                    : 'border-gray-200 bg-white hover:bg-gray-50',
                ]"
              >
                <div :class="[
                  'w-5 h-5 rounded border-2 flex items-center justify-center flex-shrink-0 transition-colors',
                  vcPickerSelec[item.id] !== undefined ? 'border-indigo-500 bg-indigo-500' : 'border-gray-300',
                ]">
                  <CheckIcon v-if="vcPickerSelec[item.id] !== undefined" class="w-3 h-3 text-white" />
                </div>

                <div class="flex-1 min-w-0">
                  <p class="text-sm font-medium text-gray-800 truncate">{{ item.opcion_nombre }}</p>
                  <p class="text-xs text-indigo-600 font-semibold">{{ item.stock_disponible }} disponibles</p>
                </div>

                <div v-if="vcPickerSelec[item.id] !== undefined" class="flex items-center gap-1 flex-shrink-0" @click.stop>
                  <button
                    @click="vcPickerSelec[item.id] > 1 && vcPickerSelec[item.id]--"
                    class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
                  >−</button>
                  <input
                    v-numero="'entero'"
                    v-model.number="vcPickerSelec[item.id]"
                    type="number"
                    :min="1"
                    :max="item.stock_disponible"
                    class="w-12 text-center rounded border border-gray-300 py-0.5 text-xs font-bold focus:outline-none focus:ring-1 focus:ring-indigo-500"
                  />
                  <button
                    @click="vcPickerSelec[item.id] < item.stock_disponible && vcPickerSelec[item.id]++"
                    class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
                  >+</button>
                </div>
                <span v-else class="text-xs text-gray-300 flex-shrink-0">{{ item.stock_disponible }} disp.</span>
              </div>
            </div>
          </template>
        </div>

        <div class="px-4 py-3 border-t border-gray-100 flex gap-2">
          <button
            @click="mostrarVCPicker = false"
            class="flex-1 border border-gray-300 text-gray-600 rounded-xl py-2.5 text-sm font-semibold hover:bg-gray-50"
          >
            Cancelar
          </button>
          <button
            @click="confirmarVCPicker"
            :disabled="(Object.keys(vcPickerSelec).length + (sinVarianteCant !== null ? 1 : 0)) === 0"
            class="flex-1 bg-indigo-600 text-white rounded-xl py-2.5 text-sm font-bold hover:bg-indigo-700 disabled:opacity-50 transition-colors"
          >
            Agregar{{ (Object.keys(vcPickerSelec).length + (sinVarianteCant !== null ? 1 : 0)) > 0 ? ` (${(Object.keys(vcPickerSelec).length + (sinVarianteCant !== null ? 1 : 0))})` : '' }}
          </button>
        </div>

      </div>
    </div>
  </Transition>

  <!-- ── Modal: picker de variantes fábrica (tapizado) ── -->
  <Transition name="fade">
    <div v-if="mostrarVariantesFabrica" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-4">
      <!-- Backdrop -->
      <div class="absolute inset-0 bg-black/40" @click="mostrarVariantesFabrica = false" />

      <!-- Panel -->
      <div class="relative bg-white rounded-2xl shadow-xl w-full max-w-md max-h-[80vh] flex flex-col overflow-hidden">

        <!-- Header -->
        <div class="flex items-center justify-between px-4 py-3 border-b border-gray-100">
          <div class="min-w-0">
            <p class="text-sm font-bold text-gray-800">Variantes disponibles en fábrica <span class="font-normal text-gray-400">(opcional)</span></p>
            <p class="text-xs text-gray-400 truncate">{{ prodParaVariantes?.nombre }}</p>
          </div>
          <button @click="mostrarVariantesFabrica = false" class="text-gray-400 hover:text-gray-600 ml-3 flex-shrink-0">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <!-- Body -->
        <div class="flex-1 overflow-y-auto px-4 py-3 space-y-2">

          <!-- Sin escoger variante: opcional, igual que en Inventario -->
          <div
            v-if="!cargandoVariantesFab"
            @click="toggleSinVariante(prodParaVariantes)"
            :class="[
              'flex items-center gap-3 rounded-xl border px-3 py-2.5 cursor-pointer transition-colors',
              sinVarianteCant !== null ? 'border-purple-400 bg-purple-50' : 'border-gray-200 bg-white hover:bg-gray-50',
            ]"
          >
            <div :class="[
              'w-5 h-5 rounded border-2 flex items-center justify-center flex-shrink-0 transition-colors',
              sinVarianteCant !== null ? 'border-purple-500 bg-purple-500' : 'border-gray-300',
            ]">
              <CheckIcon v-if="sinVarianteCant !== null" class="w-3 h-3 text-white" />
            </div>
            <div class="flex-1 min-w-0">
              <p class="text-sm font-medium text-gray-800">Sin escoger variante</p>
              <p class="text-xs text-gray-500">
                Sale del stock general<template v-if="libreEnFabrica(prodParaVariantes) !== null"> · {{ libreEnFabrica(prodParaVariantes) }} libres en total</template>
              </p>
            </div>
            <div v-if="sinVarianteCant !== null" class="flex items-center gap-1 flex-shrink-0" @click.stop>
              <button
                @click="ajustarSinVariante(prodParaVariantes, -1)"
                class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
              >−</button>
              <input
                v-numero="'entero'"
                v-model.number="sinVarianteCant"
                type="number"
                :min="1"
                :max="libreEnFabrica(prodParaVariantes) ?? undefined"
                class="w-12 text-center rounded border border-gray-300 py-0.5 text-xs font-bold focus:outline-none focus:ring-1 focus:ring-purple-500"
              />
              <button
                @click="ajustarSinVariante(prodParaVariantes, 1)"
                class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
              >+</button>
            </div>
          </div>

          <!-- Cargando -->
          <div v-if="cargandoVariantesFab" class="flex justify-center py-8">
            <IconoS class="w-6 h-6 text-purple-500" />
          </div>

          <!-- Sin variantes con stock -->
          <div v-else-if="variantesFabrica.length === 0" class="text-center py-8 text-sm text-gray-400">
            No hay variantes con stock en fábrica. Puedes mandarlo sin escoger variante.
          </div>

          <!-- Lista de variantes -->
          <template v-else>
            <button
              @click="seleccionarTodasVariantesFab"
              class="text-xs text-purple-600 font-semibold hover:underline"
            >
              Seleccionar todas ({{ variantesFabrica.length }})
            </button>

            <div
              v-for="v in variantesFabrica"
              :key="v._config_id !== undefined ? 'cfg-' + v._config_id + '-v' + v.id : 'var-' + v.id"
              @click="toggleVarianteFab(v)"
              :class="[
                'flex items-center gap-3 rounded-xl border px-3 py-2.5 cursor-pointer transition-colors',
                selecVariantesFab[vKey(v)] !== undefined
                  ? 'border-purple-400 bg-purple-50'
                  : 'border-gray-200 bg-white hover:bg-gray-50',
              ]"
            >
              <!-- Checkbox visual -->
              <div :class="[
                'w-5 h-5 rounded border-2 flex items-center justify-center flex-shrink-0 transition-colors',
                selecVariantesFab[vKey(v)] !== undefined ? 'border-purple-500 bg-purple-500' : 'border-gray-300',
              ]">
                <CheckIcon v-if="selecVariantesFab[vKey(v)] !== undefined" class="w-3 h-3 text-white" />
              </div>

              <!-- Info variante -->
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-800 truncate">
                  <template v-if="v.medida">
                    {{ v.medida }}
                    <span v-if="v.precio_variante" class="text-blue-600 ml-1">— {{ pesos(v.precio_variante) }}</span>
                  </template>
                  <template v-else>
                    {{ [v.marca, v.marca_tela, v.nombre_color].filter(Boolean).join(' · ') || 'Sin especificación' }}<span v-if="v._config_label" class="text-indigo-600 font-semibold"> · {{ v._config_label }}</span>
                  </template>
                </p>
                <p class="text-xs text-purple-600 font-semibold">{{ v.stock_libre }} disponibles</p>
              </div>

              <!-- Ajuste de cantidad si está seleccionada -->
              <div v-if="selecVariantesFab[vKey(v)] !== undefined" class="flex items-center gap-1 flex-shrink-0" @click.stop>
                <button
                  @click="selecVariantesFab[vKey(v)] > 1 && selecVariantesFab[vKey(v)]--"
                  class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
                >−</button>
                <input
                  v-numero="'entero'"
                  v-model.number="selecVariantesFab[vKey(v)]"
                  type="number"
                  :min="1"
                  :max="v.stock_libre"
                  class="w-12 text-center rounded border border-gray-300 py-0.5 text-xs font-bold focus:outline-none focus:ring-1 focus:ring-purple-500"
                />
                <button
                  @click="selecVariantesFab[vKey(v)] < v.stock_libre && selecVariantesFab[vKey(v)]++ "
                  class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-sm hover:bg-gray-300"
                >+</button>
              </div>
              <span v-else class="text-xs text-gray-300 flex-shrink-0">{{ v.stock_libre }} disp.</span>
            </div>
          </template>
        </div>

        <!-- Footer -->
        <div class="px-4 py-3 border-t border-gray-100 flex gap-2">
          <button
            @click="mostrarVariantesFabrica = false"
            class="flex-1 border border-gray-300 text-gray-600 rounded-xl py-2.5 text-sm font-semibold hover:bg-gray-50"
          >
            Cancelar
          </button>
          <button
            @click="confirmarVariantesFab"
            :disabled="(Object.keys(selecVariantesFab).length + (sinVarianteCant !== null ? 1 : 0)) === 0"
            class="flex-1 bg-purple-600 text-white rounded-xl py-2.5 text-sm font-bold hover:bg-purple-700 disabled:opacity-50 transition-colors"
          >
            Agregar{{ (Object.keys(selecVariantesFab).length + (sinVarianteCant !== null ? 1 : 0)) > 0 ? ` (${(Object.keys(selecVariantesFab).length + (sinVarianteCant !== null ? 1 : 0))})` : '' }}
          </button>
        </div>

      </div>
    </div>
  </Transition>
  </div>
</template>

<style scoped>
.slide-enter-active, .slide-leave-active { transition: all 0.18s ease; }
.slide-enter-from, .slide-leave-to       { opacity: 0; transform: translateY(-5px); }
.fade-enter-active, .fade-leave-active   { transition: opacity 0.18s ease; }
.fade-enter-from, .fade-leave-to         { opacity: 0; }
</style>
