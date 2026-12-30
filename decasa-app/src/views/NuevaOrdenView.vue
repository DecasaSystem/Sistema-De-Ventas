<script setup>
import Buscador from '@/components/common/Buscador.vue'
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
// Las cifras de comisión de los textos salen de las reglas (Comisiones → Reglas).
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useReglasComision } from '@/composables/useReglasComision'
import { hoyBogota } from '@/utils/fechas'
import { divisor } from '@/utils/reglasComision'
const reglasCom = useReglasComision()
import IconoS from '@/components/common/IconoS.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import api from '@/api'
import { getVariantes } from '@/api/inventario'
import { getReservaInfo, getReservaStockLote } from '@/api/reserva'
import { updateCliente, verificarDuplicadoCliente } from '@/api/clientes'
import AvisosCliente from '@/components/clientes/AvisosCliente.vue'
import OrigenCliente from '@/components/clientes/OrigenCliente.vue'
import ClientesRepetidosLista from '@/components/clientes/ClientesRepetidosLista.vue'
import ClienteRepetidoHoja from '@/components/clientes/ClienteRepetidoHoja.vue'
import { digitoVerificacion } from '@/utils/revisarCliente'
import { SPECS_TEMPLATES, resolverCategoria, camposParaModo, specsToDescripcion, extraerDimensiones } from '@/constants/specsConfig'
import { useTelas } from '@/composables/useTelas'
import TelaPicker from '@/components/ordenes/TelaPicker.vue'
import ResumenOrdenModal from '@/components/ordenes/ResumenOrdenModal.vue'
import SaldoAFavorAnticipo from '@/components/ordenes/SaldoAFavorAnticipo.vue'
import { cloudinaryOpt, esUrlDePdf } from '@/utils/cloudinary'
import { esVideo, miniatura } from '@/utils/video'
import AgregarVideo from '@/components/common/AgregarVideo.vue'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import { useVisorFoto } from '@/composables/useVisorFoto'
import { comprimirImagen, comprimirAlTomar, fotoSigueAhi, errorFotoPerdida, esPdf, nombreParaSubir } from '@/utils/comprimirImagen'
import { useBorradorLocal } from '@/composables/useBorradorLocal'
import { piezasPorJuego, piezasDeOpcion, enJuegos, precioPieza } from '@/utils/juegos'
import { pctDeMonto, montoDePct, formatPct } from '@/utils/descuentos'
import { getPromocionesVigentes } from '@/api/promociones'
import { promoParaItem, rebajaDePromo, promosDelProducto, textoRebaja, textoHasta, textoAlcance } from '@/utils/promociones'
import { avisarAlTestigo } from '@/utils/testigoPrecios'
import { ArrowPathIcon, SparklesIcon, XMarkIcon } from '@heroicons/vue/24/solid'
import { ArrowPathIcon as ArrowPathOutlineIcon, PhotoIcon, UserGroupIcon, BuildingStorefrontIcon, ArrowPathIcon as ConvertIcon, ExclamationTriangleIcon, PencilIcon, MapPinIcon, SwatchIcon, TruckIcon, CurrencyDollarIcon, PlusIcon, GiftIcon, ChevronDownIcon, PlayIcon } from '@heroicons/vue/24/outline'
import { getReceptores, crearConsulta } from '@/api/consultas'
import FirmaCanvas from '@/components/FirmaCanvas.vue'
import AnexoFirma from '@/components/anexo/AnexoFirma.vue'
import { useTextosNegocio, cargarTextosNegocio, rellenar, datosEmpresa, FABRICA } from '@/utils/textosNegocio'
import { specsParaCliente, soloHttps, tipoParaCliente, tipoDeItemCarrito, trabajoTexto } from '@/utils/resumenParaFirma'
import { crearAnexo, getAnexo, anexoEnCurso, getAnexoPublico, firmarAnexo, enviarAnexoEmail, pdfAnexo, anularAnexo, pdfDeclaracion, anexosSinOrden, crearOrdenDeAnexo, cambiarCrearAlFirmar } from '@/api/anexos'
import FichaEspecialEditor from '@/components/anexo/FichaEspecialEditor.vue'
import { useAjustesDeclaracion, aplicaDeclaracion, limpiarFicha, faltaEnFicha } from '@/utils/declaracionEspeciales'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { describirTrabajo, trabajosParaFormulario } from '@/utils/trabajosRestauracion'
import BocetoCanvas from '@/components/BocetoCanvas.vue'
import DireccionColombia from '@/components/DireccionColombia.vue'
import AvisosCotizacion from '@/components/cotizaciones/AvisosCotizacion.vue'
import CampoOpciones from '@/components/common/CampoOpciones.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import FechaSugeridaTaller from '@/components/common/FechaSugeridaTaller.vue'
import { confirmar } from '@/composables/useConfirmar'
import { fechaCorta as fechaCortaCal } from '@/utils/calendario'
import { useTelaFotos } from '@/composables/useTelaFotos'
import { modoDocumento, modoEspecificacion } from '@/utils/soloNumeros'

const router = useRouter()
const route  = useRoute()
const auth   = useAuthStore()
const toast  = useToast()

// ── Modo cotización ───────────────────────────────────────────────────────────
// El cliente solo pregunta cuánto le sale: no hay firma, anticipo, anexo ni
// comprobante, el cliente es opcional y no se toca inventario.
const modoCotizacion = computed(() => route.query.modo === 'cotizacion')

// Seguir un borrador: esta misma pantalla con lo que se había guardado, y al
// crear se confirma ese borrador por la misma puerta que una orden nueva
// (stock, descuentos, firma, anticipo, producción, avisos). Ver
// cargarBorradorServidor().
// Una cotización que se pasa a orden se carga igual que un borrador (misma
// fila, mismos ítems) y se crea por la misma puerta, con todo lo de una venta.
const cotizacionOrigenId = Number(route.query.cotizacion) || null
const borradorId = Number(route.query.borrador) || cotizacionOrigenId || null
const cargandoBorradorServidor = ref(!!borradorId)
const borradorServidor = ref(null)   // { id, cliente } para el encabezado
// Ya se le pidió el precio al taller cuando se guardó: no se pide otra vez.
const consultaYaPedida = ref(false)

// ── Orden con descuento especial (serie FV2) ─────────────────────────────────────────────
// Venta a allegados de los dueños: numeración propia FV2-N, no gasta consecutivo
// normal, pero cuenta como venta y genera comisión igual que cualquier otra.
const esFv2       = ref(false)
// FV2 a la que no se le quita el IVA en la comisión. Solo le aparece a quien
// tiene el permiso en Trabajadores.
const fv2SinIva   = ref(false)
const motivoSerie = ref('')

// Contacto suelto cuando no se elige un cliente formal
const contactoNombre   = ref('')
const contactoTelefono = ref('')
const contactoEmail    = ref('')
// Los días por defecto se cambian en Gestión → Documentos → Cotización. Solo
// se ponen si el vendedor no ha escogido otros (ni vienen de un respaldo).
const textosNegocio    = useTextosNegocio()
const diasVigencia     = ref(textosNegocio.cotizacion.dias_vigencia)
let vigenciaTocada = false
cargarTextosNegocio().then(t => {
  if (!vigenciaTocada && diasVigencia.value === FABRICA.cotizacion.dias_vigencia) diasVigencia.value = t.cotizacion.dias_vigencia
})
// Las opciones de siempre, más la de Gestión si es otra.
const opcionesVigencia = computed(() =>
  [...new Set([8, 15, 30, 60, Number(textosNegocio.cotizacion.dias_vigencia), Number(diasVigencia.value)])]
    .filter(n => n > 0).sort((a, b) => a - b))

// ── Pasos ─────────────────────────────────────────────────────────────────────
const step = ref(1)

// ── Tiendas ───────────────────────────────────────────────────────────────────
const tiendas = ref([])

// Telas con metros disponibles (para filtrar el picker en fabricar bajo pedido)
const { cargarTelas, marcasConStock } = useTelas()
const categoriasInteresOpts = ref([])

onMounted(async () => {
  const [{ data: tiendasData }, , { data: catData }] = await Promise.all([
    api.get('/tiendas'),
    cargarTelas(),
    api.get('/productos/categorias').catch(() => ({ data: [] })),
  ])
  categoriasInteresOpts.value = catData.filter(c => c)
  tiendas.value = tiendasData
})

// Las fotos de tela las carga y las muestra TelaPicker; aquí solo se precalienta
// la caché para que el selector abra con las miniaturas ya listas.
const { cargarFotosTela } = useTelaFotos()
cargarFotosTela()

// ── Paso 1: Cliente ───────────────────────────────────────────────────────────
const clienteQuery     = ref('')
const clienteResultados = ref([])
const clienteSeleccionado = ref(null)
const buscandoCliente   = ref(false)
const modoNuevoCliente  = ref(false)
const nuevoCliente = ref({ nombre: '', cedula: '', telefono: '', email: '', direccion: '', tipo: 'oficial', categorias_interes: [], notas_interes: '', tipo_persona: 'natural', tipo_documento: 'CC', dv: '', origen: '' })
const creandoCliente = ref(false)
const errCliente = ref('')

// ── Aviso de cliente repetido ────────────────────────────────────────────────
// Mientras se llena el formulario se consulta si ya existe alguien con esos
// datos, y al Guardar se revisa otra vez: si aparece alguien, no se crea hasta
// que la persona escoja el que ya está o confirme que es otro (usuario,
// 2026-12-15). El aviso solo, sin la parada en Guardar, se pasaba de largo.
const posiblesDuplicados = ref([])
const repetidosAlGuardar = ref([])   // con algo adentro, la hoja está abierta
let dupTimer = null
let pedidoDup = 0

/** Los que se parecen a lo escrito, o [] si todavía no dice nada. */
async function buscarRepetidos() {
  const c = nuevoCliente.value
  const params = {
    nombre:   (c.nombre   || '').trim(),
    cedula:   (c.cedula   || '').trim(),
    telefono: (c.telefono || '').trim(),
    email:    (c.email    || '').trim(),
  }
  const digitos = (v) => v.replace(/\D/g, '').length
  // Un nombre a medio escribir no dice nada; los identificadores sí
  const vale = digitos(params.cedula) >= 5 || digitos(params.telefono) >= 7 ||
               params.email.includes('@') || params.nombre.length >= 6
  if (!vale) return []
  // silencioso: no debe encender la S, se escribe mientras tanto. Con mala señal
  // se suelta a los 8 s: revisar no puede dejar el Guardar esperando.
  const { data } = await verificarDuplicadoCliente(params, { silencioso: true, timeout: 8000 })
  return Array.isArray(data) ? data : []
}

watch(
  () => [nuevoCliente.value.nombre, nuevoCliente.value.cedula,
         nuevoCliente.value.telefono, nuevoCliente.value.email],
  () => {
    clearTimeout(dupTimer)
    const pedido = ++pedidoDup   // la respuesta de lo que ya se borró no cuenta
    dupTimer = setTimeout(async () => {
      const lista = await buscarRepetidos().catch(() => [])
      if (pedido === pedidoDup) posiblesDuplicados.value = lista
    }, 400)
  }
)

function cerrarNuevoCliente() {
  modoNuevoCliente.value   = false
  posiblesDuplicados.value = []
  repetidosAlGuardar.value = []
  nuevoCliente.value = { nombre: '', cedula: '', telefono: '', email: '', direccion: '', tipo: 'oficial', categorias_interes: [], notas_interes: '', tipo_persona: 'natural', tipo_documento: 'CC', dv: '' }
}

/** Usar el cliente que ya existía en vez de crear uno repetido. */
async function usarClienteExistente(c) {
  const escrito = { ...nuevoCliente.value }
  seleccionarCliente(c)
  cerrarNuevoCliente()
  // Lo que se alcanzó a escribir y a la ficha le falta no se pierde: queda
  // puesto en "Completar datos" (los datos que ya tenía no se tocan).
  await nextTick()
  for (const k of ['cedula', 'telefono', 'email', 'direccion']) {
    if (!formCompletarCliente.value[k] && escrito[k]?.trim()) formCompletarCliente.value[k] = escrito[k].trim()
  }
}

// Completar datos de interesado antes de continuar
const formCompletarCliente = ref({ nombre: '', cedula: '', telefono: '', email: '', direccion: '' })
const guardandoCompletarCliente = ref(false)
const errCompletarCliente       = ref('')

// Un cliente requiere completar si es interesado O le falta algún campo obligatorio
const clienteRequiereCompletar = computed(() => {
  const c = clienteSeleccionado.value
  if (!c) return false
  return c.tipo === 'interesado' || !c.cedula || !c.telefono || !c.direccion
})

watch(clienteSeleccionado, (c) => {
  if (c) {
    formCompletarCliente.value = {
      nombre:    c.nombre    || '',
      cedula:    c.cedula    || '',
      telefono:  c.telefono  || '',
      email:     c.email     || '',
      direccion: c.direccion || '',
    }
    errCompletarCliente.value = ''
  }
})

/**
 * Los avisos de datos mal escritos (utils/revisarCliente.js, la misma regla
 * que revisa al facturar). En el formulario el arreglo solo llena los campos;
 * en un cliente ya guardado se guarda de una vez.
 */
function esEmpresa(c) {
  return c?.tipo_persona === 'juridica' || c?.tipo_documento === 'NIT'
}
function ponerTipoCliente(empresa) {
  Object.assign(nuevoCliente.value, empresa
    ? { tipo_persona: 'juridica', tipo_documento: 'NIT' }
    : { tipo_persona: 'natural', tipo_documento: 'CC', dv: '', origen: '' })
}
const dvNuevoCliente = computed(() => {
  const d = String(nuevoCliente.value.cedula || '').replace(/\D/g, '')
  return esEmpresa(nuevoCliente.value) && d.length >= 6 ? String(digitoVerificacion(d)) : ''
})
function arreglarNuevoCliente(a) {
  Object.assign(nuevoCliente.value, a.arreglo.campos)
}
function arreglarCompletarCliente(a) {
  Object.assign(formCompletarCliente.value, a.arreglo.campos)
}
const corrigiendoCliente = ref('')
async function arreglarClienteSeleccionado(a) {
  const c = clienteSeleccionado.value
  if (!c?.id) return
  corrigiendoCliente.value = a.codigo
  try {
    const { data } = await updateCliente(c.id, a.arreglo.campos)
    clienteSeleccionado.value = { ...c, ...a.arreglo.campos, ...(data ?? {}) }
    toast.success('Cliente corregido: ' + a.arreglo.texto)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo corregir el cliente')
  } finally {
    corrigiendoCliente.value = ''
  }
}

async function completarYConvertirCliente() {
  errCompletarCliente.value = ''
  const f = formCompletarCliente.value
  if (!f.nombre.trim())    { errCompletarCliente.value = 'El nombre es obligatorio.';    return }
  if (!f.cedula.trim())    { errCompletarCliente.value = 'La cédula es obligatoria.';    return }
  if (!f.telefono.trim())  { errCompletarCliente.value = 'El teléfono es obligatorio.';  return }
  if (!f.direccion.trim()) { errCompletarCliente.value = 'La dirección es obligatoria.'; return }

  guardandoCompletarCliente.value = true
  try {
    const payload = {
      tipo:      'oficial',
      nombre:    f.nombre.trim(),
      cedula:    f.cedula.trim(),
      telefono:  f.telefono.trim(),
      email:     f.email.trim() || null,
      direccion: f.direccion.trim(),
      // Lo que se corrigió con un aviso (empresa con NIT, su dígito).
      ...Object.fromEntries(['tipo_documento', 'tipo_persona', 'dv'].filter(k => f[k]).map(k => [k, f[k]])),
    }
    await updateCliente(clienteSeleccionado.value.id, payload)
    clienteSeleccionado.value = { ...clienteSeleccionado.value, ...payload }
  } catch (e) {
    errCompletarCliente.value = e.response?.data?.message ?? 'Error al actualizar el cliente'
  } finally {
    guardandoCompletarCliente.value = false
  }
}

let _clienteDebounce = null
let pedidoCliente = 0
async function buscarCliente() {
  if (!clienteQuery.value.trim()) { clienteResultados.value = []; return }
  const mio = ++pedidoCliente
  buscandoCliente.value = true
  try {
    const { data } = await api.get('/clientes', { params: { search: clienteQuery.value } })
    if (mio !== pedidoCliente || clienteSeleccionado.value) return
    clienteResultados.value = data.data ?? []
  } finally {
    if (mio === pedidoCliente) buscandoCliente.value = false
  }
}

function onClienteInput() {
  clienteResultados.value = []
  clearTimeout(_clienteDebounce)
  if (clienteQuery.value.trim().length < 2) return
  _clienteDebounce = setTimeout(buscarCliente, 300)
}

function seleccionarCliente(c) {
  clienteSeleccionado.value = c
  clienteResultados.value = []
  clienteQuery.value = c.nombre
}

function toggleCatInteresNuevo(cat) {
  const arr = nuevoCliente.value.categorias_interes
  const idx = arr.indexOf(cat)
  idx === -1 ? arr.push(cat) : arr.splice(idx, 1)
}

/**
 * Abre el formulario de cliente nuevo, aprovechando lo que ya se haya escrito
 * en el buscador. Si son puros números es un teléfono o una cédula, no un
 * nombre: se coloca en el campo que corresponde en vez de dejarlo de nombre.
 */
function abrirNuevoCliente() {
  const escrito = clienteQuery.value.trim()
  const soloDigitos = escrito.replace(/\D/g, '')

  if (escrito && soloDigitos.length === escrito.length && soloDigitos.length >= 6) {
    // Los celulares en Colombia son 10 dígitos y empiezan por 3. Una cédula
    // también puede tener 10, así que el primer dígito es lo que los separa.
    if (soloDigitos.length === 10 && soloDigitos.startsWith('3')) {
      nuevoCliente.value.telefono = soloDigitos
    } else {
      nuevoCliente.value.cedula = soloDigitos
    }
  } else if (escrito) {
    nuevoCliente.value.nombre = escrito
  }

  clienteResultados.value = []
  modoNuevoCliente.value  = true
}

function nuevoClienteValido() {
  const c = nuevoCliente.value
  // Cómo nos conoció: obligatorio en todo cliente nuevo (embudo, usuario 2026-12-23).
  if (!c.origen) return false
  if (c.tipo === 'interesado') return true  // lo demás es opcional para interesado
  // Oficial: todos los campos requeridos
  return c.nombre.trim() && c.cedula.trim() && c.telefono.trim() && c.direccion.trim()
}

async function crearCliente({ esOtro = false } = {}) {
  if (creandoCliente.value) return
  errCliente.value = ''
  const c = nuevoCliente.value
  if (c.tipo === 'oficial') {
    if (!c.nombre.trim())    { errCliente.value = 'El nombre es obligatorio.';    return }
    if (!c.cedula.trim())    { errCliente.value = 'La cédula es obligatoria.';    return }
    if (!c.telefono.trim())  { errCliente.value = 'El teléfono es obligatorio.';  return }
    if (!c.direccion.trim()) { errCliente.value = 'La dirección es obligatoria.'; return }
  }
  if (!c.origen) { errCliente.value = 'Escoge cómo nos conoció.'; return }
  repetidosAlGuardar.value = []
  creandoCliente.value = true
  try {
    if (!esOtro) {
      // Si la revisión falla (sin red), no se frena la venta: se guarda igual.
      const repetidos = await buscarRepetidos().catch(() => [])
      if (repetidos.length) {
        repetidosAlGuardar.value = repetidos
        return
      }
    }
    // Persona o empresa (NIT) va con el cliente para no corregirlo al facturar;
    // sin documento no se manda (un interesado puede no tenerlo todavía).
    const payload = { ...nuevoCliente.value }
    if (!String(payload.cedula || '').trim()) { delete payload.tipo_documento; delete payload.dv }
    if (payload.tipo_documento !== 'NIT') delete payload.dv
    const { data } = await api.post('/clientes', payload)
    seleccionarCliente(data)
    cerrarNuevoCliente()
  } catch (e) {
    errCliente.value = e.response?.data?.message ?? 'Error al crear cliente'
  } finally {
    creandoCliente.value = false
  }
}


// ── Paso 1: Tienda + Canal ────────────────────────────────────────────────────
const tiendaId = ref(auth.usuario?.tienda_default_id ?? '')
const canal = ref('fisica')

// Promociones que corren hoy en la tienda de la venta (Inventario →
// Promociones). Cuenta la tienda donde se vende, no de dónde sale el mueble.
// Si la consulta falla se vende a precio de lista: el vendedor todavía puede
// poner el descuento a mano.
const promocionesVigentes = ref([])
let pedidoPromos = 0
watch(tiendaId, async (id) => {
  const este = ++pedidoPromos
  if (!id) { promocionesVigentes.value = []; return }
  try {
    const { data } = await getPromocionesVigentes(id)
    if (este === pedidoPromos) promocionesVigentes.value = data ?? []
  } catch {
    if (este === pedidoPromos) promocionesVigentes.value = []
  }
}, { immediate: true })

/** La promoción que le toca a esa línea, o null. */
function promoDe(item) {
  // La tienda de la venta: de ahí sale la línea si no dice otra (la pieza puntual lo mira).
  return promoParaItem(promocionesVigentes.value, item, tiendaId.value)
}

const canalesopts = [
  { value: 'fisica',     label: 'Física' },
  { value: 'whatsapp',   label: 'WhatsApp' },
  { value: 'instagram',  label: 'Instagram' },
  { value: 'facebook',   label: 'Facebook' },
  { value: 'pagina',     label: 'Página web' },
  { value: 'otro',       label: 'Otro' },
]

const tiendaVirtualId = computed(() => tiendas.value.find(t => t.nombre === 'Tienda Virtual')?.id ?? null)

// Al cambiar canal por uno digital (whatsapp/ig/fb/...) se asigna Tienda
// Virtual SOLO si el usuario no tiene una tienda propia asignada — un
// vendedor de una tienda real (ej. Circunvalar) sigue contando para su
// tienda aunque venda por WhatsApp; si no, la venta y su numeración
// quedaban mal atribuidas a Tienda Virtual.
watch(canal, (nuevoCanal) => {
  const virtualId = tiendaVirtualId.value
  const propiaId  = auth.usuario?.tienda_default_id ?? null
  if (nuevoCanal !== 'fisica') {
    tiendaId.value = propiaId ?? virtualId ?? tiendaId.value
  } else {
    tiendaId.value = propiaId ?? (tiendas.value.find(t => !t.es_fabrica && t.nombre !== 'Tienda Virtual')?.id ?? '')
  }
})

// Si las tiendas cargan después de que el usuario ya cambió el canal
watch(tiendaVirtualId, (id) => {
  // Al seguir un borrador la tienda es la suya: si las tiendas llegan después
  // que el borrador, esto la cambiaba por Tienda Virtual.
  if (borradorId) return
  if (id && canal.value !== 'fisica' && !auth.usuario?.tienda_default_id) tiendaId.value = id
})

function paso1Valido() {
  // En una cotización el cliente es opcional: puede que solo esté preguntando.
  if (modoCotizacion.value) return tiendaId.value && canal.value
  return clienteSeleccionado.value && tiendaId.value && canal.value
}

// ── Tipo de orden ─────────────────────────────────────────────────────────────
// Ya no se elige: se deduce del carrito. Una orden es 'restauracion' solo si
// TODO lo que lleva son muebles del cliente; si además hay algo de catálogo es
// una venta que incluye restauración. El módulo de Restauración no depende de
// esta etiqueta — busca por los ítems marcados.
const mostrarFormRestauracion = ref(false)

const tipoOrden = computed(() =>
  items.value.length && items.value.every(i => i._es_restauracion)
    ? 'restauracion'
    : 'venta'
)

// ── Paso 2: Productos / Carrito ───────────────────────────────────────────────
const productoQuery = ref('')
const productoResultados = ref([])
const buscandoProducto = ref(false)
const items = ref([])
// El carrito se muestra con el último agregado arriba: los de antes casi
// siempre ya están acomodados, y con muchos había que bajar hasta el fondo
// cada vez. Solo es la vista: la orden, su PDF y el "ÍTEM #" siguen en el
// orden en que se agregaron, e `idx` es la posición real en `items`.
const carritoAlReves = computed(() =>
  items.value.map((item, idx) => ({ item, idx })).reverse()
)
// De qué tienda sale el producto. Un independiente no tiene stock propio: su
// sede es solo administrativa, así que siempre saca de una tienda real.
const tiendaBusqueda = ref(auth.isIndependiente ? '' : (auth.usuario?.tienda_default_id ?? ''))

/** Tiendas de las que se puede sacar producto (la sede administrativa no). */
const tiendasConStock = computed(() => tiendas.value.filter(t => !t.es_independientes))

// Cuando cargan las tiendas, al independiente se le preselecciona una real
watch(tiendasConStock, (lista) => {
  if (auth.isIndependiente && ! tiendaBusqueda.value && lista.length) {
    tiendaBusqueda.value = lista.find(t => !t.es_fabrica && t.nombre !== 'Tienda Virtual')?.id ?? lista[0].id
  }
}, { immediate: true })

// Formulario para restauraciones. Los trabajos se marcan de la lista de
// Gestión → Ajustes, cada uno con su cantidad, y `descripcion_trabajo` queda
// como el espacio de notas; al agregar el mueble se juntan en un solo texto
// (utils/trabajosRestauracion.js).
const ajustesRest = useAjustesSistema()
const nuevoRestauracionItem = () => ({
  nombre_mueble: '', descripcion_trabajo: '', cantidad: 1, precio_unitario: 0, foto_blob: null, foto_preview: null,
  _retapizar: false, _telaSelections: {},
  trabajos: trabajosParaFormulario(ajustesRest.value.trabajos_restauracion),
})
const restauracionItem = ref(nuevoRestauracionItem())
const restauracionCalc = ref({ calculando: false, resultado: null, mostrar: false })
const trabajoPropio = ref('')

// La lista llega después de abrir la pantalla (o la cambió un supervisor):
// se agregan los que falten sin tocar lo que ya se marcó.
watch(() => ajustesRest.value.trabajos_restauracion, (nombres) => {
  const f = restauracionItem.value
  f.trabajos ??= []
  for (const n of nombres ?? []) {
    if (!f.trabajos.some(t => t.nombre.toLowerCase() === n.toLowerCase())) {
      f.trabajos.push({ nombre: n, marcado: false, cantidad: f.cantidad || 1, propio: false })
    }
  }
}, { immediate: true })

// Ningún trabajo puede ser para más unidades de las que trae el cliente; si
// sube la cantidad, los marcados con el total suben con ella.
watch(() => restauracionItem.value.cantidad, (nueva, vieja) => {
  const n = Math.max(1, Math.floor(Number(nueva) || 1))
  for (const t of restauracionItem.value.trabajos ?? []) {
    if (t.cantidad > n || t.cantidad === vieja) t.cantidad = n
  }
})

function marcarTrabajo(t) {
  t.marcado = !t.marcado
  if (t.marcado) t.cantidad = Math.max(1, Math.floor(Number(restauracionItem.value.cantidad) || 1))
}

function agregarTrabajoPropio() {
  const nombre = trabajoPropio.value.trim()
  if (!nombre) return
  const f = restauracionItem.value
  f.trabajos ??= []
  const ya = f.trabajos.find(t => t.nombre.toLowerCase() === nombre.toLowerCase())
  if (ya) { if (!ya.marcado) marcarTrabajo(ya) }
  else f.trabajos.push({ nombre, marcado: true, cantidad: Math.max(1, Math.floor(Number(f.cantidad) || 1)), propio: true })
  trabajoPropio.value = ''
}

function quitarTrabajoPropio(i) {
  restauracionItem.value.trabajos.splice(i, 1)
}

/** Lo que hay que hacerle, ya junto: trabajos con su cantidad + notas. */
const trabajoRestauracionTexto = computed(() => {
  const f = restauracionItem.value
  return describirTrabajo(f.trabajos, f.descripcion_trabajo, f.cantidad)
})

async function onFotoRestauracionForm(event) {
  const original = event.target.files[0]
  if (!original) return
  const file = await comprimirAlTomar(original)
  if (restauracionItem.value.foto_preview) URL.revokeObjectURL(restauracionItem.value.foto_preview)
  restauracionItem.value.foto_blob    = file
  restauracionItem.value.foto_preview = URL.createObjectURL(file)
}

function limpiarTelaRestauracion() {
  restauracionItem.value._telaSelections = {}
}

function quitarFotoRestauracionForm() {
  if (restauracionItem.value.foto_preview) URL.revokeObjectURL(restauracionItem.value.foto_preview)
  restauracionItem.value.foto_blob    = null
  restauracionItem.value.foto_preview = null
}

async function calcularRestauracionForm() {
  const f = restauracionItem.value
  if (!f.nombre_mueble.trim()) return
  restauracionCalc.value.calculando = true
  restauracionCalc.value.resultado  = null
  try {
    // Subir foto si hay una seleccionada
    let boceto_url = null
    if (f.foto_blob) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(f.foto_blob), 'restauracion.jpg')
      fd.append('folder', 'bocetos')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      boceto_url = up.url
    }
    const { data } = await api.post('/calcular-precio-item', {
      es_restauracion: true,
      nombre:     f.nombre_mueble.trim(),
      trabajo:    trabajoRestauracionTexto.value || undefined,
      cantidad:   f.cantidad,
      boceto_url: boceto_url || undefined,
    })
    restauracionCalc.value.resultado = data
  } catch {
    toast.error('No se pudo calcular el precio. Intenta de nuevo.')
  } finally {
    restauracionCalc.value.calculando = false
  }
}

function aplicarPrecioRestauracion(precio) {
  restauracionItem.value.precio_unitario = precio
  restauracionCalc.value.mostrar = false
  restauracionCalc.value.resultado = null
}

function agregarItemRestauracion() {
  const f = restauracionItem.value
  if (!f.nombre_mueble.trim()) return
  restauracionCalc.value = { calculando: false, resultado: null, mostrar: false }
  const trabajo   = trabajoRestauracionTexto.value
  const specsBase = trabajo ? { descripcion_trabajo: trabajo } : {}
  if (f._retapizar) specsBase.retapizar = true
  items.value.push({
    producto_id: null,
    variante_id: null,
    tienda_origen_id: null,
    nombre: f.nombre_mueble.trim(),
    nombre_custom: f.nombre_mueble.trim(),
    categoria: 'Restauración',
    categoria_custom: 'Restauración',
    variante_label: null,
    stock_libre: null,
    personalizable: false,
    cantidad: f.cantidad,
    precio_unitario: f.precio_unitario,
    es_personalizado: true,
    _es_restauracion: true,   // mueble que trae el cliente, no sale de inventario
    specs: specsBase,
    specs_notas: '',
    tienda_origen: null,
    fecha_entrega_prometida: null,
    boceto_blobs:    f.foto_blob    ? [f.foto_blob]    : [],
    boceto_urls:     f.foto_blob    ? ['']             : [],
    boceto_previews: f.foto_preview ? [f.foto_preview] : [],
    _cotizarPrecio:      false,   // se activa a mano si hay que consultarlo
    _mostrarCalculadora: false,
    _calculandoPrecio:   false,
    _precioCalc:         null,
    _precioReferencia:   null,
    _telaSelections:     f._retapizar ? { ...f._telaSelections } : {},
  })
  restauracionItem.value = nuevoRestauracionItem()
  trabajoPropio.value = ''
}

// Producto no catalogado
const modoProductoCustom = ref(false)
// `unico` = el mueble ya está hecho y solo hay uno. No está en el catálogo
// —no paga meterlo, porque no se va a fabricar más— pero tampoco va al taller.
const productoCustomForm = ref({ nombre: '', categoria: '', precio_unitario: 0, cantidad: 1, unico: false, fotos: [] })

// Fotos desde el formulario mismo: el mueble único ya existe y lo natural es
// tomarle la foto al describirlo. Pasan al carrito como las del ítem.
async function onFotosProductoCustom(event) {
  for (const original of Array.from(event.target.files ?? [])) {
    const file = await comprimirAlTomar(original)
    productoCustomForm.value.fotos.push({ blob: file, preview: URL.createObjectURL(file) })
  }
  event.target.value = ''
}

function quitarFotoProductoCustom(idx) {
  const [f] = productoCustomForm.value.fotos.splice(idx, 1)
  if (f?.blob) URL.revokeObjectURL(f.preview)
}

// Muebles únicos que ya se vendieron: de un modelo que no se vuelve a hacer
// pueden quedar varias piezas en distintas tiendas, y al vender otra se
// escoge de la lista en vez de escribirlo de nuevo.
const unicosSugeridos = ref([])
const mostrarUnicos   = ref(false)
let _unicosTimer = null
function buscarUnicos() {
  clearTimeout(_unicosTimer)
  if (!productoCustomForm.value.unico) { unicosSugeridos.value = []; return }
  _unicosTimer = setTimeout(async () => {
    try {
      const { data } = await api.get('/productos/unicos', { params: { q: productoCustomForm.value.nombre.trim() } })
      unicosSugeridos.value = data
    } catch { unicosSugeridos.value = [] }
  }, 250)
}
watch(() => productoCustomForm.value.unico, (si) => { if (si) buscarUnicos(); else unicosSugeridos.value = [] })

function ocultarUnicos() {
  setTimeout(() => { mostrarUnicos.value = false }, 150)
}

function elegirUnico(u) {
  const f = productoCustomForm.value
  f.nombre    = u.nombre
  f.categoria = u.categoria ?? ''
  f.precio_unitario = u.precio_unitario || 0
  // Sus fotos ya están subidas: van por url, sin volver a subirlas.
  if (!f.fotos.length) f.fotos = (u.fotos ?? []).map(url => ({ blob: null, url, preview: url }))
  mostrarUnicos.value = false
}

function cancelarProductoCustom() {
  productoCustomForm.value.fotos.forEach(f => { if (f.blob) URL.revokeObjectURL(f.preview) })
  productoCustomForm.value = { nombre: '', categoria: '', precio_unitario: 0, cantidad: 1, unico: false, fotos: [] }
  modoProductoCustom.value = false
}

// ── Crear producto nuevo desde la orden ───────────────────────────────────────
const busquedaHecha        = ref(false)
const mostrarCrearProducto = ref(false)
const crearProductoForm    = ref({
  nombre: '', categoria: '', precio_base: '',
  descripcion: '', medidas: '', material: '',
  personalizable: false, es_tapizado: false,
})
const creandoProducto    = ref(false)
const crearProductoError = ref('')
const subiendoFotoNuevo  = ref(false)
const fotoNuevoFile      = ref(null)
const fotoNuevoPreview   = ref('')
const fotoNuevoInput     = ref(null)
const categoriasNuevo    = ref([])
const categoriaSelNuevo  = ref('')

const CATS_TAPIZADO = /sofa|sofá|silla|modular/i

function esTapizadoPorCat(texto) {
  return CATS_TAPIZADO.test(texto ?? '')
}

function onNombreNuevoInput() {
  if (esTapizadoPorCat(crearProductoForm.value.nombre)) crearProductoForm.value.es_tapizado = true
}

function onCategoriaNuevoSelect(val) {
  categoriaSelNuevo.value = val
  if (val !== '__nueva__') {
    crearProductoForm.value.categoria = val
    if (esTapizadoPorCat(val)) crearProductoForm.value.es_tapizado = true
  } else {
    crearProductoForm.value.categoria = ''
  }
}

function onFotoNuevoChange(e) {
  const file = e.target.files[0]
  if (!file) return
  if (fotoNuevoPreview.value) URL.revokeObjectURL(fotoNuevoPreview.value)
  fotoNuevoFile.value = file
  fotoNuevoPreview.value = URL.createObjectURL(file)
}

function quitarFotoNuevo() {
  if (fotoNuevoPreview.value) URL.revokeObjectURL(fotoNuevoPreview.value)
  fotoNuevoFile.value = null
  fotoNuevoPreview.value = ''
  if (fotoNuevoInput.value) fotoNuevoInput.value.value = ''
}

async function abrirCrearProducto() {
  crearProductoForm.value = {
    nombre: productoQuery.value.trim(), categoria: '', precio_base: '',
    descripcion: '', medidas: '', material: '',
    personalizable: false, es_tapizado: false,
  }
  categoriaSelNuevo.value = ''
  crearProductoError.value = ''
  quitarFotoNuevo()
  mostrarCrearProducto.value = true
  try {
    const { data } = await api.get('/productos/categorias')
    categoriasNuevo.value = data
  } catch {}
}

async function crearYAgregarProducto() {
  const f = crearProductoForm.value
  if (!f.nombre.trim() || !f.precio_base) {
    crearProductoError.value = 'Nombre y precio base son requeridos.'
    return
  }
  creandoProducto.value = true
  crearProductoError.value = ''
  try {
    let foto_url = undefined
    if (fotoNuevoFile.value) {
      subiendoFotoNuevo.value = true
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(fotoNuevoFile.value), 'producto.jpg')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      foto_url = up.url
      subiendoFotoNuevo.value = false
    }
    const { data: prod } = await api.post('/productos', {
      nombre:         f.nombre.trim(),
      categoria:      f.categoria.trim() || null,
      precio_base:    Number(f.precio_base),
      descripcion:    f.descripcion.trim() || null,
      medidas:        f.medidas.trim() || null,
      material:       f.material.trim() || null,
      personalizable: f.personalizable,
      es_tapizado:    f.es_tapizado,
      tiendas:        tiendas.value.map(t => t.id),
      ...(foto_url ? { foto_url } : {}),
    })
    fabricarBajoPedido(prod)
    mostrarCrearProducto.value = false
    busquedaHecha.value = false
    quitarFotoNuevo()
    toast.success(`"${prod.nombre}" creado y registrado en inventario.`)
  } catch (e) {
    subiendoFotoNuevo.value = false
    crearProductoError.value = e.response?.data?.message ?? 'Error al crear el producto.'
  } finally {
    creandoProducto.value = false
  }
}

function agregarProductoCustom() {
  const f = productoCustomForm.value
  if (!f.nombre.trim() || f.cantidad < 1) return
  items.value.push({
    producto_id: null,
    variante_id: null,
    tienda_origen_id: null,
    nombre: f.nombre.trim(),
    nombre_custom: f.nombre.trim(),
    categoria: f.categoria.trim() || null,
    categoria_custom: f.categoria.trim() || null,
    variante_label: null,
    stock_libre: null,
    personalizable: false,
    cantidad: f.cantidad,
    precio_unitario: f.precio_unitario,
    // Sigue siendo personalizado —no sale de inventario, porque no hay
    // registro suyo—; lo que cambia es que el único no genera producción.
    es_personalizado: true,
    _producto_unico: f.unico,
    specs: {},
    specs_notas: '',
    tienda_origen: null,
    fecha_entrega_prometida: null,
    boceto_blobs:    f.fotos.map(x => x.blob),
    boceto_urls:     f.fotos.map(x => x.url ?? ''),
    boceto_previews: f.fotos.map(x => x.preview),
    _cotizarPrecio:      false,   // se activa a mano si hay que consultarlo
    _mostrarCalculadora: false,
    _calculandoPrecio:   false,
    _precioCalc:         null,
    _precioReferencia:   null,
    _telaSelections:     {},
  })
  // Las previews pasaron al ítem: no se revocan aquí.
  productoCustomForm.value = { nombre: '', categoria: '', precio_unitario: 0, cantidad: 1, unico: false, fotos: [] }
  modoProductoCustom.value = false
}

// ── Fábrica / Reserva ────────────────────────────────────────────────────────
const fabricaId    = ref(null)
const fabricaStock = ref({})   // { producto_id: stock_libre }

onMounted(async () => {
  try {
    const { data } = await getReservaInfo()
    fabricaId.value = data.id
  } catch {}
})

/**
 * Deja la búsqueda como si no se hubiera hecho.
 *
 * Se busca un producto, salen veinte resultados, y entonces uno se acuerda de
 * que lo suyo era un diseño nuevo o una restauración. Sin esto había que bajar
 * por toda la lista hasta dar con esos botones.
 */
function limpiarBusqueda() {
  pedidoProducto++   // lo que venga en camino ya no se pone
  buscandoProducto.value   = false
  productoQuery.value      = ''
  productoResultados.value = []
  busquedaHecha.value      = false
  fabricaStock.value       = {}
}

let pedidoProducto = 0   // busca mientras se escribe: la respuesta vieja se bota
async function buscarProducto() {
  if (!productoQuery.value.trim()) return
  const mio = ++pedidoProducto
  buscandoProducto.value = true
  busquedaHecha.value = false
  mostrarCrearProducto.value = false
  try {
    const { data } = await api.get('/productos', {
      params: { search: productoQuery.value, tienda_id: tiendaBusqueda.value || tiendaId.value },
    })
    if (mio !== pedidoProducto) return
    productoResultados.value = data
    recordarProductos(data)
    busquedaHecha.value = true
    // Cargar badge de fábrica solo cuando NO se está buscando ya en fábrica
    if (fabricaId.value && data.length && tiendaBusqueda.value != fabricaId.value) {
      const ids = data.map(p => p.id)
      const { data: stocks } = await getReservaStockLote(ids)
      if (mio !== pedidoProducto) return
      fabricaStock.value = stocks
    } else {
      fabricaStock.value = {}
    }
  } finally {
    if (mio === pedidoProducto) buscandoProducto.value = false
  }
}

function stockLibre(p) {
  return (p.stock_disponible ?? 0) - (p.stock_reservado ?? 0)
}

/** ¿Se puede llevar ya, sea de la tienda o de la reserva de fábrica? */
function hayDisponible(p) {
  return stockLibre(p) > 0 || (p.es_tapizado && fabricaStock.value[p.id] > 0)
}

function nombreTiendaBusqueda() {
  return tiendas.value.find(t => t.id == tiendaBusqueda.value)?.nombre ?? ''
}

// ── Picker variante para fábrica (tapizado) ───────────────────────────────────
const mostrarFabricaVariantePicker = ref(false)
const fabricaVariantesProd         = ref(null)
const fabricaVariantesDisponibles  = ref([])
const fabricaVarianteSeleccionada  = ref(null)
const cargandoFabricaVariantes     = ref(false)

// ── Picker variantes personalizadas (custom) ──────────────────────────────────
const mostrarVCPicker   = ref(false)
const vcPickerProd      = ref(null)
const vcPickerGrupos    = ref([])
const vcPickerCargando  = ref(false)
const vcPickerSelec     = ref({})     // { tipo_variante_id: { config_id, opcion_nombre, tipo_nombre, precio_adicional, stock } }
const vcPickerEsFabrica = ref(false)
// 'stock': se vende lo que hay (solo opciones con existencias).
// 'personalizar' / 'fabricar': se parte de esa versión del mueble —la cama
// con baúl, la otra medida— y se hace a pedido, así que el stock no importa.
const vcPickerModo = ref('stock')
watch(mostrarVCPicker, (abierto) => { if (!abierto) vcPickerModo.value = 'stock' })

const vcPickerValido = computed(() => {
  if (!vcPickerGrupos.value.length) return false
  // A pedido basta con lo que cambie: "con baúl" sin tocar la medida.
  if (vcPickerModo.value !== 'stock') return Object.keys(vcPickerSelec.value).length > 0
  return vcPickerGrupos.value.every(g => vcPickerSelec.value[g.tipo_variante_id])
})

function elegirOpcionVC(grupo, opt) {
  const k = grupo.tipo_variante_id
  // A pedido se puede dejar un grupo sin elegir: tocar la marcada la quita.
  if (vcPickerModo.value !== 'stock' && vcPickerSelec.value[k]?.config_id === opt.id) {
    const { [k]: _, ...resto } = vcPickerSelec.value
    vcPickerSelec.value = resto
    return
  }
  vcPickerSelec.value = {
    ...vcPickerSelec.value,
    [k]: { config_id: opt.id, opcion_nombre: opt.opcion_nombre, tipo_nombre: grupo.tipo.nombre, precio_adicional: opt.precio_adicional ?? 0, stock: opt.stock_disponible ?? 0 },
  }
}

/** ¿Se puede escoger esta opción? A pedido, todas; de stock, las que hay. */
function opcionVCElegible(opt) {
  return vcPickerModo.value !== 'stock' || (opt.stock_disponible ?? 0) > 0
}

/**
 * "Personalizar" o "Fabricar" desde una versión concreta del producto.
 * Si el producto tiene variantes (medidas, con baúl…) se pregunta de cuál se
 * parte; si no tiene, se agrega como siempre.
 */
async function aPedidoConVariante(producto, modo) {
  const agregar = modo === 'fabricar' ? fabricarBajoPedido : agregarPersonalizado
  const tienda = tiendaBusqueda.value || tiendaId.value
  let grupos = []
  try {
    const { data } = await api.get(`/productos/${producto.id}/variante-configs`, { params: { tienda_id: tienda || undefined } })
    grupos = (data ?? []).filter(g => g.items?.length)
  } catch { grupos = [] }
  if (!grupos.length) { agregar(producto); return }

  vcPickerProd.value      = producto
  vcPickerSelec.value     = {}
  vcPickerGrupos.value    = grupos
  vcPickerEsFabrica.value = false
  vcPickerCargando.value  = false
  mostrarVCPicker.value   = true
  vcPickerModo.value      = modo
}

/** Cambiar de cuál versión se parte en uno a pedido que ya está en el carrito. */
async function cambiarVersionAPedido(idx) {
  const item = items.value[idx]
  abriendoCambio.value = idx
  try {
    const tienda = tiendaBusqueda.value || tiendaId.value
    const [producto, configs] = await Promise.all([
      api.get(`/productos/${item.producto_id}`, { params: { tienda_id: tienda || undefined } }).then(r => r.data),
      api.get(`/productos/${item.producto_id}/variante-configs`, { params: { tienda_id: tienda || undefined } }).then(r => r.data).catch(() => []),
    ])
    const grupos = (configs ?? []).filter(g => g.items?.length)
    if (!grupos.length) { toast.info('Este producto no tiene otras versiones registradas.'); return }

    editandoIdx.value       = idx
    vcPickerProd.value      = producto
    vcPickerGrupos.value    = grupos
    vcPickerEsFabrica.value = false
    vcPickerCargando.value  = false
    // Queda marcada la que tenía, si se reconoce.
    const marcada = grupos.flatMap(g => g.items.map(o => ({ g, o }))).find(({ o }) => o.id === item._config_id)
    vcPickerSelec.value = marcada
      ? { [marcada.g.tipo_variante_id]: { config_id: marcada.o.id, opcion_nombre: marcada.o.opcion_nombre, tipo_nombre: marcada.g.tipo.nombre, precio_adicional: marcada.o.precio_adicional ?? 0, stock: 0 } }
      : {}
    mostrarVCPicker.value = true
    vcPickerModo.value    = item._fabricar_pedido ? 'fabricar' : 'personalizar'
  } catch {
    editandoIdx.value = null
    toast.error('No se pudo abrir el selector.')
  } finally {
    abriendoCambio.value = null
  }
}

/** A pedido: lo que se eligió en el selector (o nada, "la normal"). */
function confirmarVCAPedido(sinVariante = false) {
  const prod = vcPickerProd.value
  const selecciones = sinVariante ? [] : Object.values(vcPickerSelec.value)
  const variante = selecciones.length ? {
    label:    selecciones.map(s => s.opcion_nombre).join(' · '),
    precio:   selecciones.reduce((sum, s) => sum + Number(s.precio_adicional ?? 0), 0),
    configId: selecciones.length === 1 ? (selecciones[0].config_id ?? null) : null,
    // Todas, para saber si alguna está en promoción (1.40 + con baúl).
    configIds: selecciones.map(s => s.config_id).filter(Boolean),
  } : null

  if (editandoIdx.value !== null) {
    // Corrigiendo la versión de uno que ya está en el carrito.
    const it = items.value[editandoIdx.value]
    const precio = variante?.precio > 0 ? variante.precio : Number(prod.precio_base ?? it.precio_unitario ?? 0)
    it.variante_label = variante?.label ?? null
    it._config_id     = variante?.configId ?? null
    it._config_ids    = variante?.configIds ?? []
    // Vuelve al precio de lista de la nueva versión: si tiene promoción, le toca.
    it._sin_promo     = false
    it._promocion_id  = null
    if (Number(it.precio_unitario) !== precio) {
      it.precio_unitario = precio
      toast.info(`Precio actualizado a $${pesos(precio)} por la nueva selección.`)
    }
    editandoIdx.value = null
  } else if (vcPickerModo.value === 'fabricar') {
    fabricarBajoPedido(prod, variante)
  } else {
    agregarPersonalizado(prod, variante)
  }
  mostrarVCPicker.value = false
}

function confirmarVCPickerOrden() {
  if (vcPickerModo.value !== 'stock') return confirmarVCAPedido()
  const prod = vcPickerProd.value
  const selecciones = Object.values(vcPickerSelec.value)
  if (selecciones.length === 0) return
  // Sólo el valor elegido —"1.60"—, no el nombre del tipo: el tipo se llama
  // "Cama Miami medidas" y al lado de CAMA MIAMI en la orden no dice nada.
  const label = selecciones.map(s => s.opcion_nombre).join(' · ')
  const precioAdicional = selecciones.reduce((sum, s) => sum + Number(s.precio_adicional ?? 0), 0)
  // El id de la opción sólo cuando es una: en la orden hay una sola casilla
  // para engancharla, y con dos elegidas guardar la primera sería mentir. El
  // texto sí las lleva todas.
  const configId = selecciones.length === 1 ? (selecciones[0].config_id ?? null) : null
  const configIds = selecciones.map(s => s.config_id).filter(Boolean)
  if (vcPickerEsFabrica.value) {
    _pushItemFabricaVC(prod, label, precioAdicional, configId, configIds)
  } else {
    _pushItemVC(prod, label, precioAdicional, configId, configIds)
  }
  mostrarVCPicker.value = false
}

async function tomarDeFabrica(producto) {
  if (producto.es_tapizado || producto.tiene_tallas) {
    fabricaVariantesProd.value        = producto
    fabricaVarianteSeleccionada.value = null
    cargandoFabricaVariantes.value    = true
    mostrarFabricaVariantePicker.value = true
    try {
      const { data } = await getVariantes(producto.id, fabricaId.value)
      fabricaVariantesDisponibles.value = data.filter(v => v.stock_libre > 0)
      // Sin variantes tapizado → buscar variantes personalizadas en fábrica
      if (fabricaVariantesDisponibles.value.length === 0 && fabricaId.value) {
        const { data: vcData } = await api.get(`/productos/${producto.id}/variante-configs`, { params: { tienda_id: fabricaId.value } }).catch(() => ({ data: [] }))
        const gruposConStock = vcData.filter(g => g.items.some(i => (i.stock_disponible ?? 0) > 0))
        if (gruposConStock.length > 0) {
          mostrarFabricaVariantePicker.value = false
          vcPickerProd.value      = producto
          vcPickerSelec.value     = {}
          vcPickerGrupos.value    = gruposConStock
          vcPickerEsFabrica.value = true
          mostrarVCPicker.value   = true
        }
      }
    } finally {
      cargandoFabricaVariantes.value = false
    }
    return
  }

  if (fabricaId.value) {
    vcPickerProd.value    = producto
    vcPickerSelec.value   = {}
    vcPickerGrupos.value  = []
    vcPickerEsFabrica.value = true
    vcPickerCargando.value  = true
    mostrarVCPicker.value   = true
    try {
      const { data } = await api.get(`/productos/${producto.id}/variante-configs`, { params: { tienda_id: fabricaId.value } })
      const gruposConStock = data.filter(g => g.items.some(i => (i.stock_disponible ?? 0) > 0))
      if (gruposConStock.length === 0) {
        mostrarVCPicker.value = false
      } else {
        vcPickerGrupos.value = gruposConStock
        return
      }
    } catch {
      mostrarVCPicker.value = false
    } finally {
      vcPickerCargando.value = false
    }
  }

  _pushItemFabrica(producto, null)
}

function confirmarFabricaVariante() {
  if (!fabricaVarianteSeleccionada.value) return
  _pushItemFabrica(fabricaVariantesProd.value, fabricaVarianteSeleccionada.value)
  mostrarFabricaVariantePicker.value = false
}

function _pushItemFabrica(producto, variante) {
  const varianteLabel = variante
    ? (variante.medida
        ? variante.medida
        : [variante.marca, variante.marca_tela, variante.nombre_color, variante._config_label].filter(Boolean).join(' · '))
    : null

  const comboKey = variante?._combo_id ?? null
  const existe = items.value.find(i =>
    i.producto_id === producto.id &&
    i.variante_id === (variante?.id ?? null) &&
    i._combo_id   === comboKey &&
    i.tienda_origen_id === fabricaId.value &&
    !i._fabricar_pedido
  )

  if (! _colocarItem({
    producto_id: producto.id,
    variante_id: variante?.id ?? null,
    _combo_id:   variante?._combo_id ?? null,
    _config_id:  variante?._config_id ?? null,
    tienda_origen_id: fabricaId.value,
    nombre: producto.nombre,
    categoria: producto.categoria,
    variante_label: varianteLabel,
    stock_libre: variante ? (variante.stock_libre ?? 0) : (fabricaStock.value[producto.id] ?? 0),
    personalizable: producto.personalizable ?? false,
    cantidad: 1,
    precio_unitario: variante?.precio_variante != null ? Number(variante.precio_variante) : Number(producto.precio_base ?? 0),
    es_personalizado: false,
    specs: {},
    specs_notas: '',
    tienda_origen: 'Fábrica',
    fecha_entrega_prometida: null,
    boceto_blobs: [],
    boceto_urls: [],
    boceto_previews: [],
    _fabricar_pedido:    false,
    _cotizarPrecio:      false,
    _descuento_modo:     'monto',
    _descuento_valor:    0,
    _mostrarCalculadora: false,
    _calculandoPrecio:   false,
    _precioCalc:         null,
    _precioReferencia:   null,
    _telaSelections:     {},
  }, existe)) return
  productoResultados.value = []
  productoQuery.value = ''
  fabricaStock.value = {}
}

function _pushItemVC(producto, varianteLabel, precioAdicional, configId = null, configIds = []) {
  const esOtraTienda = tiendaBusqueda.value && tiendaBusqueda.value != tiendaId.value
  const existe = items.value.find(i => i.producto_id === producto.id && i.variante_label === varianteLabel && !i._fabricar_pedido)
  if (! _colocarItem({
    producto_id: producto.id, variante_id: null, _config_id: configId, _config_ids: configIds,
    tienda_origen_id: esOtraTienda ? (tiendaBusqueda.value ?? null) : null,
    nombre: producto.nombre, categoria: producto.categoria,
    variante_label: varianteLabel,
    stock_libre: stockLibre(producto),
    personalizable: producto.personalizable ?? false, cantidad: 1,
    precio_unitario: precioAdicional > 0 ? precioAdicional : Number(producto.precio_base ?? 0),
    es_personalizado: false, specs: {}, specs_notas: '',
    tienda_origen: esOtraTienda ? nombreTiendaBusqueda() : null,
    fecha_entrega_prometida: null, boceto_blobs: [], boceto_urls: [], boceto_previews: [],
    _fabricar_pedido: false, _cotizarPrecio: false, _descuento_modo: 'monto', _descuento_valor: 0,
    _mostrarCalculadora: false, _calculandoPrecio: false, _precioCalc: null, _precioReferencia: null, _telaSelections: {},
  }, existe)) return
  productoResultados.value = []
  productoQuery.value = ''
}

function _pushItemFabricaVC(producto, varianteLabel, precioAdicional, configId = null, configIds = []) {
  const existe = items.value.find(i => i.producto_id === producto.id && i.variante_label === varianteLabel && i.tienda_origen_id === fabricaId.value && !i._fabricar_pedido)
  if (! _colocarItem({
    producto_id: producto.id, variante_id: null, _config_id: configId, _config_ids: configIds,
    tienda_origen_id: fabricaId.value,
    nombre: producto.nombre, categoria: producto.categoria,
    variante_label: varianteLabel,
    stock_libre: fabricaStock.value[producto.id] ?? 0,
    personalizable: producto.personalizable ?? false, cantidad: 1,
    precio_unitario: precioAdicional > 0 ? precioAdicional : Number(producto.precio_base ?? 0),
    es_personalizado: false, specs: {}, specs_notas: '',
    tienda_origen: 'Fábrica',
    fecha_entrega_prometida: null, boceto_blobs: [], boceto_urls: [], boceto_previews: [],
    _fabricar_pedido: false, _cotizarPrecio: false, _descuento_modo: 'monto', _descuento_valor: 0,
    _mostrarCalculadora: false, _calculandoPrecio: false, _precioCalc: null, _precioReferencia: null, _telaSelections: {},
  }, existe)) return
  productoResultados.value = []
  productoQuery.value = ''
  fabricaStock.value = {}
}

// ── Selector de variante ──────────────────────────────────────────────────────
const mostrarVariantePicker = ref(false)
const productoParaVariante = ref(null)
const variantesDisponibles = ref([])
const cargandoVariantes = ref(false)
// Tres estados, no dos: undefined = todavía no eligió, null = eligió "sin
// especificar tela" a propósito, objeto = eligió una tela concreta.
//
// Antes solo había dos y arrancaba en null, así que "Sin especificar tela"
// salía ya marcado y bastaba con darle a "Agregar al carrito" para que la
// venta quedara sin tela. Por eso ninguna orden tenía variante guardada:
// 0 de 68 ítems, ni siquiera vendiendo un SOFA CAMA ROMA que tiene 4.
const varianteSeleccionada = ref(undefined)
const NO_ELEGIDA = undefined

// ── Corregir un ítem que ya está en el carrito ────────────────────────────────
/**
 * Qué ítem se está corrigiendo, si se entró por "Cambiar" en vez de por la
 * búsqueda. Los selectores de tela y de medida son los mismos; lo único que
 * cambia es que al confirmar el ítem se reemplaza en su sitio en vez de
 * agregarse uno nuevo.
 */
const editandoIdx    = ref(null)
const abriendoCambio = ref(null)   // idx mientras se cargan las variantes

/**
 * Deja el ítem donde va: encima del que se está corrigiendo, o al final.
 *
 * Al corregir se conserva todo lo que el vendedor ya había ajustado —cantidad,
 * descuento, regalo, specs, fotos—: equivocarse de tela no puede costar volver
 * a escribirlo todo. El precio sí es el de la selección nueva, que es a lo que
 * se vino; si cambia, se avisa para que nadie lo descubra en el total.
 */
// ── Productos que se venden en juego ──────────────────────────────────────────
// Unas mesas de noche de a 2. En el carrito se trabaja en la unidad que el
// vendedor elige —juegos completos o piezas sueltas— con su precio; al enviar
// todo pasa a piezas, que es como se cuenta el stock (ver utils/juegos.js).
// Los productos vistos en la búsqueda se guardan para saber, al agregarlos
// por cualquiera de los caminos (tela, medida, fábrica…), si van en juego.
const productosVistos = new Map()
function recordarProductos(lista) {
  for (const p of lista ?? []) if (p?.id) productosVistos.set(p.id, p)
}

function aplicarJuego(item) {
  const producto = productosVistos.get(item?.producto_id)
  // La opción elegida puede traer otro número de piezas (alas de a 4).
  const n = piezasDeOpcion(producto, item?._config_id)
  if (!n || item._piezas_por_juego) return item
  item._piezas_por_juego = n
  item._por_juego        = true
  item._precio_juego     = Number(item.precio_unitario) || 0
  item._precio_pieza     = precioPieza(producto, item._precio_juego, item._config_id)
  return item
}

/**
 * Pasar entre "juego completo" y "piezas sueltas". La cantidad y el precio
 * cambian de unidad con él: 1 juego de 2 son 2 piezas a precio de pieza. Un
 * descuento en pesos es por unidad, así que también se convierte.
 */
function cambiarModoJuego(item, porJuego) {
  const n = item._piezas_por_juego
  if (!n || item._por_juego === porJuego) return
  item.cantidad        = porJuego ? Math.max(1, Math.floor(item.cantidad / n)) : item.cantidad * n
  item.precio_unitario = porJuego ? item._precio_juego : item._precio_pieza
  if ((item._descuento_modo ?? 'monto') === 'monto' && Number(item._descuento_valor)) {
    item._descuento_valor = porJuego ? Number(item._descuento_valor) * n : Math.round(Number(item._descuento_valor) / n)
  }
  item._por_juego = porJuego
}

/** Cuántas unidades de las que se están vendiendo caben en el stock del ítem. */
function stockEnUnidad(item) {
  const libre = Number(item.stock_libre) || 0
  return item._piezas_por_juego && item._por_juego ? Math.floor(libre / item._piezas_por_juego) : libre
}

/**
 * Cantidad y precio como los guarda el servidor: siempre en piezas. Un juego
 * de $900.000 sale como 2 piezas de $450.000. Se redondea hacia abajo al
 * centavo para que N piezas nunca sumen más que el juego.
 */
function lineaParaEnviar(i, precio) {
  const n = i._piezas_por_juego
  if (!n) return { cantidad: i.cantidad, precio_unitario: precio }
  if (i._por_juego) {
    return { cantidad: i.cantidad * n, precio_unitario: Math.floor(precio / n * 100) / 100, venta_juego: 'juego' }
  }
  return { cantidad: i.cantidad, precio_unitario: precio, venta_juego: 'pieza' }
}

/** Para el resumen: de qué se trata la cantidad. */
function textoJuegoItem(i) {
  if (!i._piezas_por_juego) return null
  return i._por_juego
    ? `Juego de ${i._piezas_por_juego} piezas`
    : `Pieza suelta (juego de ${i._piezas_por_juego})`
}

function _colocarItem(nuevo, existente = null) {
  aplicarJuego(nuevo)
  if (editandoIdx.value === null) {
    // Devuelve false cuando solo sumó cantidad a uno que ya estaba: quien
    // llama deja entonces la búsqueda como está, para seguir agregando de la
    // misma lista.
    if (existente) { existente.cantidad++; return false }
    items.value.push(nuevo)
    return true
  }

  const idx   = editandoIdx.value
  const viejo = items.value[idx]

  // Se estaba vendiendo por pieza suelta: corregir la tela no lo cambia.
  if (nuevo._piezas_por_juego && viejo._piezas_por_juego && viejo._por_juego === false) {
    nuevo._por_juego      = false
    nuevo.precio_unitario = nuevo._precio_pieza
  }

  items.value[idx] = {
    ...nuevo,
    // Si venía de un borrador, sigue siendo el mismo ítem.
    id:               viejo.id,
    cantidad:         viejo.cantidad,
    es_personalizado: viejo.es_personalizado,
    specs:            viejo.specs,
    specs_notas:      viejo.specs_notas,
    boceto_blobs:     viejo.boceto_blobs,
    boceto_urls:      viejo.boceto_urls,
    boceto_previews:  viejo.boceto_previews,
    fecha_entrega_prometida: viejo.fecha_entrega_prometida,
    _descuento_modo:  viejo._descuento_modo,
    _descuento_valor: viejo._descuento_valor,
    _regalo:          viejo._regalo,
    _cotizarPrecio:   viejo._cotizarPrecio,
    _telaSelections:  viejo._telaSelections,
    // Corregir de cuál sofá se trata no quita que se vaya a retapizar.
    _retapizar:       viejo._retapizar,
    _trabajoFabrica:  viejo._trabajoFabrica,
    // De qué tienda sale no lo decide este selector: eso se cambia aparte, y
    // tomarlo de la búsqueda mudaría el ítem de tienda sin avisar.
    tienda_origen_id: viejo.tienda_origen_id,
    tienda_origen:    viejo.tienda_origen,
  }

  if (Number(viejo.precio_unitario) !== Number(nuevo.precio_unitario)) {
    toast.info(`Precio actualizado a $${pesos(nuevo.precio_unitario)} por la nueva selección.`)
  }

  editandoIdx.value = null
  return true
}

/**
 * Volver a elegir la tela o la medida de un ítem del carrito.
 *
 * Se pregunta por las variantes en vez de mirar las banderas del producto: lo
 * que importa es qué hay para elegir en esa tienda ahora mismo.
 */
async function cambiarVariante(idx) {
  const item = items.value[idx]
  if (!item.producto_id) return

  const deFabrica = !!fabricaId.value && item.tienda_origen_id === fabricaId.value
  const tienda    = item.tienda_origen_id || tiendaBusqueda.value || tiendaId.value

  abriendoCambio.value = idx
  try {
    const [producto, telas] = await Promise.all([
      api.get(`/productos/${item.producto_id}`, { params: { tienda_id: tienda } }).then(r => r.data),
      getVariantes(item.producto_id, tienda, false, true).then(r => r.data).catch(() => []),
    ])

    editandoIdx.value = idx

    if (telas.length) {
      productoParaVariante.value  = producto
      variantesDisponibles.value  = telas
      varianteSeleccionada.value  = NO_ELEGIDA
      cargandoVariantes.value     = false
      mostrarVariantePicker.value = true
      return
    }

    const configs = await api
      .get(`/productos/${item.producto_id}/variante-configs`, { params: { tienda_id: tienda } })
      .then(r => r.data).catch(() => [])
    const conStock = configs.filter(g => g.items.some(i => (i.stock_disponible ?? 0) > 0))

    if (conStock.length) {
      vcPickerProd.value      = producto
      vcPickerSelec.value     = {}
      vcPickerGrupos.value    = conStock
      vcPickerEsFabrica.value = deFabrica
      vcPickerCargando.value  = false
      mostrarVCPicker.value   = true
      return
    }

    editandoIdx.value = null
    toast.info('Este producto no tiene telas ni medidas registradas en esa tienda.')
  } catch {
    editandoIdx.value = null
    toast.error('No se pudo abrir el selector.')
  } finally {
    abriendoCambio.value = null
  }
}

/**
 * De qué tienda sale el producto, ya estando en el carrito.
 *
 * Se vuelve a preguntar el stock: el de la tienda anterior no dice nada de la
 * nueva, y dejarlo puesto haría que la pantalla permitiera vender lo que no
 * hay.
 */
async function cambiarTiendaItem(idx, valor) {
  const item = items.value[idx]
  if (!item.producto_id) return

  const nuevaId       = valor ? Number(valor) : Number(tiendaId.value)
  const esLaDeLaOrden = nuevaId === Number(tiendaId.value)

  abriendoCambio.value = idx
  try {
    const { data: producto } = await api.get(`/productos/${item.producto_id}`, { params: { tienda_id: nuevaId } })

    item.tienda_origen_id = esLaDeLaOrden ? null : nuevaId
    item.tienda_origen    = esLaDeLaOrden ? null : (tiendas.value.find(t => t.id === nuevaId)?.nombre ?? null)
    item.stock_libre      = stockLibre(producto)

    // No se baja la cantidad sola —eso es del vendedor—, pero tampoco se calla:
    // la tienda nueva puede tener menos.
    if (!item.es_personalizado && item.cantidad > stockEnUnidad(item)) {
      toast.error(item._piezas_por_juego
        ? `Ahí solo hay ${enJuegos(item.stock_libre, item._piezas_por_juego)} y llevas ${item.cantidad} ${item._por_juego ? 'juego(s)' : 'pieza(s)'}.`
        : `Ahí solo hay ${item.stock_libre} disponible(s) y llevas ${item.cantidad}.`)
    }

    // El stock de una tela es el de SU tienda: la que estaba elegida puede no
    // existir aquí. Se vuelve a elegir en vez de arrastrar una que quizá no hay.
    if (item.variante_id || item.variante_label) {
      toast.info('Elige de nuevo la tela o la medida: el stock cambia de una tienda a otra.')
      await cambiarVariante(idx)
    }
  } catch {
    toast.error('No se pudo cambiar la tienda.')
  } finally {
    abriendoCambio.value = null
  }
}

/**
 * Cerrar un selector sin elegir deja de estar corrigiendo.
 *
 * Si no, el siguiente producto que se buscara entraría encima del ítem que se
 * abandonó a medias.
 */
watch([mostrarVariantePicker, mostrarVCPicker, mostrarFabricaVariantePicker], ([tela, vc, fab]) => {
  if (!tela && !vc && !fab) editandoIdx.value = null
})

async function agregarItem(producto) {
  const tiendaConsulta = tiendaBusqueda.value || tiendaId.value
  if (producto.variantes?.length > 0 || producto.tiene_tallas || producto.es_tapizado) {
    productoParaVariante.value = producto
    varianteSeleccionada.value = NO_ELEGIDA
    cargandoVariantes.value = true
    mostrarVariantePicker.value = true
    try {
      const { data } = await getVariantes(producto.id, tiendaConsulta, false, true)
      variantesDisponibles.value = data
      // Si no hay variantes tapizado registradas, buscar variantes personalizadas
      if (data.length === 0 && tiendaConsulta) {
        const { data: vcData } = await api.get(`/productos/${producto.id}/variante-configs`, { params: { tienda_id: tiendaConsulta } }).catch(() => ({ data: [] }))
        const gruposConStock = vcData.filter(g => g.items.some(i => (i.stock_disponible ?? 0) > 0))
        if (gruposConStock.length > 0) {
          mostrarVariantePicker.value = false
          vcPickerProd.value      = producto
          vcPickerSelec.value     = {}
          vcPickerGrupos.value    = gruposConStock
          vcPickerEsFabrica.value = false
          mostrarVCPicker.value   = true
        }
      }
    } finally {
      cargandoVariantes.value = false
    }
    return
  }

  // Verificar variantes personalizadas
  if (tiendaConsulta) {
    vcPickerProd.value     = producto
    vcPickerSelec.value    = {}
    vcPickerGrupos.value   = []
    vcPickerEsFabrica.value = false
    vcPickerCargando.value  = true
    mostrarVCPicker.value   = true
    try {
      const { data } = await api.get(`/productos/${producto.id}/variante-configs`, { params: { tienda_id: tiendaConsulta } })
      const gruposConStock = data.filter(g => g.items.some(i => (i.stock_disponible ?? 0) > 0))
      if (gruposConStock.length === 0) {
        mostrarVCPicker.value = false
      } else {
        vcPickerGrupos.value = gruposConStock
        return
      }
    } catch {
      mostrarVCPicker.value = false
    } finally {
      vcPickerCargando.value = false
    }
  }

  _pushItem(producto, null)
}

function confirmarVariante() {
  // Sin elegir no se agrega: "sin especificar" tiene que ser una decisión,
  // no lo que pasa por darle al botón sin mirar.
  if (varianteSeleccionada.value === undefined) return
  if (productoParaVariante.value?.tiene_tallas && !varianteSeleccionada.value) return
  _pushItem(productoParaVariante.value, varianteSeleccionada.value)
  mostrarVariantePicker.value = false
}

function _pushItem(producto, variante) {
  const esOtraTienda = tiendaBusqueda.value && tiendaBusqueda.value != tiendaId.value
  const stockL = variante
    ? (variante.stock_libre ?? 0)
    : stockLibre(producto)

  // La medida sin tela ("1.40 · tela por definir"): la tela se escoge
  // después, desde la orden, y no se despacha sin ella.
  // Con el ajuste apagado es solo la medida ("Cuero"), como cualquier producto.
  const telaPorDefinir = !!variante?._tela_por_definir && pideTela.value
  const varianteLabel = variante
    ? (variante._tela_por_definir
        ? (telaPorDefinir ? `${variante._config_label} · tela por definir` : variante._config_label)
        : variante.medida
          ? variante.medida
          : [variante.marca, variante.marca_tela, variante.nombre_color, variante._config_label].filter(Boolean).join(' · '))
    : null

  const comboKey = variante?._combo_id ?? null
  // La medida también separa: "1.40 sin tela" y "sin especificar" no son el mismo.
  const existe = items.value.find((i) =>
    i.producto_id === producto.id && i.variante_id === (variante?.id ?? null) && i._combo_id === comboKey &&
    (i._config_id ?? null) === (variante?._config_id ?? null) && !i._fabricar_pedido
  )

  if (! _colocarItem({
    producto_id: producto.id,
    variante_id: variante?.id ?? null,
    _combo_id:   variante?._combo_id ?? null,
    _config_id:  variante?._config_id ?? null,
    _tela_por_definir: telaPorDefinir,
    tienda_origen_id: esOtraTienda ? (tiendaBusqueda.value ?? null) : null,
    nombre: producto.nombre,
    categoria: producto.categoria,
    variante_label: varianteLabel,
    stock_libre: stockL,
    personalizable: producto.personalizable ?? false,
    cantidad: 1,
    precio_unitario: variante?.precio_variante != null ? Number(variante.precio_variante) : Number(producto.precio_base ?? 0),
    es_personalizado: false,
    specs: {},
    specs_notas: '',
    tienda_origen: esOtraTienda ? nombreTiendaBusqueda() : null,
    fecha_entrega_prometida: null,
    boceto_blobs: [],
    boceto_urls: [],
    boceto_previews: [],
    _fabricar_pedido:    false,
    _cotizarPrecio:      false,
    _descuento_modo:     'monto',
    _descuento_valor:    0,
    _mostrarCalculadora: false,
    _calculandoPrecio:   false,
    _precioCalc:         null,
    _precioReferencia:   null,
    _telaSelections:     {},
  }, existe)) return
  productoResultados.value = []
  productoQuery.value = ''
}

// Mandar a fabricar un producto del catálogo que no tiene stock
// `variante` (opcional): la versión de la que se parte —{ label, precio,
// configId }—, elegida en el selector de variantes. Ver aPedidoConVariante.
function fabricarBajoPedido(producto, variante = null) {
  // Se puede mandar a fabricar aunque haya stock (el de la tienda es exhibición,
  // lo quieren en otro acabado...). Se avisa para que nadie se extrañe después
  // de que el inventario no bajó.
  if (hayDisponible(producto)) {
    toast.info('Se manda a fabricar: no se descuenta el stock de la tienda.')
  }

  // Se suma al que ya está solo si todavía no se le dijo nada: el mismo
  // sofá en gris y en azul son dos ítems, no uno con cantidad 2.
  const existe = items.value.find(i =>
    i.producto_id === producto.id && i._fabricar_pedido &&
    (i.variante_label ?? null) === (variante?.label ?? null) &&
    !telaResumidaCampo(i, 'tela') && !(i.specs_notas ?? '').trim() &&
    !Object.values(i.specs ?? {}).some(v => v !== '' && v != null)
  )
  if (existe) { existe.cantidad++; return }

  items.value.push({
    producto_id: producto.id,
    variante_id: null,
    _config_id: variante?.configId ?? null,
    _config_ids: variante?.configIds ?? [],
    tienda_origen_id: null,
    nombre: producto.nombre,
    categoria: producto.categoria,
    variante_label: variante?.label ?? null,
    stock_libre: 0,
    personalizable: false,
    cantidad: 1,
    precio_unitario: variante?.precio > 0 ? variante.precio : Number(producto.precio_base ?? 0),
    es_personalizado: true,   // backend crea Produccion y omite reserva de inventario
    specs: {},
    specs_notas: '',
    tienda_origen: null,
    fecha_entrega_prometida: null,
    boceto_blobs: [],
    boceto_urls: [],
    boceto_previews: [],
    _fabricar_pedido:    true,
    _esTapizado:         producto.es_tapizado ?? false,
    _cotizarPrecio:      false,
    _mostrarCalculadora: false,
    _calculandoPrecio: false,
    _precioCalc: null,
    _precioReferencia: null,
    _telaSelections: {},
  })
  aplicarJuego(items.value.at(-1))
  productoResultados.value = []
  productoQuery.value = ''
}

// Agregar un producto del catálogo en modo personalizado (sin stock, opción "Personalizar")
function agregarPersonalizado(producto, variante = null) {
  // La misma cama en otra versión (con baúl, otra medida) es otro ítem.
  const existe = items.value.find(i =>
    i.producto_id === producto.id && !i._fabricar_pedido && i.es_personalizado &&
    (i.variante_label ?? null) === (variante?.label ?? null)
  )
  if (existe) { existe.cantidad++; return }

  items.value.push({
    producto_id:         producto.id,
    variante_id:         null,
    _config_id:          variante?.configId ?? null,
    _config_ids:         variante?.configIds ?? [],
    tienda_origen_id:    null,
    nombre:              producto.nombre,
    categoria:           producto.categoria,
    variante_label:      variante?.label ?? null,
    stock_libre:         0,
    personalizable:      true,
    cantidad:            1,
    precio_unitario:     variante?.precio > 0 ? variante.precio : Number(producto.precio_base ?? 0),
    es_personalizado:    true,
    specs:               {},
    specs_notas:         '',
    tienda_origen:       null,
    fecha_entrega_prometida: null,
    boceto_blobs:        [],
    boceto_urls:         [],
    boceto_previews:     [],
    _fabricar_pedido:    false,
    _cotizarPrecio:      false,   // se activa a mano si hay que consultarlo
    _mostrarCalculadora: false,
    _calculandoPrecio:   false,
    _precioCalc:         null,
    _precioReferencia:   null,
    _telaSelections:     {},
  })
  aplicarJuego(items.value.at(-1))
  productoResultados.value = []
  productoQuery.value = ''
}

function quitarItem(idx) {
  const item = items.value[idx]
  item.boceto_previews.forEach(p => { if (p) URL.revokeObjectURL(p) })
  items.value.splice(idx, 1)
}

/**
 * Corregir el nombre de un ítem que escribió el vendedor.
 *
 * Va a los dos sitios: `nombre` es lo que se ve en el carrito y
 * `nombre_custom` lo que viaja al servidor. Si solo se cambiara uno, la
 * pantalla diría una cosa y la orden llegaría con otra.
 */
function renombrarItem(item, valor) {
  item.nombre        = valor
  item.nombre_custom = valor
}

function togglePersonalizado(item) {
  const nuevo = !item.es_personalizado
  item.es_personalizado = nuevo
  if (nuevo) {
    // Al convertir a personalizado: liberar la variante de stock para no descontarla
    item.variante_id      = null
    item._combo_id        = null
    item._config_id       = null
    item.tienda_origen_id = null
    // Apagado por defecto: se olvidaban de quitarlo y la orden salia sin precio
    item._cotizarPrecio   = false
    item._telaSelections  = {}
  } else {
    item._cotizarPrecio = false
  }
}

/**
 * Cambio de tela: el sofá que está en la tienda se vende, pero se manda a la
 * fábrica a retapizar antes de entregarlo.
 *
 * No es lo mismo que "personalizado": ese no toca inventario, y aquí el
 * mueble existe y hay que apartarlo para que nadie más lo venda mientras
 * está en el taller. El ítem sigue siendo de stock —reserva, tienda de
 * origen, cantidad contra lo disponible— y además se le pide una tela nueva.
 */
function toggleRetapizar(item) {
  item._retapizar = !item._retapizar
  if (item._retapizar) {
    // Se va a la fábrica, no con el cliente.
    item._llevar_ahora    = false
    item._cotizarPrecio   = false
    item._trabajoFabrica  = 'tela'
  } else {
    item._cotizarPrecio   = false
    item._telaSelections  = {}
    item._trabajoFabrica  = null
  }
}

/**
 * Qué se le hace en la fábrica. Todos siguen el mismo camino —se aparta,
 * entra a producción, no se entrega hasta que salga del taller—; cambia lo
 * que el taller necesita saber: la tela nueva, o qué color o qué arreglo.
 * El arreglo y el color van con el precio del mueble (el vendedor lo sube si
 * se cobra); solo el cambio de tela se puede mandar a cotizar.
 */
const TRABAJOS_FABRICA = [
  { k: 'tela',    label: 'Cambio de tela',  icono: '🧵' },
  { k: 'color',   label: 'Cambio de color', icono: '🎨',
    pregunta: '¿Qué color lleva?', ejemplo: 'Ej: lacar en nogal oscuro, patas en negro mate…' },
  { k: 'arreglo', label: 'Arreglo',         icono: '🔧',
    pregunta: '¿Qué hay que arreglarle?', ejemplo: 'Ej: cambiar pata rota, ajustar cajón, retocar rayón del brazo…' },
  // Agregarle o cambiarle algo que no está roto: el comedor de la tienda con
  // cubierta de madera en vez de vidrio.
  { k: 'modificacion', label: 'Modificación', icono: '🪚',
    pregunta: '¿Qué se le agrega o se le cambia?', ejemplo: 'Ej: cubierta de madera en vez de vidrio, agregarle un cajón, otras patas…' },
]
function trabajoDe(item) { return item._trabajoFabrica || 'tela' }
function trabajoInfo(item) { return TRABAJOS_FABRICA.find(t => t.k === trabajoDe(item)) }
function esCambioTela(item) { return !!item._retapizar && trabajoDe(item) === 'tela' }

function elegirTrabajo(item, k) {
  item._trabajoFabrica = k
  if (k !== 'tela') {
    // Ni tela que apartar ni precio que cotizar.
    item._telaSelections = {}
    item._cotizarPrecio  = false
  }
}

/** ¿Es un ítem de stock que se puede mandar a cambiar de tela? */
function sePuedeRetapizar(i) {
  return !!i.producto_id && !i.es_personalizado && !i._fabricar_pedido
      && !i._producto_unico && !i._es_restauracion
}

function onBocetoUpdate(item, blob) {
  if (item.boceto_previews[0]) URL.revokeObjectURL(item.boceto_previews[0])
  if (blob) {
    item.boceto_blobs[0]    = blob
    item.boceto_urls[0]     = ''
    item.boceto_previews[0] = URL.createObjectURL(blob)
  } else {
    item.boceto_blobs.splice(0, 1)
    item.boceto_urls.splice(0, 1)
    item.boceto_previews.splice(0, 1)
  }
}

async function onAgregarFotosItem(item, event) {
  const archivos = Array.from(event.target.files ?? [])
  event.target.value = ''
  // Una por una: comprimir varias a la vez es justo el pico de memoria que se
  // quiere evitar.
  for (const original of archivos) {
    const file = await comprimirAlTomar(original)
    item.boceto_blobs.push(file)
    item.boceto_urls.push('')
    item.boceto_previews.push(URL.createObjectURL(file))
  }
}

/** Un video corto (ya subido: no se guarda en el respaldo del celular). */
function onVideoItem(item, url) {
  item.boceto_blobs.push(null)
  item.boceto_urls.push(url)
  item.boceto_previews.push(miniatura(url))
}

function onQuitarFotoItem(item, idx) {
  if (item.boceto_previews[idx]) URL.revokeObjectURL(item.boceto_previews[idx])
  item.boceto_blobs.splice(idx, 1)
  item.boceto_urls.splice(idx, 1)
  item.boceto_previews.splice(idx, 1)
}

// ── Picker de tela cascada: Marca → Tipo → Color (igual que en Inventario) ────
function getTelaSelection(item, key) {
  if (!item._telaSelections[key]) {
    item._telaSelections[key] = { marca: '', marcaManual: '', tipo: '', telaManual: '', color: '', colorManual: '' }
  }
  return item._telaSelections[key]
}

function telaResumidaCampo(item, key) {
  const s = item._telaSelections?.[key]
  if (!s?.marca) return ''
  const marca = s.marca === 'Otro' ? (s.marcaManual?.trim() || '') : s.marca
  const tipo  = s.marca === 'Otro' ? (s.telaManual?.trim() || '')
    : s.tipo === 'Otro' ? (s.telaManual?.trim() || '') : s.tipo
  const color = (s.marca === 'Otro' || s.tipo === 'Otro')
    ? (s.colorManual?.trim() || '')
    : s.color === 'Otro' ? (s.colorManual?.trim() || '') : s.color
  return [marca, tipo, color].filter(Boolean).join(' · ')
}


// ── Cotizador de precio con IA ────────────────────────────────────────────────
// Los tipos de mueble de lo que va al taller (para fabricar, personalizado,
// diseño nuevo): con ellos se sugiere la fecha prometida (FechaSugeridaTaller).
// Restauraciones, retapizados y muebles únicos no: llevan otro trabajo.
// Con producto y medida (2026-12-14): si hay prefabricados de ese producto,
// el servidor descuenta los pasos que ya traen.
const mueblesParaElTaller = computed(() => items.value
  .filter(i => i.es_personalizado && !i._es_restauracion && !i._producto_unico && !i._retapizar)
  .map(i => ({
    tipo: resolverCategoria(i.nombre ?? i.nombre_custom, i.categoria ?? i.categoria_custom) ?? 'generico',
    producto_id: i.producto_id || null,
    medida: i.variante_label || null,
    cantidad: Number(i.cantidad) || 1,
  })))

function getTemplate(item) {
  // Acepta un string (categoría) o el ítem completo; combina nombre + categoría
  // para reconocer mejor (ej. "Silla de comedor" no se confunde con mesa).
  const nombre    = typeof item === 'string' ? item : (item?.nombre ?? item?.nombre_custom)
  const categoria = typeof item === 'string' ? ''   : (item?.categoria ?? item?.categoria_custom)
  const key = resolverCategoria(nombre, categoria)
  return SPECS_TEMPLATES[key] ?? SPECS_TEMPLATES['generico']
}

async function calcularPrecioIA(item) {
  item._calculandoPrecio = true
  item._precioCalc = null
  try {
    // Subir primera foto ahora si aún no tiene URL (para que la IA lo vea)
    if (item.boceto_blobs[0] && !item.boceto_urls[0]) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(item.boceto_blobs[0]), 'boceto.jpg')
      fd.append('folder', 'bocetos')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      item.boceto_urls[0] = up.url
    }

    // Restauración: parámetros específicos del servicio
    if (item._es_restauracion) {
      const { data } = await api.post('/calcular-precio-item', {
        es_restauracion: true,
        nombre:    item.nombre,
        trabajo:   item.specs?.descripcion_trabajo || '',
        cantidad:  item.cantidad,
        boceto_url: item.boceto_urls[0] || null,
      })
      item._precioCalc = data
    } else {
      // Producto personalizado — lógica estándar
      const template = getTemplate(item)
      const specsResueltos = { ...item.specs }
      for (const key of Object.keys(item._telaSelections ?? {})) {
        const tela = telaResumidaCampo(item, key)
        if (tela) specsResueltos[key] = tela
      }
      const specDesc = specsToDescripcion(specsResueltos, template)
      const desc = [specDesc, item.specs_notas].filter(Boolean).join('. ')
      const dims = extraerDimensiones(specsResueltos)
      const { data } = await api.post('/calcular-precio-item', {
        producto_id:       item.producto_id ?? null,
        nombre:            item.nombre,
        categoria:         resolverCategoria(item.nombre, item.categoria) || item.categoria || '',
        descripcion:       specDesc,
        notas_adicionales: item.specs_notas || null,
        precio_referencia: item._precioReferencia ? Number(item._precioReferencia) : null,
        precio_base:       item.producto_id && item.precio_unitario ? item.precio_unitario : null,
        ...dims,
        boceto_url:        item.boceto_urls[0] || null,
      })
      item._precioCalc = data
    }
  } catch {
    toast.error('No se pudo calcular el precio. Intenta de nuevo.')
  } finally {
    item._calculandoPrecio = false
  }
}

// Lo que cuesta fabricar solo le llega a quien tiene Costos o es supervisor
// (lo decide el servidor): a los demás, solo el precio de venta.
const veElCosto     = (calc) => calc?.precio_fabricacion != null
const ofreceElCosto = (calc) => veElCosto(calc) && !calc.costo_es_del_cambio

function aplicarPrecio(item, precio) {
  item.precio_unitario = precio
  item._mostrarCalculadora = false
}

// ── Paso 3: Pago ──────────────────────────────────────────────────────────────
const anticipo_pct          = ref(50)
const anticipo_monto        = ref(0)
const anticipo_metodo       = ref('efectivo')
const anticipo_referencia   = ref('')
const pagoSplit             = ref(false)
const anticipo_monto1_input = ref(0)
const anticipo_metodo2      = ref('transferencia')
const anticipo_referencia2  = ref('')
// La plata que el cliente (o alguien suyo) tiene a favor en otra orden y entra
// como parte del anticipo (usuario, 2026-12-30). Va aparte de anticipo_monto,
// que es solo lo que paga hoy: no tiene medio de pago ni comprobante.
const saldosFavor           = ref([])

function togglePagoSplit() {
  pagoSplit.value = !pagoSplit.value
  if (pagoSplit.value) {
    // Pre-llenar con la mitad del anticipo para que el usuario solo ajuste
    const mitad = Math.floor(anticipo_monto.value / 2)
    anticipo_monto1_input.value = mitad
    anticipo_metodo2.value      = anticipo_metodo.value === 'efectivo' ? 'transferencia' : 'efectivo'
  }
}
const notas                = ref('')
// Fecha que el vendedor le prometió al cliente. Referencia para el supervisor,
// que es quien pone la fecha de entrega real de cada ítem.
const fechaSugeridaVendedor = ref('')
// Para cuándo alcanza el taller (FechaSugeridaTaller) y si ya se confirmó prometer antes
// (capacidad del taller, Fase 2 paso 5; 2026-12-22).
const tallerSugerida        = ref(null)
const fechaTallerConfirmada = ref('')
const prometeAntesDelTaller = computed(() => {
  const s = tallerSugerida.value
  const f = fechaSugeridaVendedor.value
  return !!(s && f && !separadoActivo.value && f < s.fecha)
})

/** Si la fecha es antes de lo que alcanza el taller, se pregunta una vez; queda anotado en la orden. */
async function confirmarFechaDelTaller() {
  if (!prometeAntesDelTaller.value) return true
  const llave = `${fechaSugeridaVendedor.value}|${tallerSugerida.value.fecha}`
  if (fechaTallerConfirmada.value === llave) return true
  const ok = await confirmar(
    `¿Prometer para el ${fechaCortaCal(fechaSugeridaVendedor.value)}? El taller alcanza para el ${fechaCortaCal(tallerSugerida.value.fecha)}: puede quedar atrasada. Si sigue, queda anotado en la orden.`,
    { titulo: 'La fecha es antes de lo que alcanza el taller', boton: 'Prometer igual', tono: 'aviso' },
  )
  if (ok) fechaTallerConfirmada.value = llave
  return ok
}
const esCompartida         = ref(false)
const covendedorId         = ref(null)

// Compartir la venta con otra tienda, 50/50: la mitad le suma a la meta (y a
// la bonificación) de esa tienda y la otra mitad queda para quien vendió.
// Nació para los independientes; desde el 2026-11-12 lo hace cualquiera
// (dueño: vendedores de tienda y supervisores también). No se comparte con la
// tienda de la orden ni con la propia.
const tiendaAbonadaId = ref(null)
const tiendasAbonables = computed(() =>
  tiendas.value.filter(t => !t.es_fabrica && !t.es_independientes && t.id !== tiendaId.value
    && t.id !== auth.usuario?.tienda_default_id)
)
// Con otro asesor o con una tienda, no las dos (el servidor lo frena igual).
watch(tiendaAbonadaId, (id) => { if (id) esCompartida.value = false })
watch(tiendasAbonables, (lista) => {
  if (tiendaAbonadaId.value && !lista.some(t => t.id === tiendaAbonadaId.value)) tiendaAbonadaId.value = null
})
const vendedoresLista      = ref([])
const cargandoVendedores   = ref(false)
// El co-vendedor escogido no es de ventas (conductor, taller): no tiene tienda
// y su mitad no suma a ninguna meta (cobra su 5 % aparte).
const covendedorAyuda      = computed(() =>
  vendedoresLista.value.find(v => v.id === covendedorId.value && v.ayuda_en_ventas) ?? null)
const submitting           = ref(false)

// Una clave por formulario, la misma en cada reintento. Si el internet se
// cae después de que el servidor guardó la orden, la respuesta no llega y la
// persona vuelve a darle: con la misma clave el servidor devuelve la que ya
// creó en vez de hacer otra. Se hace nueva solo al abrir otro formulario, y
// al recuperar un borrador se recupera también la suya: si la app se cerró
// justo cuando la orden se estaba creando, reenviar no la duplica.
let claveEnvio = globalThis.crypto?.randomUUID?.()
  ?? `${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`
const modoGuardarBorrador  = ref(false)
const entregaInmediata     = ref(false)  // venta directa: el cliente se lleva los productos ya
const recogeEnTienda       = ref(false)  // lo recoge en la tienda más tarde: no va en el camión
const esSeparado           = ref(false)  // separado: pagó sin fecha de entrega todavía
const enviarPdfAlGuardarBorrador = ref(false) // true solo si se usó "Guardar borrador y enviar PDF"
const cooldown             = ref(0)   // segundos restantes antes de poder reintentar
let   cooldownTimer        = null

const borradorNecesitaContacto = ref(false)
const borradorEmailInput       = ref('')
const borradorTelefonoInput    = ref('')
const guardandoContactoBorrador = ref(false)

// Fotos del comprobante de pago: una o varias (dos transferencias, un
// pantallazo que no cabe en una captura). Cada una lleva su archivo, su
// vista previa y —cuando ya se subió— su url.
const facturaFotos         = ref([])   // [{ file, preview, url }]
const subiendoFactura      = ref(false)
// La primera, para lo que sigue esperando "la foto del comprobante".
const facturaFotoFile      = computed(() => facturaFotos.value[0]?.file ?? null)
const facturaFotoUrl       = computed(() => facturaFotos.value[0]?.url ?? '')

const firmaBlob            = ref(null)
const firmaUrl             = ref('')
watch(firmaBlob, () => { firmaUrl.value = '' })
// Firmó aquí, firmó el anexo, o ya venía firmada del borrador.
const tieneFirma = computed(() => !!firmaBlob.value || !!firmaUrl.value)

// ── Anexo de garantías firmado en el sistema ─────────────────────────────────
// En la tienda: el cliente lo lee y firma aquí mismo. A distancia: se le
// manda un enlace (WhatsApp, correo) y lo firma en su teléfono viendo el
// resumen del pedido; aquí aparece al instante. La firma del anexo sirve
// de firma de la orden: el cliente firma una sola vez.
// `anexo`: { id, modo, estado, url, firma_url, nombre_firmante, firmado_at, lo_que_vio }
const anexo = ref(null)
const anexoContenido     = ref(null)    // texto del anexo para el modal de la tienda
const anexoToken         = ref(null)    // el de la tienda: se firma por la misma ruta que el cliente
const anexoIdAqui        = ref(null)
const mostrarAnexoAqui   = ref(false)
const preparandoAnexo    = ref(false)
const firmandoAnexo      = ref(false)
const enviandoAnexoEmail = ref(false)
const emailAnexo         = ref('')
// La firma de la orden salió del anexo (y no del recuadro de abajo).
const firmaDesdeAnexo = computed(() => !!anexo.value?.firma_url && firmaUrl.value === anexo.value.firma_url && !firmaBlob.value)

/** Las líneas tal como viajan al crear la orden: con ellas se sabe si cambió. */
function lineasDeLaOrden() {
  return items.value.map(i => {
    const { cantidad, precio_unitario } = lineaParaEnviar(i, i._cotizarPrecio ? 0 : precioEfectivo(i))
    return {
      producto_id:   i.producto_id || null,
      nombre_custom: i.producto_id ? null : (i.nombre_custom || null),
      // La tela y la medida también: si se cambian, lo firmado ya no es lo que va.
      variante_id:     i.variante_id || null,
      combo_config_id: i._config_id  || null,
      cantidad,
      precio_unitario,
    }
  })
}
function huellaLocal() {
  return JSON.stringify({ l: lineasDeLaOrden(), t: Math.round(valorTotal.value) })
}

/**
 * Lo que el cliente ve de su pedido antes de firmar: TODO, como si tuviera la
 * orden en la mano —productos con su tela y medida, cómo se hace lo
 * personalizado y sus bocetos, la plata y la entrega—. La foto de cada
 * producto la pone el servidor desde el catálogo. Ver utils/resumenParaFirma.
 */
function resumenParaCliente() {
  const total    = Math.round(valorTotal.value)
  const anticipo = Math.round((Number(anticipo_monto.value) || 0) + saldoUsado.value)
  return {
    items: items.value.map(i => {
      const precio = i._cotizarPrecio ? 0 : precioEfectivo(i)
      // El descuento propio de ese producto: el cliente ve el precio de
      // antes y cuánto se le rebajó, no solo el precio final.
      const rebaja = i._cotizarPrecio ? 0 : descuentoItemMonto(i)
      return {
        nombre:   i.nombre,
        tipo:     tipoParaCliente(tipoDeItemCarrito(i), i._retapizar ? trabajoTexto(trabajoDe(i)) : null),
        juego:    textoJuegoItem(i),
        detalle:  [i.variante_label, i._regalo ? 'Obsequio (sin costo)' : null, i._cotizarPrecio ? 'Precio por confirmar' : null].filter(Boolean).join(' · ') || null,
        cantidad: i.cantidad,
        precio,
        precio_lista: rebaja > 0 ? Number(i.precio_unitario) : null,
        // Cuando se le prometió una fecha distinta a este producto.
        fecha_entrega: i.fecha_entrega_prometida || null,
        se_lo_lleva: !!(sePuedeLlevar(i) && i._llevar_ahora),
        obsequio: !!i._regalo,
        specs:    specsParaCliente(specsParaGuardar(i), i.nombre, i.categoria),
        bocetos:  soloHttps(i.boceto_urls),
      }
    }),
    // Lo que espera precio del taller no suma al total todavía.
    precio_pendiente:   items.value.some(i => i._cotizarPrecio),
    subtotal:           Math.round(subtotalItems.value),
    descuentos:         Math.round((Number(descuentoTotal.value) || 0) + (Number(descuentoCondicionado.value) || 0)),
    descuento_efectivo: Math.round(Number(descuentoCondicionado.value) || 0),
    // El flete: el cliente ve que se le cobra (y entra en la huella).
    costo_envio:        costoEnvio.value,
    total,
    anticipo,
    saldo:              Math.max(0, total - anticipo),
    fecha_entrega:      separadoActivo.value ? null : (fechaSugeridaVendedor.value || null),
    tienda:             tiendas.value.find(t => t.id == tiendaId.value)?.nombre ?? null,
    envio: {
      departamento: departamentoEnvio.value || null,
      ciudad:       ciudadEnvio.value || null,
      direccion:    direccionEnvio.value || null,
    },
    // Lo demás que dice la orden: sus notas y cómo se paga el anticipo.
    notas:              notas.value.trim() || null,
    abonos:             [
      ...resumenOrden.value.abonos.filter(a => !a.saldo),
      ...(saldoUsado.value > 0 ? [{ monto: saldoUsado.value, metodo: 'Saldo a favor' }] : []),
    ].map(a => ({ monto: Math.round(a.monto), metodo: a.metodo })),
    lineas:             lineasDeLaOrden(),
  }
}

/**
 * Las especificaciones de lo que se fabrica o se lleva al taller, tal como se
 * guardan en la orden: con la tela elegida y el trabajo de fábrica. Es la
 * misma cuenta para crear la orden y para lo que el cliente ve al firmar —si
 * no, el cliente no veía la tela que escogió para su personalizado—.
 */
function specsParaGuardar(i) {
  if (!(i.es_personalizado || i._retapizar)) return undefined
  const s = { ...i.specs }
  // Un arreglo o un cambio de color no lleva tela nueva: si se colara una, el
  // servidor le apartaría metros que nadie usa.
  if (!i._retapizar || esCambioTela(i)) {
    for (const key of Object.keys(i._telaSelections ?? {})) {
      const tela = telaResumidaCampo(i, key)
      if (tela) s[key] = tela
    }
  }
  if (i.specs_notas) s.notas = i.specs_notas
  if (i._retapizar) s.trabajo = trabajoDe(i)
  return Object.keys(s).length ? s : undefined
}

/**
 * Sube los bocetos/fotos de lo personalizado que todavía estén solo en el
 * teléfono. Lo usa crear la orden y también mandarla a firmar: el cliente
 * tiene que ver el boceto de lo que va a firmar.
 */
async function subirBocetosPendientes() {
  for (const item of items.value) {
    if (!(item.es_personalizado || item._retapizar)) continue
    for (let fi = 0; fi < item.boceto_blobs.length; fi++) {
      if (item.boceto_blobs[fi] && !item.boceto_urls[fi]) {
        if (!(await fotoSigueAhi(item.boceto_blobs[fi]))) {
          throw errorFotoPerdida(`del boceto de "${item.nombre ?? 'un producto'}"`, { yaSeQuito: false })
        }
        const fd = new FormData()
        fd.append('foto', await comprimirImagen(item.boceto_blobs[fi]), fi === 0 ? 'boceto.jpg' : `boceto_${fi}.jpg`)
        fd.append('folder', 'bocetos')
        const { data: uploadData } = await api.post('/upload/foto', fd, {
          headers: { 'Content-Type': 'multipart/form-data' },
        })
        item.boceto_urls[fi] = uploadData.url
      }
    }
  }
}

// Si el cliente firmó a distancia y después se cambió la orden, lo que firmó
// ya no es lo que va. El servidor tampoco la deja crear así.
const anexoDesactualizado = computed(() =>
  (anexo.value?.modo === 'remoto' && anexo.value?.lo_que_vio && anexo.value.lo_que_vio !== huellaLocal())
  || declaracionDesactualizada.value
)

// ── Declaración de diseños especiales ────────────────────────────────────────
// Lo que no está en el catálogo (y lo personalizado, si lo prenden en Gestión
// → Ajustes) lleva una ficha que el cliente aprueba producto por producto y
// firma con el anexo: una sola firma, dos documentos. Ver
// utils/declaracionEspeciales.js y App\Support\DeclaracionEspeciales.
const ajustesDeclaracion = useAjustesDeclaracion()
// "Tela por definir" se puede apagar en Gestión → Ajustes (dueño, 2026-11-06):
// apagado, la medida se vende sola, sin la marca ni el freno del despacho.
const ajustesSistema = useAjustesSistema()
const pideTela = computed(() => ajustesSistema.value.tela_por_definir !== false)
function pideDeclaracion(i) {
  return aplicaDeclaracion(tipoDeItemCarrito(i), ajustesDeclaracion.value)
}
const itemsDeclaracion = computed(() => items.value.filter(pideDeclaracion))

/** Los productos que el cliente aprueba, como los guarda el servidor. */
function especialesParaCliente() {
  return itemsDeclaracion.value.map(i => ({
    nombre:        i.nombre,
    cantidad:      i.cantidad,
    tipo:          tipoDeItemCarrito(i) === 'diseno_especial' ? 'Diseño especial' : 'Personalizado',
    // Lo mismo que viaja al crear la orden: con esto se sabe si cambió.
    producto_id:   i.producto_id || null,
    nombre_custom: i.producto_id ? null : (i.nombre_custom || null),
    ficha:         limpiarFicha(i.ficha_especial),
    bocetos:       soloHttps(i.boceto_urls),
  }))
}
/** Lo que el cliente aprobó, para saber si después se cambió (sin los bocetos). */
function huellaDeclaracionLocal() {
  return JSON.stringify(itemsDeclaracion.value.map(i => [i.producto_id || i.nombre_custom || i.nombre, limpiarFicha(i.ficha_especial)]))
}
/** El primero al que le falta algo en la ficha: sin eso no se puede mandar a aprobar. */
const fichaIncompleta = computed(() => {
  for (const i of itemsDeclaracion.value) {
    const falta = faltaEnFicha(i.ficha_especial)
    if (falta) return { item: i, falta }
  }
  return null
})
function avisarFichaIncompleta() {
  const f = fichaIncompleta.value
  if (!f) return false
  toast.error(`Llena la ficha de "${f.item.nombre}" para la declaración de diseños especiales: falta ${f.falta}.`)
  return true
}
// El cliente firmó (o tiene el enlace) sin estos productos especiales, o con
// otra ficha: lo que aprobó ya no es lo que se va a fabricar. Con precio por
// consultar y sin declaración, se pide al confirmar la cotización (igual que
// el servidor).
const declaracionDesactualizada = computed(() => {
  if (!anexo.value || modoCotizacion.value || !itemsDeclaracion.value.length) return false
  if (!anexo.value.declaracion) return !hayItemsCotizar.value
  return !!anexo.value.lo_que_vio_decl && anexo.value.lo_que_vio_decl !== huellaDeclaracionLocal()
})

async function verPdfDeclaracion() {
  try {
    const res = await pdfDeclaracion(anexo.value.id)
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank')
  } catch {
    toast.error('No se pudo abrir el PDF de la declaración.')
  }
}

// Firmó en papel: la foto de la declaración, como la del anexo.
const declaracionFotoFile    = ref(null)
const declaracionFotoUrl     = ref('')
const declaracionFotoPreview = ref('')
const subiendoDeclaracion    = ref(false)
watch(declaracionFotoFile, (file) => {
  if (declaracionFotoPreview.value) URL.revokeObjectURL(declaracionFotoPreview.value)
  declaracionFotoPreview.value = file ? URL.createObjectURL(file) : ''
  declaracionFotoUrl.value = ''
})
async function onDeclaracionFotoChange(e) {
  const original = e.target.files?.[0]
  e.target.value = ''
  if (original) declaracionFotoFile.value = await comprimirAlTomar(original)
}

async function firmarAnexoAqui() {
  if (!clienteSeleccionado.value?.id || preparandoAnexo.value) return
  if (avisarFichaIncompleta()) return
  preparandoAnexo.value = true
  try {
    // En la tienda el cliente también ve los bocetos: hay que subirlos antes.
    if (itemsDeclaracion.value.length) await subirBocetosPendientes()
    const lo_que_vio_decl = huellaDeclaracionLocal()
    const { data } = await crearAnexo({
      cliente_id: clienteSeleccionado.value.id, modo: 'presencial',
      especiales: especialesParaCliente(),
      // Solo restauración: el cliente firma el anexo de restauraciones.
      restauracion: tipoOrden.value === 'restauracion',
    })
    const { data: pub } = await getAnexoPublico(data.token)
    anexoIdAqui.value    = data.id
    anexoToken.value     = data.token
    anexoContenido.value = pub
    anexoContenido.value._lo_que_vio_decl = lo_que_vio_decl
    mostrarAnexoAqui.value = true
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo abrir el anexo.')
  } finally {
    preparandoAnexo.value = false
  }
}

async function guardarAnexoAqui(payload) {
  firmandoAnexo.value = true
  try {
    await firmarAnexo(anexoToken.value, {
      secciones: payload.secciones, checklist: payload.checklist,
      declaracion_aprobados: payload.declaracion_aprobados,
      nombre: payload.nombre, documento: payload.documento, firma: payload.firma,
    })
    const { data } = await getAnexo(anexoIdAqui.value)
    ponerAnexo(data)
    // Lo que aprobó de los especiales: si después se cambia una ficha, se nota.
    anexo.value = { ...anexo.value, lo_que_vio_decl: anexoContenido.value?._lo_que_vio_decl ?? null }
    mostrarAnexoAqui.value = false
    toast.success(data.declaracion ? 'Anexo y declaración firmados.' : 'Anexo firmado.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar el anexo. Vuelve a darle.')
  } finally {
    firmandoAnexo.value = false
  }
}

// Al mandar el enlace, el vendedor escoge (pedido del usuario, 2026-10-28):
// que la orden se cree sola apenas el cliente firme, o esperar la firma y
// crearla él. En los dos casos la orden completa viaja con el enlace, así que
// se puede crear aunque este formulario ya no esté (ver OrdenDelAnexo). Con
// precio por consultar no se crea sola: hay que pedir la consulta de costo.
const crearAlFirmar = ref(true)
const puedeCrearSola = computed(() => !hayItemsCotizar.value)

async function enviarAnexoAlCliente() {
  if (!clienteSeleccionado.value?.id || preparandoAnexo.value) return
  if (!items.value.length) { toast.error('Agrega los productos antes de enviárselo al cliente.'); return }
  if (avisarFichaIncompleta()) return
  // La orden se va a crear con lo que se manda: tiene que estar completa,
  // igual que al darle "Crear orden" (menos la firma, que es lo que falta).
  modoGuardarBorrador.value = false
  if (!(await validarParaCrear({ paraFirmaRemota: true }))) return
  preparandoAnexo.value = true
  try {
    await subirComprobantesPendientes()
    await subirBocetosPendientes()
    const lo_que_vio = huellaLocal()
    const lo_que_vio_decl = huellaDeclaracionLocal()
    const { data } = await crearAnexo({
      cliente_id: clienteSeleccionado.value.id, modo: 'remoto', resumen: resumenParaCliente(),
      especiales: especialesParaCliente(),
      orden: armarPayload(),
      crear_al_firmar: puedeCrearSola.value && crearAlFirmar.value,
    })
    anexo.value = { ...data, lo_que_vio, lo_que_vio_decl }
    emailAnexo.value = clienteSeleccionado.value?.email ?? ''
  } catch (e) {
    toast.error(e.fotoPerdida ? e.message : (e.response?.data?.message ?? 'No se pudo preparar el enlace.'))
  } finally {
    preparandoAnexo.value = false
  }
}

/** Cambiar de idea mientras el cliente no ha firmado. */
async function alternarCrearAlFirmar() {
  if (!anexo.value?.id) return
  try {
    const { data } = await cambiarCrearAlFirmar(anexo.value.id, !anexo.value.crear_al_firmar)
    ponerAnexo(data)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cambiar.')
  }
}

// La orden ya se creó con la firma (sola, o desde la lista de arriba): el
// formulario sobra. Se borra el respaldo y se va a la orden, para que nadie
// le dé "Crear orden" a algo que ya existe.
let _yaSeFueALaOrden = false
async function irALaOrdenCreada(ordenId, mensaje) {
  if (_yaSeFueALaOrden) return
  _yaSeFueALaOrden = true
  await borradorLocal.borrar().catch(() => {})
  toast.success(mensaje)
  router.push({ name: 'orden-detalle', params: { id: ordenId } })
}

/** "Crear la orden" con lo que viajó en el enlace (esperó la firma, o no se pudo crear sola). */
const creandoDeAnexo = ref(null)
async function crearOrdenDelEnlace(a) {
  if (creandoDeAnexo.value) return
  creandoDeAnexo.value = a.id
  try {
    const { data } = await crearOrdenDeAnexo(a.id)
    if (a.id === anexo.value?.id) {
      await irALaOrdenCreada(data.orden_id, `Orden ${data.referencia ?? ''} creada.`)
    } else {
      toast.success(`Orden ${data.referencia ?? ''} creada.`)
      router.push({ name: 'orden-detalle', params: { id: data.orden_id } })
    }
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo crear la orden.')
    if (e.response?.data?.anexo) {
      if (a.id === anexo.value?.id) ponerAnexo(e.response.data.anexo)
      enlacesSinOrden.value = enlacesSinOrden.value.map(x => x.id === a.id ? e.response.data.anexo : x)
    }
  } finally {
    creandoDeAnexo.value = null
  }
}

// ── Los enlaces que se mandaron con la orden y siguen sin orden ──────────────
// Esperando la firma, o firmados y por crear. Salen arriba de Nueva orden
// aunque el formulario ya se haya vencido o se esté armando otra orden: así
// la firma de un cliente que se demoró nunca se queda sin su orden.
const enlacesSinOrden = ref([])
async function cargarEnlacesSinOrden() {
  if (modoCotizacion.value) return
  try {
    const { data } = await anexosSinOrden()
    enlacesSinOrden.value = Array.isArray(data) ? data : []
  } catch { /* sin conexión: no se muestra la lista */ }
}
onMounted(cargarEnlacesSinOrden)
// El que se está siguiendo en este formulario ya se ve abajo.
const otrosEnlaces = computed(() => enlacesSinOrden.value.filter(a => a.id !== anexo.value?.id))
async function quitarEnlaceDeLaLista(a) {
  const firmado = a.estado === 'firmado'
  if (!await confirmar(firmado
    ? `¿Quitar el pedido de ${a.cliente_nombre ?? 'este cliente'} de la lista? Su firma queda guardada, pero la orden no se crea.`
    : `¿Cancelar el envío a ${a.cliente_nombre ?? 'este cliente'}? El enlace deja de servir.`, { boton: 'Quitar de la lista', tono: 'peligro' })) return
  try {
    await anularAnexo(a.id)
    enlacesSinOrden.value = enlacesSinOrden.value.filter(x => x.id !== a.id)
  } catch {
    toast.error('No se pudo. Revisa tu conexión.')
  }
}
async function copiarEnlaceDe(a) {
  try { await navigator.clipboard.writeText(a.url); toast.success('Enlace copiado.') } catch { toast.info(a.url) }
}

function ponerAnexo(data) {
  const antes = anexo.value
  const mismo = antes?.id === data.id
  anexo.value = { ...data, lo_que_vio: mismo ? antes.lo_que_vio : null, lo_que_vio_decl: mismo ? antes.lo_que_vio_decl : null }
  // El cliente pidió un cambio en vez de firmar: que se note aquí al instante.
  if (mismo && data.cambio_pedido && data.cambio_pedido_at !== antes.cambio_pedido_at) {
    toast.info(`${clienteSeleccionado.value?.nombre?.split(' ')[0] ?? 'El cliente'} pidió un cambio: ${data.cambio_pedido}`)
  }
  // Una sola firma: la del anexo queda como firma de la orden si todavía
  // no se firmó abajo.
  if (data.estado === 'firmado' && data.firma_url && !firmaBlob.value && !firmaUrl.value) {
    firmaUrl.value = data.firma_url
  }
}

function quitarAnexo() {
  if (firmaDesdeAnexo.value) firmaUrl.value = ''
  // El enlace que el cliente tiene en el WhatsApp deja de servir: si no,
  // podía firmar una versión que ya nadie está esperando.
  if (anexo.value?.estado === 'pendiente' && anexo.value.id) {
    anularAnexo(anexo.value.id).catch(() => {})
  }
  anexo.value = null
}

// El texto se edita en Gestión → Documentos → Mensajes de WhatsApp.
function mensajeWhatsAppAnexo() {
  return rellenar(textosNegocio.mensajes.firma_pedido, {
    ...datosEmpresa(textosNegocio),
    cliente: clienteSeleccionado.value?.nombre?.split(' ')[0] ?? '',
    asesor:  auth.usuario?.nombre ?? 'tu asesor',
    enlace:  anexo.value?.url ?? '',
    referencia: '',
  })
}
function abrirWhatsAppAnexo() {
  let tel = String(clienteSeleccionado.value?.telefono ?? '').replace(/\D/g, '')
  if (tel.length === 10) tel = `57${tel}`
  const url = `https://wa.me/${tel}?text=${encodeURIComponent(mensajeWhatsAppAnexo())}`
  window.open(url, '_blank', 'noopener')
}
async function enviarCorreoAnexo() {
  if (!anexo.value?.id || enviandoAnexoEmail.value) return
  enviandoAnexoEmail.value = true
  try {
    const { data } = await enviarAnexoEmail(anexo.value.id, emailAnexo.value.trim())
    toast.success(data.message ?? 'Enviado.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo enviar el correo.')
  } finally {
    enviandoAnexoEmail.value = false
  }
}
async function copiarEnlaceAnexo() {
  try {
    await navigator.clipboard.writeText(anexo.value.url)
    toast.success('Enlace copiado.')
  } catch {
    toast.info(anexo.value.url)
  }
}
async function verPdfAnexo() {
  try {
    const res = await pdfAnexo(anexo.value.id)
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank')
  } catch {
    toast.error('No se pudo abrir el PDF del anexo.')
  }
}

// Esperar la firma del cliente: al instante por el canal del anexo y, por si
// la conexión en vivo se cae, preguntando cada pocos segundos.
let _canalAnexo = null
let _sondeoAnexo = null
async function refrescarAnexo() {
  if (!anexo.value?.id) return
  try {
    const { data } = await getAnexo(anexo.value.id)
    const antes = anexo.value
    ponerAnexo(data)
    // Se creó sola al firmar: a la orden.
    if (data.orden_id && data.estado === 'firmado') {
      return irALaOrdenCreada(data.orden_id, `${data.nombre_firmante ?? 'El cliente'} firmó y se creó la orden ✓`)
    }
    if (antes?.estado !== 'firmado' && data.estado === 'firmado') {
      toast.success(`${data.nombre_firmante ?? 'El cliente'} firmó ✓${data.crear_al_firmar ? ' Creando la orden…' : ''}`)
    }
    if (data.orden_auto_estado === 'fallo' && antes?.orden_auto_estado !== 'fallo') {
      toast.error(`La orden no se pudo crear sola: ${data.orden_auto_error ?? ''}`)
    }
  } catch { /* se vuelve a intentar en el siguiente sondeo */ }
}
// Firmado y creándose sola (está en la cola): se sigue preguntando hasta
// que aparezca la orden o el motivo por el que no se pudo.
const esperandoOrdenSola = computed(() =>
  anexo.value?.estado === 'firmado' && !!anexo.value.crear_al_firmar && !anexo.value.orden_id && !anexo.value.orden_auto_estado
)
function dejarDeEsperarAnexo() {
  if (_canalAnexo && window.Echo) window.Echo.leave(_canalAnexo)
  _canalAnexo = null
  clearInterval(_sondeoAnexo)
  _sondeoAnexo = null
}
watch(() => [anexo.value?.id, anexo.value?.estado, esperandoOrdenSola.value], ([id, estado, creandose]) => {
  dejarDeEsperarAnexo()
  if (!id || (estado !== 'pendiente' && !creandose)) return
  if (window.Echo) {
    _canalAnexo = `anexo.${id}`
    window.Echo.private(_canalAnexo).listen('.anexo.firmado', refrescarAnexo)
  }
  _sondeoAnexo = setInterval(() => {
    if (document.visibilityState === 'visible') refrescarAnexo()
  }, 5000)
}, { immediate: true })
onBeforeUnmount(dejarDeEsperarAnexo)

// Retomar la espera al escoger el cliente. Si la página se recargó, Android
// cerró la app, se siguió desde un borrador o desde otro aparato, la pantalla
// no sabía que ya se le había mandado el enlace: volvía a ofrecer "Enviar",
// y mandarlo otra vez dejaba sin servir el que el cliente tenía en el
// WhatsApp (y su firma nunca aparecía aquí). El servidor sabe cuál está en
// curso. No se sabe qué versión de la orden vio (`lo_que_vio` null): si
// cambió, el servidor lo dice al crearla y sale "Enviar de nuevo".
watch(() => clienteSeleccionado.value?.id, async (id) => {
  if (!id || anexo.value || modoCotizacion.value) return
  try {
    const { data } = await anexoEnCurso(id)
    // Mientras tanto se pudo cambiar de cliente o poner otro anexo.
    if (!data?.id || anexo.value || clienteSeleccionado.value?.id !== id) return
    ponerAnexo(data)
    emailAnexo.value = clienteSeleccionado.value?.email ?? ''
    toast.info(data.estado === 'firmado'
      ? `${data.nombre_firmante ?? 'El cliente'} ya había firmado el enlace que le mandaste.`
      : 'El enlace que le mandaste a este cliente sigue esperando su firma.')
  } catch { /* sin conexión: se puede enviar como siempre */ }
})

// Foto del anexo firmado (solo presencial)
const anexoFotoFile      = ref(null)
const anexoFotoUrl       = ref('')
const anexoFotoPreview   = ref('')
const subiendoAnexo      = ref(false)

// El anexo de garantías es obligatorio en la venta presencial (dueño,
// 2026-10-16): firmado aquí en el sistema o la foto del papel. En una
// restauración es opcional (la garantía es de lo que se vende), y con precio
// por consultar se pide al confirmar la cotización. El servidor lo vuelve a
// revisar al crear la orden (OrdenController::store).
const exigeAnexo = computed(() =>
  canal.value === 'fisica' && tipoOrden.value !== 'restauracion' && !hayItemsCotizar.value && !modoCotizacion.value
)
const tieneAnexo = computed(() =>
  anexo.value?.estado === 'firmado' || !!anexoFotoFile.value || !!anexoFotoUrl.value
)
// La declaración de diseños especiales se pide donde se pide el anexo, si hay
// productos que la piden: firmada aquí con el anexo, o la foto del papel.
const exigeDeclaracion = computed(() => exigeAnexo.value && itemsDeclaracion.value.length > 0)
const tieneDeclaracion = computed(() =>
  (anexo.value?.estado === 'firmado' && !!anexo.value.declaracion && !declaracionDesactualizada.value)
  || !!declaracionFotoFile.value || !!declaracionFotoUrl.value
)
watch(anexoFotoFile, (file) => {
  if (anexoFotoPreview.value) URL.revokeObjectURL(anexoFotoPreview.value)
  anexoFotoPreview.value = file ? URL.createObjectURL(file) : ''
  anexoFotoUrl.value = ''
})


const departamentoEnvio    = ref('')
const ciudadEnvio          = ref('')
const direccionEnvio       = ref('')

// Fecha mínima = hoy (para el date-picker de los ítems)
const hoy = hoyBogota()

// Visor único: foto en grande con Descargar (JPG) y Compartir.
const { abrirFoto } = useVisorFoto()
function verFoto(p) {
  abrirFoto([p?.foto_url, p?.foto_url_2], { nombre: p?.nombre, detalle: p?.categoria })
}

const metodosOpts = [
  { value: 'efectivo',      label: 'Efectivo' },
  { value: 'transferencia', label: 'Transferencia' },
  { value: 'tarjeta',       label: 'Tarjeta' },
  { value: 'addi',          label: 'Addi' },
  { value: 'otro',          label: 'Otro' },
]

/**
 * Precio unitario ya con el descuento del ítem aplicado. El descuento se puede
 * escribir en pesos (por unidad) o en porcentaje; el resultado nunca baja de 0.
 *
 * Primero va la promoción de la tienda, si el producto tiene una, y el
 * descuento que ponga el vendedor se aplica sobre lo que queda (el % de
 * descuento es del precio de promoción, no del de lista).
 */
function precioEfectivo(item) {
  if (item._regalo) return 0
  const base  = (item.precio_unitario ?? 0) - rebajaDePromo(promoDe(item), item)
  const valor = Number(item._descuento_valor) || 0
  if (!valor) return base

  const rebaja = (item._descuento_modo ?? 'monto') === 'pct'
    ? Math.round(base * valor / 100)
    : Math.round(valor)

  return Math.max(0, base - rebaja)
}

/** Cuánto se le rebajó a una unidad de este ítem, en pesos. */
function descuentoItemMonto(item) {
  if (item._regalo) return 0
  return Math.max(0, (item.precio_unitario ?? 0) - precioEfectivo(item))
}

/**
 * El descuento propio del producto (sin la promoción), como lo guarda el
 * servidor: en la misma unidad que el precio (piezas si va en juego) y el %
 * si se escribió en %. El precio ya va rebajado; esto es para que el detalle,
 * el PDF y la imagen digan cuánto se le descontó, y para seguir el borrador
 * con el descuento puesto (antes se perdía).
 */
function descuentoParaEnviar(item) {
  if (item._regalo || item._cotizarPrecio) return {}
  const base  = (item.precio_unitario ?? 0) - rebajaDePromo(promoDe(item), item)
  const monto = Math.max(0, base - precioEfectivo(item))
  if (!(monto > 0)) return {}
  const n = item._piezas_por_juego
  const porUnidad = n && item._por_juego ? Math.round(monto / n * 100) / 100 : monto
  const pct = (item._descuento_modo ?? 'monto') === 'pct' ? Math.min(100, Number(item._descuento_valor) || 0) : 0
  return { descuento_unitario: porUnidad, ...(pct > 0 ? { descuento_pct: pct } : {}) }
}

/** Pesos con separador de miles, sin decimales: 1.020.000 */
function pesos(v) {
  return new Intl.NumberFormat('es-CO').format(Math.round(Number(v) || 0))
}

// Marca/desmarca un ítem como regalo (cortesía). Un regalo vale $0 pero igual
// descuenta inventario si es un producto de stock (se entrega una unidad real).
function toggleRegalo(item) {
  item._regalo = !item._regalo
  if (item._regalo) {
    item._cotizarPrecio = false
    item._descuento_valor = 0
  }
}

const subtotalItems = computed(() =>
  items.value.reduce((s, i) => i._cotizarPrecio ? s : s + i.cantidad * precioEfectivo(i), 0)
)

// Para mostrar cuánto se rebajó en total (usuario, 2026-12-03: "al final no
// me dice cuánto es el total de descuento en porcentaje y dinero"). Solo
// informa: lo que se cobra sigue saliendo de precioEfectivo y valorTotal.
// Sin lo que espera precio ni los obsequios (no tienen precio de lista que rebajar).
const itemsConPrecio = computed(() => items.value.filter(i => !i._cotizarPrecio && !i._regalo))
/** Lo que valdría todo a precio de lista, sin promociones ni descuentos. */
const precioListaItems = computed(() =>
  itemsConPrecio.value.reduce((s, i) => s + i.cantidad * (Number(i.precio_unitario) || 0), 0)
)
/** Lo rebajado por las promociones de la tienda. */
const rebajaPromociones = computed(() =>
  itemsConPrecio.value.reduce((s, i) => s + i.cantidad * Math.min(Number(i.precio_unitario) || 0, rebajaDePromo(promoDe(i), i)), 0)
)
/**
 * Todo lo rebajado sobre el precio de lista: promociones, cada producto, el
 * descuento al total y el de efectivo. Lo que espera precio no entra.
 */
const descuentoGeneral = computed(() => Math.max(0, precioListaItems.value - (Number(valorTotal.value || 0) - costoEnvio.value)))
/** Lo rebajado producto por producto por el vendedor (sin la promoción). */
const descuentoEnProductos = computed(() =>
  Math.max(0, precioListaItems.value - rebajaPromociones.value
    - itemsConPrecio.value.reduce((s, i) => s + i.cantidad * precioEfectivo(i), 0))
)
// ── Descuento global al total ────────────────────────────────────────────────
// Se puede escribir en pesos o en porcentaje: el vendedor negocia "te descuento
// cien mil", no "te descuento 7,4%". Lo que se guarda siempre es el monto.
const descuentoModo  = ref('monto')   // 'monto' | 'pct'
const descuentoInput = ref(0)

/**
 * Un porcentaje por encima de 100 no significa nada, y sin tope se cuela un
 * error caro: escribir "90000" pensando en $90.000 mientras el campo está en %
 * daba 90.000% → se recortaba a 100% y la orden quedaba en $0 sin avisar.
 */
function pctValido(v) {
  return Math.min(Math.max(0, Number(v) || 0), 100)
}

const descuentoTotal = computed(() => {
  const v = Number(descuentoInput.value) || 0
  const bruto = descuentoModo.value === 'pct'
    ? montoDePct(pctValido(v), subtotalItems.value)
    : Math.round(Math.max(0, v))
  return Math.min(bruto, subtotalItems.value)
})

const descuentoPct = computed(() => pctDeMonto(descuentoTotal.value, subtotalItems.value))

// Descuento condicionado: solo vale si paga en efectivo o transferencia. Se
// calcula sobre la base ya rebajada por el descuento comercial, igual que en el
// backend, que es quien manda el cálculo final.
const descuentoCondModo  = ref('monto')
const descuentoCondInput = ref(0)

const baseCondicionado = computed(() =>
  Math.max(0, subtotalItems.value - descuentoTotal.value)
)

// El anticipo con tarjeta, Addi u "otro" hace perder el descuento desde el
// principio: el servidor no lo da al crear la orden (OrdenController::store,
// mismos medios). Antes la pantalla lo seguía mostrando y el cliente firmaba
// ese total; al crear la orden no cuadraba y pedía firmar otra vez, en bucle.
const anticipoPierdeDescuento = computed(() => {
  // (lo de "esperando precio" se mira directo: hayItemsCotizar se declara más abajo)
  if (modoGuardarBorrador.value || items.value.some(i => i._cotizarPrecio) || !(Number(anticipo_monto.value) > 0)) return false
  const metodos = pagoSplit.value
    ? [
        (Number(anticipo_monto1_input.value) || 0) > 0 ? anticipo_metodo.value : null,
        Number(anticipo_monto.value) - (Number(anticipo_monto1_input.value) || 0) > 0 ? anticipo_metodo2.value : null,
      ].filter(Boolean)
    : [anticipo_metodo.value]
  return metodos.some(m => !['efectivo', 'transferencia'].includes(m))
})

const descuentoCondicionado = computed(() => {
  if (anticipoPierdeDescuento.value) return 0
  const v = Number(descuentoCondInput.value) || 0
  const bruto = descuentoCondModo.value === 'pct'
    ? montoDePct(pctValido(v), baseCondicionado.value)
    : Math.round(Math.max(0, v))
  return Math.min(bruto, baseCondicionado.value)
})

/**
 * Se escribió más descuento del que cabe: el monto se recortó. Antes se
 * recortaba en silencio y el vendedor no se enteraba de que el total quedó en
 * cero hasta ver la orden guardada.
 */
const descuentoRecortado = computed(() => {
  const v = Number(descuentoCondInput.value) || 0
  if (baseCondicionado.value <= 0) return false
  // Se mira el valor CRUDO, antes de toparlo: 90000 en % ya viene recortado a
  // 100 y sin esto pasaría por un descuento normal.
  return descuentoCondModo.value === 'pct'
    ? v > 100
    : Math.round(v) > baseCondicionado.value
})

/** El total quedaría en cero: casi siempre es un error de digitación. */
const totalEnCero = computed(() =>
  subtotalItems.value > 0 && valorTotal.value - costoEnvio.value === 0
)

const descuentoCondicionadoPct = computed(() =>
  pctDeMonto(descuentoCondicionado.value, baseCondicionado.value)
)

// ── Flete (costo de envío) ────────────────────────────────────────────────────
// Usuario, 2026-12-04: un agregado que se le cobra al cliente. Va al final,
// entero: ningún descuento lo rebaja, y no es venta (no suma a la meta ni a la
// bonificación; eso lo cuenta el servidor, ver Orden::costoEnvio).
const costoEnvioInput = ref(0)
const costoEnvio = computed(() => Math.round(Math.max(0, Number(costoEnvioInput.value) || 0)))

const valorTotal = computed(() =>
  Math.max(0, baseCondicionado.value - descuentoCondicionado.value) + costoEnvio.value
)

// Con precio por consultar no se usa: todavía no se sabe cuánto vale la orden.
const saldoUsado = computed(() => items.value.some(i => i._cotizarPrecio) ? 0
  : saldosFavor.value.reduce((t, s) => t + (Number(s.monto) || 0), 0))

// Lo que falta que pague hoy para llegar al anticipo: el saldo a favor ya cuenta.
const minimoAnticipo = computed(() =>
  Math.max(0, Math.ceil(valorTotal.value * anticipo_pct.value / 100) - saldoUsado.value)
)

// Al usar o quitar saldo, el anticipo que estaba en el mínimo se acomoda solo; el
// que se escribió a mano se respeta, salvo que ya no quepa.
function ponerSaldos(lista) {
  const minimoDeAntes = minimoAnticipo.value
  saldosFavor.value = lista
  if (step.value !== 3) return
  const monto = Number(anticipo_monto.value) || 0
  const cabe  = Math.max(0, valorTotal.value - saldoUsado.value)
  if (monto === minimoDeAntes) anticipo_monto.value = minimoAnticipo.value
  else if (monto > cabe)       anticipo_monto.value = cabe
}

// Si hay ítems con cotización pendiente, el anticipo mínimo es 0
// (no se puede cobrar anticipo de un precio desconocido)
const minimoAnticipofEfectivo = computed(() =>
  hayItemsCotizar.value ? 0 : minimoAnticipo.value
)

// Porcentaje que representa el monto actual sobre el total (para mostrar al vendedor)
const anticipoPctActual = computed(() => {
  const pagado = (Number(anticipo_monto.value) || 0) + saldoUsado.value
  if (!valorTotal.value || !pagado) return 0
  return Math.round((pagado / valorTotal.value) * 100)
})


// ── Cotización de costo durante la creación ───────────────────────────────────
const cotizarReceptorId   = ref(null)
const cotizarNotas        = ref('')
const receptoresCotizar   = ref([])
const cargandoReceptores  = ref(false)

const hayItemsCotizar = computed(() =>
  items.value.some(i => i._cotizarPrecio)
)

// "Se lo lleva ahora" es por producto: lo que ya existe —de inventario, o el
// mueble único que está en el local— puede salir con el cliente hoy; lo que
// hay que fabricar, no. Antes era de toda la orden y bloqueaba la venta si
// había algo para fabricar (el reloj con el comedor).
function sePuedeLlevar(i) {
  // El que se manda a cambiar de tela existe, pero se va a la fábrica.
  if (i._retapizar) return false
  // Sin tela escogida no se sabe cuál sale con el cliente.
  if (i._tela_por_definir) return false
  return !!i._producto_unico || (!i.es_personalizado && !!i.producto_id)
}
const itemsQueSePuedenLlevar = computed(() => items.value.filter(sePuedeLlevar))
const puedeEntregaInmediata  = computed(() => itemsQueSePuedenLlevar.value.length > 0)
const seLlevaTodo = computed(() =>
  items.value.length > 0 && items.value.every(i => sePuedeLlevar(i) && i._llevar_ahora)
)
const seLlevaAlgo = computed(() => items.value.some(i => sePuedeLlevar(i) && i._llevar_ahora))
// Separado solo cuando algo queda por entregar: lo que se lleva todo hoy no lo es.
const separadoActivo = computed(() => esSeparado.value && !seLlevaTodo.value)

// El interruptor de arriba marca (o desmarca) todo lo que se pueda llevar.
function marcarTodoParaLlevar(si) {
  entregaInmediata.value = si
  for (const i of items.value) if (sePuedeLlevar(i)) i._llevar_ahora = si
}
// Y si se desmarca uno a mano, el interruptor deja de decir "todo".
watch(() => items.value.map(i => sePuedeLlevar(i) && i._llevar_ahora), () => {
  const marcables = itemsQueSePuedenLlevar.value
  entregaInmediata.value = marcables.length > 0 && marcables.every(i => i._llevar_ahora)
}, { deep: true })

// "Lo recoge en la tienda" (usuario, 2026-11-28): el cliente queda de ir por
// él en unos días. No se entrega hoy ni va en el camión: la orden no entra a
// Despacho y, cuando llegue, se entrega desde el detalle con "Entregar ahora".
// Solo si todo ya existe (nada se fabrica ni se retapiza): lo del taller lo
// lleva el camión. Con la tela por definir sí: se recoge cuando la escojan.
function existeEnLaTienda(i) {
  if (i._retapizar) return false
  return !!i._producto_unico || (!i.es_personalizado && !!i.producto_id)
}
const puedeRecogerEnTienda = computed(() =>
  items.value.length > 0 && items.value.every(existeEnLaTienda) && !seLlevaTodo.value
)

watch(esCompartida, async (val) => {
  if (val) tiendaAbonadaId.value = null
  if (val && !vendedoresLista.value.length) {
    cargandoVendedores.value = true
    try {
      // También los que no son de ventas pero ayudan a cerrarlas (un
      // conductor con "Apto para compartir ventas" en su ficha).
      const { data } = await api.get('/asesores', { params: { con_ayudantes: 1 } })
      vendedoresLista.value = data.filter(v => v.puede_compartir !== false)
    } catch { vendedoresLista.value = [] }
    finally { cargandoVendedores.value = false }
  }
  if (!val) covendedorId.value = null
})

async function cargarReceptoresCotizar() {
  if (receptoresCotizar.value.length) return
  cargandoReceptores.value = true
  try {
    const { data } = await getReceptores()
    receptoresCotizar.value = data
  } catch { receptoresCotizar.value = [] }
  finally { cargandoReceptores.value = false }
}

async function irAPaso3() {
  // Lo que ya se había puesto (al volver del paso 2, o al seguir un borrador o
  // el respaldo) se respeta si todavía alcanza y cabe; si no, el mínimo. Antes
  // se pisaba siempre y el anticipo "no quedaba guardado".
  const puesto = Number(anticipo_monto.value) || 0
  if (!(puesto > 0 && puesto >= minimoAnticipo.value && puesto + saldoUsado.value <= valorTotal.value)) {
    anticipo_monto.value = minimoAnticipo.value
  }
  step.value = 3
  if (hayItemsCotizar.value) await cargarReceptoresCotizar()
}

// En una cotización se guarda desde el paso 2 y nunca se pasa al 3, que es
// donde vivía el bloque de consulta de costo. Por eso una cotización no podía
// preguntar el precio: los receptores se cargan aquí en cuanto hacen falta.
watch(hayItemsCotizar, (hay) => {
  if (hay && modoCotizacion.value) cargarReceptoresCotizar()
}, { immediate: true })

/**
 * Lo que tiene que estar bien antes de crear la orden. Aparte de submit()
 * para correrlo también antes de mostrar el resumen: no tiene sentido pedirle
 * al vendedor que revise algo que igual no se va a poder crear.
 * Devuelve false (y avisa por qué) si algo falta.
 */
/**
 * `paraFirmaRemota`: se va a mandar la orden con el enlace de firma (se crea
 * cuando el cliente firme). Se revisa todo lo mismo que al crearla, menos el
 * anexo y la declaración: eso es justamente lo que va a firmar.
 */
async function validarParaCrear({ paraFirmaRemota = false } = {}) {
  if (clienteRequiereCompletar.value && !modoGuardarBorrador.value) {
    toast.error('Completa los datos del cliente antes de crear la orden.')
    return false
  }

  const sinPrecio = items.value.filter(i => (i.es_personalizado || i._retapizar) && !i.precio_unitario && !i._cotizarPrecio && !i._regalo)
  if (sinPrecio.length) {
    toast.error(`${sinPrecio.length} producto(s) sin precio. Usa el cotizador IA, ingresa el precio manualmente, o activa "Consultar precio".`)
    return false
  }

  // Sin tela nueva el taller no sabe qué hacerle al sofá.
  const sinTelaNueva = items.value.filter(i => esCambioTela(i) && !telaResumidaCampo(i, 'tela'))
  if (sinTelaNueva.length) {
    toast.error(`Elige la tela nueva de "${sinTelaNueva[0].nombre}" para mandarlo a retapizar.`)
    return false
  }

  // Lo mismo con el color o el arreglo: sin decir qué, el taller no sabe qué hacerle.
  const sinQueHacer = items.value.filter(i => i._retapizar && !esCambioTela(i) && !(i.specs_notas ?? '').trim())
  if (sinQueHacer.length) {
    toast.error(`Di qué hay que hacerle a "${sinQueHacer[0].nombre}" en la fábrica.`)
    return false
  }

  if (hayItemsCotizar.value && !consultaYaPedida.value && !cotizarReceptorId.value) {
    toast.error('Selecciona a quién enviar la consulta de costo antes de continuar.')
    return false
  }

  if (esCompartida.value && !covendedorId.value) {
    toast.error('Selecciona el co-vendedor para la venta compartida.')
    return false
  }

  if (!paraFirmaRemota && !modoGuardarBorrador.value && exigeAnexo.value && !tieneAnexo.value) {
    toast.error('Falta el anexo de garantías: que el cliente lo firme aquí en el sistema o sube la foto del anexo firmado en papel.')
    return false
  }
  if (!paraFirmaRemota && !modoGuardarBorrador.value && exigeDeclaracion.value && !tieneDeclaracion.value) {
    toast.error(declaracionDesactualizada.value
      ? 'Cambiaron los productos especiales después de que el cliente firmó: que firme otra vez o sube la foto de la declaración en papel.'
      : 'Falta la declaración de diseños especiales: que el cliente la firme con el anexo o sube la foto de la declaración en papel.')
    return false
  }

  if (!modoGuardarBorrador.value && saldoUsado.value > 0) {
    const pasado = saldosFavor.value.find(s => Number(s.monto) > Number(s.a_favor) + 0.5)
    if (pasado) {
      toast.error(`En la orden ${pasado.referencia} solo hay $${pesos(pasado.a_favor)} a favor.`)
      return false
    }
    if (saldoUsado.value + (Number(anticipo_monto.value) || 0) > valorTotal.value + 0.5) {
      toast.error('El saldo a favor más lo que paga ahora es más de lo que vale la orden. Baja uno de los dos.')
      return false
    }
  }

  if (!modoGuardarBorrador.value && comprobantesRequeridos.value === 2 && faltanComprobantes.value) {
    toast.error('El pago va en dos métodos: sube el comprobante de cada uno.')
    return false
  }

  // Lo de stock que no alcanza se frena aquí, con el nombre del producto. Antes
  // pasaba hasta el servidor y volvía "Stock insuficiente para variante ID 36":
  // el vendedor veía el producto "con stock" (la lista suma todas las medidas o
  // telas) y no sabía cuál del carrito era. El borrador no aparta stock, así
  // que no se frena; sin dato de stock (null) decide el servidor.
  if (!modoGuardarBorrador.value) {
    const sinStock = items.value.find(i =>
      !i.es_personalizado && i.producto_id && !i._producto_unico &&
      i.stock_libre != null && i.cantidad > stockEnUnidad(i)
    )
    if (sinStock) {
      const que = sinStock.variante_label ? `${sinStock.nombre} (${sinStock.variante_label})` : sinStock.nombre
      const libre = stockEnUnidad(sinStock)
      toast.error(libre > 0
        ? `De "${que}" solo hay ${libre} en esa tienda y llevas ${sinStock.cantidad}. Baja la cantidad, escoge otra tienda o mándalo a fabricar.`
        : `"${que}" no tiene stock en esa tienda. Cambia la medida o la tela, escoge otra tienda o mándalo a fabricar.`)
      return false
    }
  }

  // Validar disponibilidad de tela para lo que el taller va a tapizar: lo que
  // se fabrica bajo pedido, lo que se personaliza con tela y lo que se manda
  // a cambiar de tela. Con el descuento automático encendido (Telas →
  // Consumo por producto) el servidor además dice cuántos metros necesita
  // el producto y si alcanzan; el mismo control lo repite al crear la orden.
  for (const item of items.value) {
    // Lo que seguro se tapiza en el taller se valida como siempre: que haya
    // algo. Un personalizado con tela elegida solo se frena si el servidor
    // sabe cuánto gasta y no alcanza; sin eso sigue pasando como antes.
    const tapizaSeguro = (item._fabricar_pedido && item._esTapizado) || esCambioTela(item)
    if (!tapizaSeguro && !(item.es_personalizado && item.producto_id)) continue
    const sel = item._telaSelections?.tela
    if (!sel || !sel.tipo || sel.tipo === 'Otro' || sel.marca === 'Otro' || !sel.color) continue
    try {
      const { data: tv } = await api.get('/inventario-telas/validar', {
        params: {
          marca: sel.marca, tipo: sel.tipo, color: sel.color,
          producto_id: item.producto_id || undefined, config_id: item._config_id || undefined, cantidad: item.cantidad,
        },
      })
      if (tapizaSeguro && !tv.disponible) {
        toast.error(`No hay metros disponibles de "${sel.tipo} – ${sel.color}". Elige otra tela o contacta al encargado.`)
        return false
      }
      if (tv.metros_necesarios != null && !tv.suficiente) {
        toast.error(`"${item.nombre}" ×${item.cantidad} necesita ${tv.metros_necesarios} m de "${sel.tipo} – ${sel.color}" y solo hay ${tv.metros} m libres. Elige otra tela o recarga el inventario de telas.`)
        return false
      }
    } catch {
      // No bloquear si falla la validación por error de red
    }
  }

  return true
}

// ── Revisar antes de crear ───────────────────────────────────────────────────
// "Crear orden" no crea de una: muestra todo lo que se va a guardar —cliente,
// productos, precios, descuentos, anticipo, si es FV2…— para que el vendedor
// lo revise con calma. "Volver" deja todo como estaba para corregir; solo
// "Confirmar y crear" la crea.
const mostrarResumen = ref(false)

const METODO_LABEL = { efectivo: 'Efectivo', transferencia: 'Transferencia', tarjeta: 'Tarjeta', addi: 'Addi', otro: 'Otro' }

// Con el pago dividido en dos métodos hay dos comprobantes. Ya se podían subir
// varias fotos, pero la segunda se agregaba con un enlace chiquito que nadie
// veía (y desde la cámara sale una foto a la vez): parecía que solo dejaba
// una. Ahora se pide cada comprobante con el pago al que corresponde.
const pagosDivididos = computed(() => {
  if (!pagoSplit.value) return null
  const monto1 = Number(anticipo_monto1_input.value) || 0
  return [
    { metodo: METODO_LABEL[anticipo_metodo.value]  ?? anticipo_metodo.value,  monto: monto1 },
    { metodo: METODO_LABEL[anticipo_metodo2.value] ?? anticipo_metodo2.value, monto: Math.max(0, (Number(anticipo_monto.value) || 0) - monto1) },
  ]
})

/** El pago cuyo comprobante sigue, mientras falte alguno de los dos. */
const pagoSinComprobante = computed(() => {
  const pagos = pagosDivididos.value
  const n = facturaFotos.value.length
  return pagos && n < pagos.length ? { n: n + 1, ...pagos[n] } : null
})

// Pago dividido de verdad (los dos montos con algo y sin precios por
// consultar, que es cuando se registran los dos abonos): un comprobante por
// pago. Si no, basta uno, como siempre.
const comprobantesRequeridos = computed(() =>
  pagosDivididos.value && !hayItemsCotizar.value && pagosDivididos.value.every(p => p.monto > 0) ? 2 : 1
)
// Si hoy no paga nada y el anticipo sale del saldo a favor, no hay comprobante que pedir.
const soloConSaldo = computed(() => saldoUsado.value > 0 && !(Number(anticipo_monto.value) > 0))
const faltanComprobantes = computed(() => !soloConSaldo.value && facturaFotos.value.length < comprobantesRequeridos.value)

// Todo sale de lo que ya calcula la pantalla (precioEfectivo, valorTotal…):
// el resumen tiene que decir exactamente lo que se va a guardar.
const resumenOrden = computed(() => {
  const c = clienteSeleccionado.value
  const productos = items.value.map(i => {
    const etiquetas = []
    if (i._regalo)                                 etiquetas.push('Obsequio')
    if (i._cotizarPrecio)                          etiquetas.push('Precio por consultar')
    // La restauración va primero: obsequiada o no, es restauración, no diseño especial.
    if (i._es_restauracion)                        etiquetas.push('Restauración')
    else if (i._producto_unico)                    etiquetas.push('Mueble único')
    else if (i.producto_id === null)               etiquetas.push('Diseño especial')
    else if (i._fabricar_pedido)                   etiquetas.push('Para fabricar')
    else if (i.es_personalizado)                   etiquetas.push('Personalizado')
    if (i._retapizar)                              etiquetas.push(`Llevar a fábrica: ${trabajoInfo(i).label}`)
    if (sePuedeLlevar(i) && i._llevar_ahora)       etiquetas.push('Se lo lleva hoy')
    if (i.tienda_origen)                           etiquetas.push(`Sale de ${i.tienda_origen}`)
    return {
      nombre:    i.nombre,
      variante:  [i.variante_label, textoJuegoItem(i)].filter(Boolean).join(' · ') || null,
      cantidad:  i.cantidad,
      precio:    i._cotizarPrecio ? null : Number(i.precio_unitario || 0),
      final:     i._cotizarPrecio ? null : precioEfectivo(i),
      rebaja:    i._cotizarPrecio ? 0 : descuentoItemMonto(i),
      subtotal:  i._cotizarPrecio ? null : i.cantidad * precioEfectivo(i),
      etiquetas,
      detalle:   [telaResumidaCampo(i, 'tela'), (i.specs_notas ?? '').trim()].filter(Boolean).join(' · ') || null,
    }
  })

  const conAnticipo = !hayItemsCotizar.value && Number(anticipo_monto.value) > 0
  const pagaHoy = !conAnticipo ? [] : pagoSplit.value
    ? [
        { monto: Number(anticipo_monto1_input.value) || 0, metodo: METODO_LABEL[anticipo_metodo.value] ?? anticipo_metodo.value },
        { monto: Math.max(0, Number(anticipo_monto.value) - (Number(anticipo_monto1_input.value) || 0)), metodo: METODO_LABEL[anticipo_metodo2.value] ?? anticipo_metodo2.value },
      ].filter(a => a.monto > 0)
    : [{ monto: Number(anticipo_monto.value), metodo: METODO_LABEL[anticipo_metodo.value] ?? anticipo_metodo.value }]
  const abonos = [
    ...pagaHoy,
    ...(saldoUsado.value > 0 ? saldosFavor.value.filter(s => Number(s.monto) > 0)
      .map(s => ({ monto: Number(s.monto), metodo: `Saldo a favor de la orden ${s.referencia}`, saldo: true })) : []),
  ]
  const anticipo = abonos.reduce((s, a) => s + a.monto, 0)

  return {
    cliente:     { nombre: c?.nombre ?? '—', telefono: c?.telefono ?? null, cedula: c?.cedula ?? null },
    tienda:      tiendas.value.find(t => t.id == tiendaId.value)?.nombre ?? '—',
    canal:       canalesopts.find(o => o.value === canal.value)?.label ?? canal.value,
    fv2:         esFv2.value ? { motivo: motivoSerie.value.trim() || null, sinIva: !!fv2SinIva.value } : null,
    compartida:  esCompartida.value ? (vendedoresLista.value.find(v => v.id === covendedorId.value)?.nombre ?? 'otro asesor') : null,
    abonadaA:    tiendaAbonadaId.value ? (tiendas.value.find(t => t.id == tiendaAbonadaId.value)?.nombre ?? null) : null,
    productos,
    subtotal:    subtotalItems.value,
    descuento:   Number(descuentoTotal.value) || 0,
    descuentoCondicionado: Number(descuentoCondicionado.value) || 0,
    flete:       costoEnvio.value,
    // Lo rebajado sumado, para el resumen (en pesos y % del precio de lista).
    descuentos: {
      lista:       precioListaItems.value,
      promociones: rebajaPromociones.value,
      productos:   descuentoEnProductos.value,
      general:     descuentoGeneral.value,
    },
    total:       valorTotal.value,
    hayCotizar:  hayItemsCotizar.value,
    consultaA:   hayItemsCotizar.value ? (receptoresCotizar.value.find(r => r.id === cotizarReceptorId.value)?.nombre ?? null) : null,
    abonos,
    anticipo,
    saldo:       Math.max(0, valorTotal.value - anticipo),
    fechaEntrega: separadoActivo.value ? null : (fechaSugeridaVendedor.value || null),
    separado:    separadoActivo.value,
    envio:       [direccionEnvio.value, ciudadEnvio.value, departamentoEnvio.value].map(s => (s ?? '').trim()).filter(Boolean).join(', ') || null,
    notas:       notas.value.trim() || null,
    fotosFactura: facturaFotos.value.length,
    firma:       tieneFirma.value,
    seLlevaTodo: seLlevaTodo.value,
    seLlevaAlgo: seLlevaAlgo.value,
    // Pasando una cotización a orden: de cuál sale y qué cambió.
    cotizacion:  borradorServidor.value?.cotizacion
      ? { ref: borradorServidor.value.ref, avisos: borradorServidor.value.avisos }
      : null,
  }
})

async function revisarAntesDeCrear() {
  if (submitting.value || subiendoFactura.value || cooldown.value > 0) return
  modoGuardarBorrador.value = false
  if (!(await validarParaCrear())) return
  if (!(await confirmarFechaDelTaller())) return
  mostrarResumen.value = true
  // Por detrás: el servidor hace la misma cuenta y anota si no cuadra (utils/testigoPrecios).
  avisarAlTestigo({
    tiendaId:     tiendaId.value,
    items:        items.value,
    precioDe:     precioEfectivo,
    descuento:    { modo: descuentoModo.value, valor: Number(descuentoInput.value) || 0 },
    condicionado: { modo: descuentoCondModo.value, valor: Number(descuentoCondInput.value) || 0 },
    anticipo: {
      monto:  Number(anticipo_monto.value) || 0,
      // Como anticipoPierdeDescuento: en dos medios, cada uno cuenta solo si lleva plata.
      medios: pagoSplit.value
        ? [
            (Number(anticipo_monto1_input.value) || 0) > 0 ? anticipo_metodo.value : null,
            Number(anticipo_monto.value) - (Number(anticipo_monto1_input.value) || 0) > 0 ? anticipo_metodo2.value : null,
          ].filter(Boolean)
        : [anticipo_metodo.value],
    },
    borrador:   modoGuardarBorrador.value,
    costoEnvio: costoEnvio.value,
    total:      valorTotal.value,
  })
}

function confirmarYCrear() {
  mostrarResumen.value = false
  submit()
}

async function submit() {
  if (submitting.value || subiendoFactura.value || cooldown.value > 0) return
  if (!(await validarParaCrear())) return

  submitting.value = true
  try {
    await subirComprobantesPendientes()

    // Bocetos/fotos de ítems personalizados (y del que se retapiza): subir
    // los que tengan blob pendiente
    await subirBocetosPendientes()

    // Foto del anexo firmado. También en el borrador, por lo mismo que el
    // comprobante: si ya se tomó, que siga ahí al continuarlo.
    if (anexoFotoFile.value && !anexoFotoUrl.value) {
      if (!(await fotoSigueAhi(anexoFotoFile.value))) {
        anexoFotoFile.value = null
        throw errorFotoPerdida('del anexo')
      }
      subiendoAnexo.value = true
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(anexoFotoFile.value), nombreParaSubir(anexoFotoFile.value, 'anexo'))
      fd.append('folder', 'facturas')
      const { data: uploadData } = await api.post('/upload/foto', fd, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      anexoFotoUrl.value  = uploadData.url
      subiendoAnexo.value = false
    }
    // La declaración de diseños especiales en papel, igual.
    if (declaracionFotoFile.value && !declaracionFotoUrl.value) {
      if (!(await fotoSigueAhi(declaracionFotoFile.value))) {
        declaracionFotoFile.value = null
        throw errorFotoPerdida('de la declaración')
      }
      subiendoDeclaracion.value = true
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(declaracionFotoFile.value), 'declaracion.jpg')
      fd.append('folder', 'facturas')
      const { data: uploadData } = await api.post('/upload/foto', fd, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      declaracionFotoUrl.value  = uploadData.url
      subiendoDeclaracion.value = false
    }

    // Firma del cliente: subir el blob dibujado en el canvas. También en el
    // borrador: si el cliente ya firmó, no se le vuelve a pedir al continuarlo.
    if (firmaBlob.value && !firmaUrl.value) {
      const fd = new FormData()
      fd.append('foto', firmaBlob.value, 'firma.png')
      fd.append('folder', 'firmas')
      const { data: uploadData } = await api.post('/upload/foto', fd, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      firmaUrl.value = uploadData.url
    }

    const { data } = await api.post('/ordenes', armarPayload())
    // Ya está en el servidor: el respaldo del teléfono sobra.
    await borradorLocal.borrar()

    // Crear consulta de costo si hay ítems marcados para cotizar (si el
    // borrador ya la tenía pedida, esa sigue: los ítems son los mismos).
    if (hayItemsCotizar.value && !consultaYaPedida.value && cotizarReceptorId.value && data?.id) {
      try {
        await crearConsulta({
          orden_id:          data.id,
          asignado_a_id:     cotizarReceptorId.value,
          notas_adicionales: cotizarNotas.value.trim() || null,
        })
      } catch { /* La orden se creó bien — la consulta puede reintentarse desde el detalle */ }
    }

    // Ya había llegado (un reintento con la misma clave): a la que existe.
    if (data?.orden_id) {
      if (data.ya_existia) toast.success(data.message ?? 'Esta orden ya se había registrado. No se creó otra.')
      router.push({ name: 'orden-detalle', params: { id: data.orden_id } })
    } else if (modoGuardarBorrador.value && data?.id) {
      if (enviarPdfAlGuardarBorrador.value) {
        const emailCliente = clienteSeleccionado.value?.email
        if (emailCliente) {
          try {
            await api.post(`/ordenes/${data.id}/reenviar-cotizacion`, { email: emailCliente })
            toast.success('Borrador guardado y cotización enviada por email.')
          } catch {
            toast.success('Borrador guardado. Comparte el PDF desde el detalle de la orden.')
          }
        } else {
          toast.success('Borrador guardado.')
        }
      } else {
        toast.success('Borrador guardado.')
      }
      router.push({ name: 'orden-detalle', params: { id: data.id } })
    } else if (borradorServidor.value && data?.id) {
      // Se terminó un borrador: a la orden, que es la que se venía siguiendo.
      toast.success('Orden confirmada.')
      router.push({ name: 'orden-detalle', params: { id: data.id } })
    } else {
      router.push({ name: 'ordenes' })
    }
  } catch (e) {
    const status = e.response?.status
    // El borrador ya lo confirmó alguien más (otra pestaña, el covendedor).
    if (status === 422 && borradorServidor.value && e.response?.data?.orden_id) {
      await borradorLocal.borrar()
      toast.error(e.response.data.message)
      router.push({ name: 'orden-detalle', params: { id: e.response.data.orden_id } })
      return
    }
    if (status === 409 && e.response?.data?.orden_id) {
      // Orden ya creada — ir a ella en vez de mostrar error
      await borradorLocal.borrar()
      router.push({ name: 'orden-detalle', params: { id: e.response.data.orden_id } })
      return
    }
    // El servidor dice que la orden ya no es la que el cliente firmó (pasa al
    // seguir un borrador: aquí no quedó guardado lo que vio). Se marca el
    // anexo como desactualizado para que salga el botón "Enviar de nuevo".
    if (e.response?.data?.codigo === 'anexo_desactualizado' && anexo.value) {
      anexo.value = { ...anexo.value, modo: 'remoto', lo_que_vio: '__cambio_servidor__' }
    }
    const errores = e.response?.data?.errors
    const detalle = errores ? ' · ' + Object.entries(errores).map(([k, v]) => `${k}: ${v[0]}`).join(', ') : ''
    // Sin respuesta del servidor no es lo mismo que un 422: puede ser que la
    // petición nunca salió (un error de JS armando la orden) o que se cortó
    // por tiempo. Decir cuál es lo que permite saber dónde buscar.
    let mensaje = e.response?.data?.message
    // Una foto que el teléfono ya borró no es falta de internet.
    if (e.fotoPerdida) mensaje = e.message
    if (!mensaje) {
      if (e.response) {
        mensaje = `Error del servidor (${e.response.status}) al crear la orden`
      } else if (e.isAxiosError) {
        // Reintentar desde esta misma pantalla es seguro: va con la misma
        // clave, así que si la orden sí quedó creada no se duplica.
        mensaje = e.code === 'ECONNABORTED'
          ? 'El servidor tardó demasiado en responder. Vuelve a darle desde aquí: si la orden ya quedó creada, te lleva a ella sin duplicarla.'
          : `Sin conexión con el servidor (${e.code ?? e.message}). Cuando vuelva el internet, dale otra vez desde aquí: si la orden ya quedó creada, te lleva a ella sin duplicarla.`
      } else {
        mensaje = `Error en la pantalla al armar la orden: ${e.message}`
      }
    }
    toast.error(mensaje + detalle)
    console.error('Error al crear la orden:', e, e.response?.data)
    // Cooldown de 4 segundos para evitar doble envío accidental
    cooldown.value = 4
    clearInterval(cooldownTimer)
    cooldownTimer = setInterval(() => {
      cooldown.value--
      if (cooldown.value <= 0) clearInterval(cooldownTimer)
    }, 1000)
  } finally {
    submitting.value = false
    subiendoFactura.value = false
    // Si la subida del anexo falla a mitad, el botón no se puede quedar
    // trabado en "subiendo".
    subiendoAnexo.value = false
    subiendoDeclaracion.value = false
    modoGuardarBorrador.value = false
    enviarPdfAlGuardarBorrador.value = false
  }
}

/**
 * Sube las fotos del comprobante que falten. También al guardar como
 * borrador: antes se saltaban, la foto se quedaba solo en el teléfono y al
 * seguir el borrador ya no estaba (había que tomarla otra vez). Lo que ya se
 * haya tomado se guarda; lo que falte se pide al confirmar. Una por una: si
 * se cae la red a mitad, las que ya subieron se quedan. Lo usa crear la orden
 * y también mandarla a firmar (la orden viaja con el enlace).
 */
async function subirComprobantesPendientes() {
  if (!facturaFotos.value.some(f => !f.url)) return
  subiendoFactura.value = true
  try {
    for (const f of [...facturaFotos.value]) {
      if (f.url) continue
      // Ya no está en el teléfono: se quita y se pide otra vez (ver
      // comprimirAlTomar). Reintentar con la misma nunca funcionaría.
      if (!(await fotoSigueAhi(f.file))) {
        removeFacturaFoto(facturaFotos.value.indexOf(f))
        throw errorFotoPerdida('del comprobante')
      }
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(f.file), nombreParaSubir(f.file, 'factura'))
      fd.append('folder', 'facturas')
      const { data: uploadData } = await api.post('/upload/foto', fd, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      f.url = uploadData.url
    }
  } finally {
    subiendoFactura.value = false
  }
}

/**
 * La orden tal como va a POST /ordenes. La misma para crearla aquí y para
 * guardarla con el enlace de firma (el servidor la crea cuando el cliente
 * firme, ver OrdenDelAnexo): si fueran dos armados distintos, la orden que se
 * crea sola podría no ser la que se ve aquí. Las fotos ya tienen que estar
 * subidas.
 */
function armarPayload() {
  return {
      clave_envio:          claveEnvio,
      borrador_id:          (!borradorServidor.value?.cotizacion && borradorServidor.value?.id) || undefined,
      cotizacion_id:        (borradorServidor.value?.cotizacion && borradorServidor.value.id) || undefined,
      cliente_id:           clienteSeleccionado.value.id,
      tienda_id:            tiendaId.value,
      canal:                canal.value,
      // De qué chat de Elena salió la venta (Reportes → Tablero, "Vendido desde Elena").
      conversacion_wa_id:   desdeRedes.value?.id || undefined,
      tipo:                 tipoOrden.value,
      anticipo_pct:         anticipo_pct.value,
      anticipo_monto:       (modoGuardarBorrador.value || hayItemsCotizar.value) ? 0 : anticipo_monto.value,
      anticipo_metodo:      anticipo_metodo.value,
      // Un borrador no registra el anticipo (va en $0), pero lo guarda para
      // seguirlo igual: antes al seguirlo volvía a $0 y en efectivo.
      anticipo_plan: modoGuardarBorrador.value ? {
        monto:       Number(anticipo_monto.value) || 0,
        metodo:      anticipo_metodo.value,
        referencia:  anticipo_referencia.value || undefined,
        partido:     !!pagoSplit.value,
        monto1:      Number(anticipo_monto1_input.value) || 0,
        metodo2:     anticipo_metodo2.value,
        referencia2: anticipo_referencia2.value || undefined,
        saldos:      saldosFavor.value.length ? saldosFavor.value : undefined,
      } : undefined,
      saldos_a_favor: (!modoGuardarBorrador.value && saldoUsado.value > 0)
        ? saldosFavor.value.filter(s => Number(s.monto) > 0).map(s => ({ orden_id: s.orden_id, monto: Number(s.monto) }))
        : undefined,
      anticipo_referencia:  pagoSplit.value ? undefined : (anticipo_referencia.value || undefined),
      ...(pagoSplit.value && !(modoGuardarBorrador.value || hayItemsCotizar.value) && anticipo_monto.value > 0 ? {
        anticipo_pagos: [
          { monto: anticipo_monto1_input.value,                                                      metodo: anticipo_metodo.value,  referencia: anticipo_referencia.value  || undefined },
          { monto: Math.max(0, anticipo_monto.value - anticipo_monto1_input.value), metodo: anticipo_metodo2.value, referencia: anticipo_referencia2.value || undefined },
        ].filter(p => p.monto > 0)
      } : {}),
      guardar_borrador:     modoGuardarBorrador.value || undefined,
      es_fv2:               esFv2.value || undefined,
      motivo_serie:         esFv2.value ? (motivoSerie.value.trim() || undefined) : undefined,
      fv2_sin_iva:          (esFv2.value && auth.usuario?.puede_fv2_sin_iva && fv2SinIva.value) || undefined,
      // Se manda el monto, no el %: si el vendedor escribió "100.000" el backend
      // debe guardar esos 100.000 exactos, no recalcularlos desde un % redondeado.
      descuento_condicionado_monto: Number(descuentoCondicionado.value) > 0
        ? Number(descuentoCondicionado.value)
        : undefined,
      // Solo cuando se lo lleva TODO (la marca vieja de toda la orden); lo
      // demás va producto por producto en `llevar_ahora`.
      entrega_inmediata:    seLlevaTodo.value || undefined,
      // Lo recoge en la tienda más tarde (el servidor lo vuelve a revisar).
      recoge_en_tienda:     (puedeRecogerEnTienda.value && recogeEnTienda.value) || undefined,
      descuento_total:      Number(descuentoTotal.value) > 0 ? Number(descuentoTotal.value) : undefined,
      // Siempre, también en 0: al seguir un borrador que lo tenía, quitarlo es mandarlo en 0.
      costo_envio:          costoEnvio.value,
      notas:                notas.value || undefined,
      fecha_sugerida_vendedor: separadoActivo.value ? undefined : (fechaSugeridaVendedor.value || undefined),
      // Prometió antes de lo que alcanza el taller y lo confirmó: el servidor lo anota.
      fecha_taller_sugerida: (prometeAntesDelTaller.value && !modoGuardarBorrador.value) ? tallerSugerida.value.fecha : undefined,
      es_separado:          separadoActivo.value || undefined,
      es_compartida:        esCompartida.value || undefined,
      tienda_abonada_id:    (tiendaAbonadaId.value && !esCompartida.value) ? tiendaAbonadaId.value : undefined,
      covendedor_id:        (esCompartida.value && covendedorId.value) ? covendedorId.value : undefined,
      factura_foto_url:     facturaFotoUrl.value  || undefined,
      factura_fotos:        facturaFotos.value.map(f => f.url).filter(Boolean),
      firma_url:            firmaUrl.value        || undefined,
      anexo_foto_url:       anexoFotoUrl.value    || undefined,
      declaracion_foto_url: declaracionFotoUrl.value || undefined,
      anexo_id:             anexo.value?.estado === 'firmado' ? anexo.value.id : undefined,
      departamento_envio:   departamentoEnvio.value || undefined,
      ciudad_envio:         ciudadEnvio.value || undefined,
      direccion_envio:      direccionEnvio.value || undefined,
      items: items.value.map((i) => ({
        // El que ya estaba en el borrador se actualiza en su sitio.
        id:                      (borradorServidor.value && i.id) || undefined,
        producto_id:             i.producto_id || undefined,
        nombre_custom:           i.nombre_custom || undefined,
        categoria_custom:        i.categoria_custom || undefined,
        variante_id:             i.variante_id || undefined,
        combo_config_id:         i._config_id  || undefined,
        // Qué se eligió, escrito: la medida de la cama, la tela. Sin esto la
        // orden y el PDF salían con el nombre del mueble a secas.
        variante_detalle:        i.variante_label || undefined,
        // Se sabe la medida, la tela se define después desde la orden.
        tela_por_definir:        (!i.variante_id && i._tela_por_definir) || undefined,
        tienda_origen_id:        i.tienda_origen_id || undefined,
        // En piezas si va en juego: así se cuenta el stock (ver lineaParaEnviar).
        ...lineaParaEnviar(i, i._cotizarPrecio ? 0 : precioEfectivo(i)),
        ...descuentoParaEnviar(i),
        es_personalizado:        i.es_personalizado,
        fabricar_pedido:         i._fabricar_pedido || undefined,
        es_restauracion:         i._es_restauracion || undefined,
        // Ya está hecho: el backend lo guarda sin crearle producción.
        producto_unico:          i._producto_unico || undefined,
        // De stock, pero se va a la fábrica a cambiarle la tela: el backend
        // lo aparta como catálogo y además le crea producción.
        retapizar:               (sePuedeRetapizar(i) && i._retapizar) || undefined,
        // Sale con el cliente hoy. Por producto: el reloj sí, el comedor no.
        llevar_ahora:            (sePuedeLlevar(i) && i._llevar_ahora) || undefined,
        // El obsequio se manda, no se deduce del precio: en $0 tambien esta
        // lo que todavia espera cotizacion, y son cosas distintas.
        es_regalo:               i._regalo || undefined,
        // Con qué promoción salió el precio (ya va rebajado arriba). La del
        // borrador se conserva: su precio ya la traía.
        promocion_id:            (promoDe(i)?.id ?? i._promocion_id) || undefined,
        fecha_entrega_prometida: i.fecha_entrega_prometida || undefined,
        specs_personalizacion:   specsParaGuardar(i),
        // Lo que el cliente aprueba en la declaración de diseños especiales.
        ficha_especial:          pideDeclaracion(i) ? (limpiarFicha(i.ficha_especial) ?? undefined) : undefined,
        boceto_urls:             (i.es_personalizado || i._retapizar) && i.boceto_urls.some(Boolean)
          ? i.boceto_urls.filter(Boolean)
          : undefined,
      })),
  }
}

/**
 * Guardar como cotización: no reserva stock, no pide firma ni anticipo y el
 * cliente puede quedar en blanco. Reusa el mismo carrito y los mismos ítems.
 */
async function submitCotizacion() {
  if (submitting.value) return

  if (!items.value.length) {
    toast.error('Agrega al menos un producto antes de guardar la cotización.')
    return
  }

  // Lo marcado "consultar precio" sí puede ir sin precio: para eso está la
  // consulta de costo de abajo. Antes se frenaba aquí y nunca se podía
  // guardar una cotización con algo por consultar.
  const sinPrecio = items.value.filter(i => !precioEfectivo(i) && !i._regalo && !i._cotizarPrecio)
  if (sinPrecio.length) {
    toast.error(`${sinPrecio.length} producto(s) sin precio. Ponle precio o marca "Consultar precio".`)
    return
  }

  // La cotización no guarda la marca de cambio de tela: al convertirla el
  // sofá saldría como venta de stock normal, sin pasar por la fábrica. Mejor
  // avisar que perderlo callado.
  if (items.value.some(i => i._retapizar)) {
    toast.error('Lo que se lleva a la fábrica solo se puede registrar como orden, no como cotización. Quita esa marca o crea la orden.')
    return
  }

  submitting.value = true
  try {
    // Bocetos pendientes de subir (mismo tratamiento que en una orden)
    for (const item of items.value) {
      if (!item.es_personalizado) continue
      for (let fi = 0; fi < item.boceto_blobs.length; fi++) {
        if (item.boceto_blobs[fi] && !item.boceto_urls[fi]) {
          const fd = new FormData()
          fd.append('foto', await comprimirImagen(item.boceto_blobs[fi]), fi === 0 ? 'boceto.jpg' : `boceto_${fi}.jpg`)
          fd.append('folder', 'bocetos')
          const { data: uploadData } = await api.post('/upload/foto', fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
          })
          item.boceto_urls[fi] = uploadData.url
        }
      }
    }

    const payload = {
      clave_envio:       claveEnvio,
      cliente_id:        clienteSeleccionado.value?.id || undefined,
      contacto_nombre:   clienteSeleccionado.value ? undefined : (contactoNombre.value.trim()   || undefined),
      contacto_telefono: clienteSeleccionado.value ? undefined : (contactoTelefono.value.trim() || undefined),
      contacto_email:    clienteSeleccionado.value ? undefined : (contactoEmail.value.trim()    || undefined),
      tienda_id:         tiendaId.value,
      canal:             canal.value,
      notas:             notas.value || undefined,
      descuento_total:   Number(descuentoTotal.value) > 0 ? Number(descuentoTotal.value) : undefined,
      // El de efectivo o transferencia también se cotiza (antes se perdía).
      descuento_condicionado_monto: Number(descuentoCondicionado.value) > 0 ? Number(descuentoCondicionado.value) : undefined,
      costo_envio:       costoEnvio.value > 0 ? costoEnvio.value : undefined,
      dias_vigencia:     Number(diasVigencia.value) || undefined,
      items: items.value.map((i) => ({
        producto_id:           i.producto_id || undefined,
        nombre_custom:         i.nombre_custom || undefined,
        categoria_custom:      i.categoria_custom || undefined,
        variante_id:           i.variante_id || undefined,
        combo_config_id:       i._config_id || undefined,
        variante_detalle:      i.variante_label || undefined,
        tienda_origen_id:      i.tienda_origen_id || undefined,
        // En piezas si va en juego (cantidad, precio y venta_juego).
        ...lineaParaEnviar(i, i._cotizarPrecio ? 0 : precioEfectivo(i)),
        ...descuentoParaEnviar(i),
        es_personalizado:      i.es_personalizado,
        fabricar_pedido:       i._fabricar_pedido || undefined,
        producto_unico:        i._producto_unico || undefined,
        // Lo mismo que en una orden: sin esto la restauración pasaba a orden
        // como venta, el obsequio como producto sin precio y la promoción y
        // la "tela por definir" se perdían.
        es_restauracion:       i._es_restauracion || undefined,
        es_regalo:             i._regalo || undefined,
        promocion_id:          (promoDe(i)?.id ?? i._promocion_id) || undefined,
        tela_por_definir:      (!i.variante_id && i._tela_por_definir) || undefined,
        specs_personalizacion: i.es_personalizado
          ? (() => {
              const s = { ...i.specs }
              for (const key of Object.keys(i._telaSelections ?? {})) {
                const tela = telaResumidaCampo(i, key)
                if (tela) s[key] = tela
              }
              if (i.specs_notas) s.notas = i.specs_notas
              return Object.keys(s).length ? s : undefined
            })()
          : undefined,
        ficha_especial: pideDeclaracion(i) ? (limpiarFicha(i.ficha_especial) ?? undefined) : undefined,
        boceto_urls: i.es_personalizado && i.boceto_urls.some(Boolean)
          ? i.boceto_urls.filter(Boolean)
          : undefined,
      })),
    }

    const { data } = await api.post('/cotizaciones', payload)
    await borradorLocal.borrar()

    // Ya había llegado (un reintento): se va a la que existe, sin pedir otra
    // vez la consulta de costo.
    if (data?.ya_existia && data?.cotizacion_id) {
      toast.success(data.message ?? 'Esta cotización ya se había registrado.')
      router.push({ name: 'cotizacion-detalle', params: { id: data.cotizacion_id } })
      return
    }

    // Preguntar el costo de lo que va sin precio. En una cotización el precio
    // que responda el taller entra directo al documento: no hay nada que el
    // cliente tenga que aceptar todavía.
    if (hayItemsCotizar.value && cotizarReceptorId.value && data?.id) {
      try {
        await crearConsulta({
          orden_id:          data.id,
          asignado_a_id:     cotizarReceptorId.value,
          notas_adicionales: cotizarNotas.value.trim() || null,
        })
        toast.success(`Cotización ${data.cotizacion_ref ?? ''} creada · consulta de costo enviada.`)
      } catch {
        toast.success(`Cotización ${data.cotizacion_ref ?? ''} creada. La consulta de costo se puede pedir desde el detalle.`)
      }
    } else {
      toast.success(`Cotización ${data.cotizacion_ref ?? ''} creada.`)
    }

    router.push({ name: 'cotizacion-detalle', params: { id: data.id } })
  } catch (e) {
    const errores = e.response?.data?.errors
    const detalle = errores ? ' · ' + Object.entries(errores).map(([k, v]) => `${k}: ${v[0]}`).join(', ') : ''
    toast.error((e.response?.data?.message ?? 'Error al crear la cotización') + detalle)
  } finally {
    submitting.value = false
  }
}

async function submitBorrador(enviarPdf = false) {
  if (submitting.value) return
  if (!items.value.length) {
    toast.error('Agrega al menos un producto antes de guardar el borrador.')
    return
  }
  modoGuardarBorrador.value = true
  enviarPdfAlGuardarBorrador.value = enviarPdf
  await submit()
}

async function iniciarBorradorConEnvio() {
  if (submitting.value) return
  if (!items.value.length) {
    toast.error('Agrega al menos un producto antes de guardar el borrador.')
    return
  }
  const tieneContacto = clienteSeleccionado.value?.email || clienteSeleccionado.value?.telefono
  if (tieneContacto) {
    await submitBorrador(true)
    return
  }
  borradorEmailInput.value = ''
  borradorTelefonoInput.value = ''
  borradorNecesitaContacto.value = true
}

async function guardarContactoYBorrador() {
  const email    = borradorEmailInput.value.trim()
  const telefono = borradorTelefonoInput.value.trim()
  if (!email && !telefono) {
    toast.error('Ingresa el email o teléfono del cliente.')
    return
  }
  guardandoContactoBorrador.value = true
  try {
    const patch = {}
    if (email)    patch.email    = email
    if (telefono) patch.telefono = telefono
    await updateCliente(clienteSeleccionado.value.id, patch)
    clienteSeleccionado.value = { ...clienteSeleccionado.value, ...patch }
    borradorNecesitaContacto.value = false
    await submitBorrador(true)
  } catch {
    toast.error('No se pudo guardar el contacto del cliente.')
  } finally {
    guardandoContactoBorrador.value = false
  }
}

async function onFacturaFotoChange(e) {
  const archivos = Array.from(e.target.files ?? [])
  e.target.value = ''
  for (const original of archivos) {
    if (facturaFotos.value.length >= 10) break
    const file = await comprimirAlTomar(original)
    facturaFotos.value.push({ file, preview: URL.createObjectURL(file), url: '' })
  }
}

async function onAnexoFotoChange(e) {
  const original = e.target.files[0]
  e.target.value = ''
  if (original) anexoFotoFile.value = await comprimirAlTomar(original)
}

function removeFacturaFoto(i = 0) {
  const [quitada] = facturaFotos.value.splice(i, 1)
  if (quitada?.preview) URL.revokeObjectURL(quitada.preview)
}

/** Un video corto del comprobante (máx. 30 s): ya subido, cuenta como un comprobante más. */
function onVideoComprobante(url) {
  if (facturaFotos.value.length >= 10) return
  facturaFotos.value.push({ file: null, preview: miniatura(url), url })
}

// ── Respaldo en el teléfono ───────────────────────────────────────────────────
// Si Android cierra la app mientras el vendedor está en WhatsApp o en la cámara,
// o se recarga sin querer, la orden a medio hacer no se pierde: al volver se
// ofrece seguir donde iba. Ver useBorradorLocal.
//
// Todo lo que el vendedor llena. No van resultados de búsqueda, modales
// abiertos ni banderas de "cargando": eso no es parte de la orden.
const camposBorrador = {
  step, esFv2, fv2SinIva, motivoSerie,
  contactoNombre, contactoTelefono, contactoEmail, diasVigencia,
  clienteQuery, clienteSeleccionado, modoNuevoCliente, nuevoCliente, formCompletarCliente,
  tiendaId, canal, tiendaBusqueda,
  items, mostrarFormRestauracion, restauracionItem, modoProductoCustom, productoCustomForm,
  descuentoModo, descuentoInput, descuentoCondModo, descuentoCondInput, costoEnvioInput,
  anticipo_pct, anticipo_monto, anticipo_metodo, anticipo_referencia,
  pagoSplit, anticipo_monto1_input, anticipo_metodo2, anticipo_referencia2, saldosFavor,
  notas, fechaSugeridaVendedor, esCompartida, covendedorId, tiendaAbonadaId, entregaInmediata, recogeEnTienda, esSeparado,
  departamentoEnvio, ciudadEnvio, direccionEnvio,
  facturaFotos, firmaBlob, firmaUrl, anexoFotoFile, anexoFotoUrl, anexo,
  declaracionFotoFile, declaracionFotoUrl,
  cotizarReceptorId, cotizarNotas,
}

// Al seguir un borrador del servidor, una copia guardada antes de la última vez
// que se guardó el borrador ya está vieja: lo pisaría. Se sabe al cargarlo.
let avisarBorradorCargado = () => {}
const borradorCargadoEn = borradorId
  ? new Promise(resolve => { avisarBorradorCargado = resolve })
  : null

const borradorLocal = useBorradorLocal({
  // Seguir un borrador del servidor tiene su propio respaldo: no se mezcla
  // con una orden nueva que se haya dejado a medias en el teléfono.
  clave: auth.usuario?.id
    ? `nueva-orden:${auth.usuario.id}:${modoCotizacion.value ? 'cotizacion' : 'orden'}${cotizacionOrigenId ? `:c${cotizacionOrigenId}` : borradorId ? `:b${borradorId}` : ''}`
    : null,
  // También en la cuenta: lo que se empezó en el celular se sigue en el
  // computador (y al revés), y al crearla deja de ofrecerse en los dos.
  nube: true,
  noAntesDe: borradorCargadoEn ? () => borradorCargadoEn : null,
  fuentes: Object.values(camposBorrador),
  // Las vistas previas (blob:) no sirven después de recargar: se rehacen
  // desde la foto guardada.
  omitir: ['boceto_previews', 'preview', 'foto_preview', '_calculandoPrecio'],
  capturar: () => {
    const datos = { claveEnvio }
    for (const [k, r] of Object.entries(camposBorrador)) datos[k] = r.value
    return datos
  },
  hayContenido: () => !!(
    clienteSeleccionado.value || items.value.length ||
    nuevoCliente.value.nombre?.trim() || nuevoCliente.value.cedula?.trim() || nuevoCliente.value.telefono?.trim() ||
    contactoNombre.value.trim() || contactoTelefono.value.trim() ||
    restauracionItem.value.nombre_mueble?.trim() || productoCustomForm.value.nombre?.trim()
  ),
  resumir: () => {
    const n = items.value.length
    return {
      titulo:  clienteSeleccionado.value?.nombre || nuevoCliente.value.nombre?.trim()
               || contactoNombre.value.trim() || 'Sin cliente todavía',
      detalle: `${n} ${n === 1 ? 'producto' : 'productos'} · paso ${step.value} de 3`,
    }
  },
  restaurar: restaurarBorrador,
})
const borradorPendiente = borradorLocal.pendiente
const borradorConflicto = borradorLocal.conflicto
const confirmandoDescarte = ref(false)
// El aviso va arriba del formulario; si se está más abajo, que se entere igual.
watch(borradorConflicto, (c) => {
  if (c) toast.info(c.tipo === 'editada'
    ? `Esta orden se siguió en ${c.aparato}: arriba escoges con cuál sigues.`
    : 'Esta orden ya se terminó en otro aparato: mira el aviso de arriba.', 6000)
})

// La orden ya se terminó en otro aparato: aquí se suelta y se va a la lista.
async function soltarBorrador() {
  await borradorLocal.soltar()
  router.replace({ name: modoCotizacion.value ? 'cotizaciones' : 'ordenes' })
}

/**
 * Lo guardado, con la forma que espera la pantalla: donde ella tiene un texto
 * y llega null, vuelve a ser ''. Los respaldos que se guardaron en la cuenta
 * antes del 2026-10-27 traen null en vez de '' (el servidor convertía los
 * textos vacíos) y Nueva orden quedaba en blanco al hacer .trim() sobre las
 * notas, el motivo o la dirección. Entra en objetos (nuevo cliente, formularios);
 * lo que en la pantalla ya es null (cliente escogido, anexo) llega tal cual.
 */
function sinNulos(actual, entrante) {
  if (entrante === null && typeof actual === 'string') return ''
  const esObjeto = (v) => v && typeof v === 'object' && !Array.isArray(v) && !(v instanceof Blob)
  if (esObjeto(actual) && esObjeto(entrante)) {
    const out = { ...entrante }
    for (const k of Object.keys(actual)) if (k in out) out[k] = sinNulos(actual[k], out[k])
    return out
  }
  return entrante
}

async function restaurarBorrador(d) {
  if (d.claveEnvio) claveEnvio = d.claveEnvio

  // Las fotos vuelven como Blob/File; sus vistas previas se hacen de nuevo.
  // Una que no se alcanzó a guardar se quita del todo, para que no quede un
  // hueco en la galería.
  for (const it of d.items ?? []) {
    const blobs = it.boceto_blobs ?? [], urls = it.boceto_urls ?? []
    const quedan = blobs.map((b, i) => i).filter(i => blobs[i] || urls[i])
    it.boceto_blobs    = quedan.map(i => blobs[i] ?? null)
    it.boceto_urls     = quedan.map(i => urls[i] ?? '')
    it.boceto_previews = quedan.map(i => blobs[i] ? URL.createObjectURL(blobs[i]) : miniatura(urls[i]))
    it._calculandoPrecio = false
  }
  if (d.restauracionItem) {
    d.restauracionItem.foto_preview = d.restauracionItem.foto_blob
      ? URL.createObjectURL(d.restauracionItem.foto_blob) : null
    // Respaldo de antes de separar los trabajos: arranca con la lista de hoy.
    if (!Array.isArray(d.restauracionItem.trabajos)) {
      d.restauracionItem.trabajos = trabajosParaFormulario(ajustesRest.value.trabajos_restauracion)
    }
  }
  if (d.productoCustomForm) {
    d.productoCustomForm.fotos = (d.productoCustomForm.fotos ?? [])
      .filter(f => f.blob || f.url)
      .map(f => ({ blob: f.blob ?? null, url: f.url, preview: f.blob ? URL.createObjectURL(f.blob) : miniatura(f.url) }))
  }
  d.facturaFotos = (d.facturaFotos ?? [])
    .filter(f => f.file || f.url)
    .map(f => ({ ...f, preview: f.file ? URL.createObjectURL(f.file) : miniatura(f.url) }))

  const poner = () => {
    for (const [k, r] of Object.entries(camposBorrador)) if (k in d) r.value = sinNulos(r.value, d[k])
  }
  poner()
  // Algunos watchers reaccionan a lo que se acaba de poner y pisan otros
  // campos (el canal elige la tienda, la firma nueva borra su url, el cliente
  // rellena "completar datos"…). Una segunda pasada deja lo que había: lo que
  // no cambió no vuelve a disparar nada.
  await nextTick()
  poner()

  if (step.value === 3 && hayItemsCotizar.value) cargarReceptoresCotizar()
  // Si se le mandó el enlace al cliente, pudo firmar mientras la app estaba
  // cerrada: se pregunta ya, sin esperar el siguiente sondeo. Y si firmó,
  // la orden pudo crearse sola mientras tanto.
  if (anexo.value?.estado === 'pendiente' || (anexo.value?.modo === 'remoto' && anexo.value?.estado === 'firmado')) refrescarAnexo()
  toast.success('Recuperamos la orden que llevabas.')
}

// ── Seguir un borrador guardado en el servidor ───────────────────────────────

/** "Marca · Tipo · Color" (como lo guarda el servidor) de vuelta al selector de tela. */
function telaDesdeTexto(texto) {
  const partes = String(texto ?? '').split(' · ').map(s => s.trim())
  if (partes.length !== 3 || partes.some(p => !p)) return null
  const [marca, tipo, color] = partes
  return { marca, marcaManual: '', tipo, telaManual: '', color, colorManual: '' }
}

/**
 * Un ítem guardado, como el carrito lo trabaja. Es lo inverso de lo que arma
 * submit(): el precio ya viene con el descuento del ítem aplicado, las
 * cantidades de un juego vienen en piezas y el retapizado trae la tela de
 * antes aparte.
 */
function itemDesdeServidor(i) {
  const specs = { ...(i.specs_personalizacion ?? {}) }
  const notasItem = specs.notas ?? ''
  const trabajo   = specs.trabajo ?? null
  const telaOriginal = specs.tela_original ?? null
  delete specs.notas
  delete specs.trabajo
  delete specs.tela_original
  delete specs.variante_marca
  delete specs.variante_color

  const nombre    = i.producto?.nombre ?? i.nombre_custom ?? 'Producto'
  const categoria = i.producto?.categoria ?? i.categoria_custom ?? null
  const esPersonalizado = !!i.es_personalizado

  // Las telas elegidas vuelven al selector; el texto se queda también en
  // las specs para no perderlo si el selector no la reconoce.
  const telaSelections = {}
  if (esPersonalizado || i.retapizar || specs.retapizar) {
    const plantilla = getTemplate({ nombre, categoria })
    const camposTela = new Set((plantilla.campos ?? []).filter(c => c.useVariantes).map(c => c.key))
    camposTela.add('tela')
    for (const key of camposTela) {
      const sel = specs[key] ? telaDesdeTexto(specs[key]) : null
      if (sel) telaSelections[key] = sel
    }
  }

  const fotos = i.bocetos_list ?? []
  const precio = Number(i.precio_unitario) || 0
  // El descuento propio que se le había puesto: vuelve a ser descuento, no
  // parte del precio. Antes el precio rebajado pasaba a ser el de lista y el
  // descuento desaparecía (2026-12-03).
  const descGuardado = i.es_regalo ? 0 : Math.max(0, Number(i.descuento_unitario) || 0)
  const precioLista  = precio + descGuardado
  const item = {
    id:               i.id,
    producto_id:      i.producto_id ?? null,
    variante_id:      i.variante_id ?? null,
    _combo_id:        null,
    _config_id:       i.combo_config_id ?? null,
    _tela_por_definir: !!i.tela_por_definir,
    tienda_origen_id: i.tienda_origen_id ?? null,
    tienda_origen:    i.tienda_origen?.nombre ?? null,
    nombre,
    nombre_custom:    i.producto_id ? undefined : (i.nombre_custom ?? nombre),
    categoria,
    categoria_custom: i.producto_id ? undefined : (i.categoria_custom ?? null),
    // En el retapizado la línea dice "de qué tela a qué tela"; lo que se
    // eligió al vender es la tela de antes.
    variante_label:   i.retapizar ? telaOriginal : (i.variante_detalle ?? null),
    stock_libre:      i.stock_libre ?? null,
    personalizable:   !!i.producto?.personalizable,
    cantidad:         Number(i.cantidad) || 1,
    precio_unitario:  precioLista,
    es_personalizado: esPersonalizado,
    specs,
    specs_notas:      notasItem,
    fecha_entrega_prometida: null,
    boceto_blobs:     fotos.map(() => null),
    boceto_urls:      [...fotos],
    boceto_previews:  fotos.map(f => miniatura(f)),
    ficha_especial:   i.ficha_especial ?? null,
    _fabricar_pedido: !!i.fabricar_pedido,
    _es_restauracion: !!i.es_restauracion,
    _producto_unico:  !!i.producto_unico,
    _retapizar:       !!i.retapizar,
    _trabajoFabrica:  i.retapizar ? (trabajo ?? 'tela') : undefined,
    _llevar_ahora:    !!i.llevar_ahora,
    _regalo:          !!i.es_regalo,
    _esTapizado:      !!i.producto?.es_tapizado,
    // En $0 y sin ser regalo ni mueble único: se había dejado para que el
    // taller pusiera el precio.
    _cotizarPrecio:   (esPersonalizado || (i.retapizar && (trabajo ?? 'tela') === 'tela'))
                      && precio === 0 && !i.es_regalo && !i.producto_unico,
    _descuento_modo:  'monto',
    _descuento_valor: descGuardado,
    // El precio guardado ya trae la promoción (o se guardó sin ella): no se
    // vuelve a aplicar, se recuerda cuál era.
    _sin_promo:       true,
    _promocion_id:    i.promocion_id ?? null,
    _mostrarCalculadora: false,
    _calculandoPrecio:   false,
    _precioCalc:         null,
    _precioReferencia:   null,
    _telaSelections:     telaSelections,
  }

  // Vendido en juego: el servidor lo guarda en piezas.
  const n = Number(i.piezas_juego) || 0
  if (n > 1) {
    item._piezas_por_juego = n
    if (i.es_pieza_suelta) {
      item._por_juego    = false
      item._precio_pieza = precioLista
      item._precio_juego = Math.round(precioLista * n)
    } else {
      item._por_juego      = true
      item.cantidad        = Math.max(1, Math.round(item.cantidad / n))
      item.precio_unitario = Math.round(precioLista * n)
      item._precio_juego   = item.precio_unitario
      // La pieza suelta a su propio precio (si el producto lo tiene), como al
      // venderla; antes se repartía el del juego.
      item._precio_pieza   = Number(i.producto?.piezas_por_juego) === n && i.producto?.precio_pieza != null
        ? Number(i.producto.precio_pieza) : precioLista
      // El descuento en pesos es por unidad de venta: aquí, por juego.
      item._descuento_valor = Math.round(descGuardado * n)
    }
  }

  // Si se había escrito en %, vuelve en % (solo si da lo mismo que lo
  // guardado: el precio de la versión pudo cambiar).
  const pct = Number(i.descuento_pct) || 0
  if (pct > 0 && item._descuento_valor > 0
      && Math.abs(Math.round(item.precio_unitario * pct / 100) - item._descuento_valor) <= 1) {
    item._descuento_modo  = 'pct'
    item._descuento_valor = pct
  }

  return item
}

/**
 * Lo que cambió desde que se cotizó (vencida, precios de catálogo distintos,
 * sin stock). Los precios cotizados se respetan: solo se avisa, aquí y en el
 * resumen final antes de crear la orden.
 */
async function cargarAvisosCotizacion(id) {
  try {
    const { data } = await api.post(`/cotizaciones/${id}/verificar`)
    if (borradorServidor.value?.id === id) borradorServidor.value.avisos = data
  } catch { /* sin avisos: se crea igual */ }
}

async function cargarBorradorServidor() {
  if (!borradorId) return
  cargandoBorradorServidor.value = true
  try {
    const { data: o } = await api.get(`/ordenes/${borradorId}/para-continuar`)

    // El canal primero: su watcher escoge la tienda, y la del borrador va
    // encima.
    canal.value = o.canal ?? 'fisica'
    await nextTick()
    tiendaId.value = o.tienda_id

    if (o.cliente) seleccionarCliente(o.cliente)
    else if (o.es_cotizacion && (o.contacto_nombre || o.contacto_telefono)) {
      // Se cotizó con un contacto suelto: para la orden hace falta el cliente.
      // Se deja escrito en "cliente nuevo" para no volver a teclearlo.
      modoNuevoCliente.value = true
      nuevoCliente.value.nombre   = o.contacto_nombre ?? ''
      nuevoCliente.value.telefono = o.contacto_telefono ?? ''
      nuevoCliente.value.email    = o.contacto_email ?? ''
    }

    esFv2.value       = !!o.serie
    motivoSerie.value = o.motivo_serie ?? ''
    fv2SinIva.value   = !!o.sin_descontar_iva

    items.value = (o.items ?? []).map(itemDesdeServidor)

    descuentoModo.value      = 'monto'
    descuentoInput.value     = Number(o.descuento_total) || 0
    descuentoCondModo.value  = 'monto'
    descuentoCondInput.value = Number(o.descuento_condicionado) || 0
    costoEnvioInput.value    = Number(o.costo_envio) || 0
    anticipo_pct.value       = Number(o.anticipo_pct) || 50
    // El anticipo que se había puesto (el borrador no lo registra como pago).
    const ap = o.anticipo_borrador
    if (ap && typeof ap === 'object') {
      anticipo_monto.value        = Number(ap.monto) || 0
      anticipo_metodo.value       = ap.metodo || 'efectivo'
      anticipo_referencia.value   = ap.referencia ?? ''
      pagoSplit.value             = !!ap.partido
      anticipo_monto1_input.value = Number(ap.monto1) || 0
      anticipo_metodo2.value      = ap.metodo2 || 'transferencia'
      anticipo_referencia2.value  = ap.referencia2 ?? ''
      saldosFavor.value           = Array.isArray(ap.saldos) ? ap.saldos : []
    }

    notas.value                 = o.notas ?? ''
    fechaSugeridaVendedor.value = (o.fecha_sugerida_vendedor ?? '').slice(0, 10)
    esCompartida.value          = !!o.es_compartida
    await nextTick()   // su watcher limpia el covendedor al cargar
    covendedorId.value          = o.covendedor_id ?? null
    tiendaAbonadaId.value       = o.tienda_abonada_id ?? null
    recogeEnTienda.value        = !!o.recoge_en_tienda
    esSeparado.value            = !!o.es_separado

    departamentoEnvio.value = o.departamento_envio ?? ''
    ciudadEnvio.value       = o.ciudad_envio ?? ''
    direccionEnvio.value    = o.direccion_envio ?? ''

    // Lo que ya se hubiera subido se aprovecha; si falta, se pide en el paso 3.
    facturaFotos.value = (o.factura_fotos?.length ? o.factura_fotos : (o.factura_foto_url ? [o.factura_foto_url] : []))
      .map(url => ({ file: null, preview: miniatura(url), url }))
    firmaUrl.value     = o.firma_url ?? ''
    anexoFotoUrl.value = o.anexo_foto_url ?? ''
    declaracionFotoUrl.value = o.declaracion_foto_url ?? ''

    consultaYaPedida.value = !!o.consulta_pendiente
    // El anexo que se firmó antes de guardar el borrador sigue valiendo (si
    // la orden cambió, el servidor lo dice al crearla).
    if (o.anexo_firmado) anexo.value = { ...o.anexo_firmado, lo_que_vio: null }
    borradorServidor.value = {
      id: o.id, cliente: o.cliente?.nombre ?? o.contacto_nombre ?? null,
      // Viene de una cotización: se manda como cotizacion_id y el resumen
      // final dice de cuál sale y qué cambió desde que se cotizó.
      cotizacion: !!o.es_cotizacion,
      ref:        o.es_cotizacion ? (o.referencia ?? null) : null,
      avisos:     null,
    }
    if (o.es_cotizacion) cargarAvisosCotizacion(o.id)
    // Sin cliente (cotización a un contacto suelto) se empieza por el cliente.
    step.value = o.cliente ? 2 : 1
    avisarBorradorCargado(o.updated_at ? Date.parse(o.updated_at) : null)
  } catch (e) {
    avisarBorradorCargado(null)
    const orden = e.response?.data?.orden_id
    toast.error(e.response?.data?.message ?? 'No se pudo abrir el borrador.')
    // Ya se confirmó (otra pestaña, otra persona): a la orden. Una cotización
    // que no se pudo abrir vuelve a su detalle.
    router.replace(orden ? { name: 'orden-detalle', params: { id: orden } }
      : cotizacionOrigenId ? { name: 'cotizacion-detalle', params: { id: cotizacionOrigenId } }
      : { name: 'ordenes' })
  } finally {
    cargandoBorradorServidor.value = false
  }
}
onMounted(cargarBorradorServidor)

// ── Venta que viene de Redes ──────────────────────────────────────────────────
// "Armar orden con este carrito" en la tarjeta de un pedido de WhatsApp/Instagram
// trae aquí el carrito que el cliente armó con el agente (en el state del router,
// sin pasar datos por la URL). NO se agrega nada solo: el vendedor elige cada
// producto con el buscador de siempre, así la variante, el stock y el precio
// salen por el mismo camino que cualquier venta y la orden se crea por la única
// puerta que hay (numeración, descuentos y comisión incluidos).
const desdeRedes = ref(!borradorId ? (window.history.state?.desdeRedes ?? null) : null)

// "CAMA MIAMI (1.60)" → "CAMA MIAMI": la variante se escoge en el selector.
function nombreSinVariante(texto) {
  return String(texto ?? '').replace(/\s*\([^)]*\)\s*$/, '').trim()
}

// El precio que vio el cliente en el chat, para comparar con el que quede en la orden.
function precioDelChat(item) {
  return '$' + pesos(Number(String(item.precio ?? 0).replace(/\D/g, '')) || 0)
}

function buscarDelCarrito(item) {
  productoQuery.value = nombreSinVariante(item.producto)
  buscarProducto()
}

onMounted(() => {
  const r = desdeRedes.value
  if (!r) return
  // Los teléfonos de clientes se guardan sin el +57: se busca por los últimos 10.
  const tel = String(r.telefono ?? '').replace(/\D/g, '').slice(-10)
  // Si el cliente es nuevo, ya se sabe cómo llegó: por el chat.
  const origen = r.fuente === 'instagram' ? 'Instagram' : 'WhatsApp'
  nuevoCliente.value = { ...nuevoCliente.value, nombre: r.nombre ?? '', telefono: tel, origen }
  if (tel) {
    clienteQuery.value = tel
    buscarCliente()
  }
})

function haceCuanto(ts) {
  const min = Math.round((Date.now() - ts) / 60000)
  if (min < 1)  return 'hace un momento'
  if (min < 60) return `hace ${min} min`
  const h = Math.round(min / 60)
  if (h < 24)   return `hace ${h} h`
  return 'ayer'
}

// Deslizar hacia abajo en Chrome Android recarga la página: aquí no, que es
// donde más duele. Solo en esta pantalla; las listas lo siguen teniendo.
onMounted(() => {
  document.documentElement.style.overscrollBehaviorY = 'contain'
  document.body.style.overscrollBehaviorY = 'contain'
})
onBeforeUnmount(() => {
  document.documentElement.style.overscrollBehaviorY = ''
  document.body.style.overscrollBehaviorY = ''
})
</script>

<template>
  <div>
    <div class="p-4 pantalla-media space-y-4 pb-8">

    <!-- Cabecera + progreso -->
    <div class="flex items-center gap-3">
      <BotonAtras :accion="step > 1 ? () => { step-- } : null" />
      <h2 class="text-lg font-bold text-gray-800 flex-1">
        {{ modoCotizacion ? 'Nueva cotización' : cotizacionOrigenId ? 'Pasar cotización a orden' : borradorId ? 'Seguir borrador' : 'Nueva Orden' }}
      </h2>
      <span class="text-xs text-gray-400">{{ step }}/3</span>
    </div>

    <!-- Carrito que el cliente armó con el agente (Redes) -->
    <div v-if="desdeRedes?.carrito?.length" class="bg-white rounded-xl shadow-sm p-3 space-y-2">
      <div class="flex items-center justify-between gap-2">
        <p class="text-sm font-semibold text-gray-800">Carrito del chat</p>
        <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-green-100 text-green-700">
          {{ desdeRedes.fuente === 'instagram' ? 'Instagram' : 'WhatsApp' }}
        </span>
      </div>
      <p class="text-xs text-gray-500">
        {{ step === 1 ? 'Elige o crea el cliente; en el paso 2 agregas cada producto.' : 'Toca Buscar y elige el producto como siempre. El precio del chat es solo referencia.' }}
      </p>
      <div v-for="(item, i) in desdeRedes.carrito" :key="i" class="flex items-center justify-between gap-2 text-xs">
        <div class="min-w-0">
          <p class="font-medium text-gray-800 truncate">
            {{ item.producto }}<span v-if="(item.cantidad || 1) > 1" class="text-gray-500"> ×{{ item.cantidad }}</span>
          </p>
          <p class="text-gray-500">{{ precioDelChat(item) }} en el chat</p>
        </div>
        <button
          v-if="step === 2"
          type="button"
          @click="buscarDelCarrito(item)"
          class="shrink-0 bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-1.5"
        >Buscar</button>
      </div>
    </div>

    <!-- Siguiendo un borrador guardado -->
    <div v-if="cargandoBorradorServidor" class="flex items-center justify-center gap-2 py-10 text-sm text-gray-500">
      <IconoS class="w-5 h-5" /> Abriendo el borrador...
    </div>
    <!-- Pasando una cotización a orden: viene con todo lo cotizado. -->
    <div v-else-if="borradorServidor?.cotizacion" class="bg-violet-50 border border-violet-200 rounded-xl p-3 space-y-1.5">
      <p class="text-sm font-semibold text-violet-900">
        Pasar a orden la cotización {{ borradorServidor.ref }}{{ borradorServidor.cliente ? ` de ${borradorServidor.cliente}` : '' }}
      </p>
      <p class="text-xs text-violet-800">
        Viene con los productos, precios, descuentos y notas que se cotizaron. Completa lo de la venta (cliente,
        dirección, anexo, anticipo) y antes de crearla te mostramos el resumen para revisarlo todo.
      </p>
      <AvisosCotizacion :avisos="borradorServidor.avisos" />
    </div>
    <div v-else-if="borradorServidor" class="bg-amber-50 border border-amber-200 rounded-xl p-3">
      <p class="text-sm font-semibold text-amber-900">
        Borrador{{ borradorServidor.cliente ? ` de ${borradorServidor.cliente}` : '' }}
      </p>
      <p class="text-xs text-amber-800 mt-0.5">
        Está todo como lo dejaste. Puedes cambiar productos, precios y descuentos; al crear la orden
        se confirma este mismo borrador, sin duplicarlo. "Guardar borrador" lo deja guardado otra vez.
      </p>
    </div>

    <!-- Se siguió (o se terminó) en otro aparato mientras esta pantalla estaba
         abierta: no se pisa nada hasta que la persona escoja. -->
    <div v-if="borradorConflicto" class="bg-white border border-amber-300 rounded-xl shadow-sm p-3 space-y-2">
      <template v-if="borradorConflicto.tipo === 'editada'">
        <p class="text-sm font-semibold text-gray-800">
          Esta {{ modoCotizacion ? 'cotización' : 'orden' }} se siguió en {{ borradorConflicto.aparato }}
        </p>
        <p class="text-xs text-gray-500">
          Allá se guardó {{ haceCuanto(borradorConflicto.guardadoEn) }}. ¿Con cuál sigues?
        </p>
        <div class="flex flex-wrap gap-2">
          <button @click="borradorLocal.traerDelOtro()" class="bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-2">
            Traer lo de {{ borradorConflicto.aparato }}
          </button>
          <button @click="borradorLocal.quedarmeConEste()" class="border border-gray-300 text-gray-700 rounded-lg text-xs font-semibold px-3 py-2">
            Seguir con lo de aquí
          </button>
        </div>
      </template>
      <template v-else>
        <p class="text-sm font-semibold text-gray-800">
          Esta {{ modoCotizacion ? 'cotización' : 'orden' }} ya se terminó en otro aparato
        </p>
        <p class="text-xs text-gray-500">
          Se creó o se descartó {{ haceCuanto(borradorConflicto.guardadoEn) }}. Si la sigues aquí, revisa
          en la lista que no quede repetida.
        </p>
        <div class="flex flex-wrap gap-2">
          <button @click="soltarBorrador" class="bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-2">
            Ir a {{ modoCotizacion ? 'cotizaciones' : 'órdenes' }}
          </button>
          <button @click="borradorLocal.quedarmeConEste()" class="border border-gray-300 text-gray-700 rounded-lg text-xs font-semibold px-3 py-2">
            Seguir aquí igual
          </button>
        </div>
      </template>
    </div>

    <!-- Barra de pasos -->
    <div class="flex gap-1">
      <div v-for="n in 3" :key="n"
        :class="['h-1 flex-1 rounded-full transition-colors',
          n <= step ? (modoCotizacion ? 'bg-violet-600' : 'bg-blue-600') : 'bg-gray-200']"
      />
    </div>

    <!-- Aviso de modo cotización -->
    <div v-if="modoCotizacion" class="bg-violet-50 border border-violet-200 rounded-xl p-3">
      <p class="text-sm font-semibold text-violet-800">Cotización — no compromete inventario</p>
      <p class="text-xs text-violet-600 mt-0.5">
        No se pide firma, anticipo ni comprobante, y los datos del cliente son opcionales.
        Al final descargas el PDF para enviárselo.
      </p>
    </div>

    <!-- Firma del vendedor requerida (no aplica a cotizaciones) -->
    <div
      v-if="!auth.usuario?.firma_url && !modoCotizacion"
      class="bg-amber-50 border border-amber-300 rounded-xl p-4 flex flex-col gap-3"
    >
      <div class="flex items-start gap-3">
        <ExclamationTriangleIcon class="w-6 h-6 text-amber-500 flex-shrink-0" />
        <div>
          <p class="font-semibold text-amber-800 text-sm">Registra tu firma antes de crear órdenes</p>
          <p class="text-xs text-amber-700 mt-0.5">Tu firma aparece en la cotización del cliente. Es obligatoria para poder generar órdenes.</p>
        </div>
      </div>
      <button
        @click="router.push({ name: 'perfil' })"
        class="w-full bg-amber-500 hover:bg-amber-600 text-white rounded-lg py-2.5 text-sm font-semibold transition-colors"
      >
        Ir a Mi Perfil → Registrar firma
      </button>
    </div>

    <!-- Pedidos mandados a firmar que siguen sin orden: esperando la firma,
         o firmados y por crear. Viven en el servidor, no en este formulario. -->
    <div v-if="otrosEnlaces.length && !modoCotizacion" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <p class="text-sm font-semibold text-gray-800">Pedidos enviados a firmar</p>
      <div v-for="a in otrosEnlaces" :key="a.id" class="rounded-lg border border-gray-200 px-3 py-2.5 space-y-2">
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="text-sm font-medium text-gray-800 truncate">{{ a.cliente_nombre ?? 'Cliente' }}</p>
            <p class="text-xs text-gray-500">
              <template v-if="a.total">${{ new Intl.NumberFormat('es-CO').format(Math.round(a.total)) }} · </template>
              {{ a.estado === 'firmado'
                ? `Firmó el ${new Date(a.firmado_at).toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })}`
                : (a.crear_al_firmar ? 'Se crea sola al firmar' : 'Tú la creas al firmar') }}
            </p>
          </div>
          <span :class="['text-[11px] font-semibold rounded-full px-2 py-0.5 whitespace-nowrap',
            a.estado !== 'firmado' ? 'text-amber-700 bg-amber-50 border border-amber-200'
            : a.orden_auto_estado === 'fallo' ? 'text-red-700 bg-red-50 border border-red-200'
            : 'text-green-700 bg-green-50 border border-green-200']">
            {{ a.estado !== 'firmado' ? 'Esperando firma' : a.orden_auto_estado === 'fallo' ? 'No se pudo crear' : 'Por crear' }}
          </span>
        </div>
        <p v-if="a.estado === 'firmado' && a.orden_auto_estado === 'fallo'" class="text-xs text-red-700">{{ a.orden_auto_error }}</p>
        <p v-if="a.cambio_pedido && a.estado !== 'firmado'" class="text-xs text-amber-800">Pidió un cambio: "{{ a.cambio_pedido }}"</p>
        <div class="flex items-center gap-3">
          <button
            v-if="a.estado === 'firmado'" type="button" @click="crearOrdenDelEnlace(a)" :disabled="!!creandoDeAnexo"
            class="bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-1.5 disabled:opacity-40"
          >{{ creandoDeAnexo === a.id ? 'Creando…' : 'Crear la orden' }}</button>
          <button v-else type="button" @click="copiarEnlaceDe(a)" class="text-xs font-semibold text-blue-600">Copiar enlace</button>
          <button type="button" @click="quitarEnlaceDeLaLista(a)" class="text-xs text-gray-500 hover:text-red-600 ml-auto">
            {{ a.estado === 'firmado' ? 'Quitar' : 'Cancelar envío' }}
          </button>
        </div>
      </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════ PASO 1 ══ -->
    <template v-if="cargandoBorradorServidor"></template>
    <template v-else-if="step === 1">

      <!-- Ya no se elige "tipo de orden": en el paso 2 se agrega lo que sea,
           productos del catálogo y muebles del cliente para restaurar, en el
           mismo carrito. Antes había que hacer dos órdenes separadas. -->

      <!-- Tienda -->
      <div>
        <label class="label">Tienda</label>
        <!-- El ebanista trabaja en la fábrica: su sede es fija, como la de
             cualquier vendedor. Antes elegía entre todas las tiendas y una
             equivocación le sumaba la venta a una sede donde no está. -->
        <!-- Y un supervisor que vende por su cuenta tampoco elige: su venta es
             suya (sede Independientes), no de la tienda que escoja. -->
        <select v-if="auth.isSupervisor && !auth.isIndependiente" v-model="tiendaId" class="input">
          <option value="">Seleccionar...</option>
          <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
        </select>
        <div v-else class="input bg-gray-50 text-gray-700 cursor-default select-none">
          {{ tiendas.find(t => t.id == tiendaId)?.nombre ?? 'Cargando...' }}
        </div>
      </div>

      <!-- Canal -->
      <div>
        <label class="label">Canal de venta</label>
        <div class="flex gap-2 flex-wrap">
          <button
            v-for="c in canalesopts"
            :key="c.value"
            @click="canal = c.value"
            :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
              canal === c.value
                ? 'bg-blue-600 text-white border-blue-600'
                : 'bg-white text-gray-700 border-gray-300']"
          >{{ c.label }}</button>
        </div>
      </div>

      <!-- Búsqueda de cliente -->
      <div>
        <label class="label">
          Cliente
          <span v-if="modoCotizacion" class="text-gray-400 font-normal">(opcional)</span>
        </label>
        <div class="flex gap-2">
          <input
            v-model="clienteQuery"
            @keyup.enter="buscarCliente"
            @input="onClienteInput"
            placeholder="Nombre, cédula o teléfono..."
            class="input flex-1"
            :disabled="!!clienteSeleccionado"
          />
          <button
            v-if="!clienteSeleccionado"
            @click="buscarCliente"
            :disabled="buscandoCliente"
            class="btn-primary px-3"
          >Buscar</button>
          <button
            v-else
            @click="clienteSeleccionado = null; clienteQuery = ''"
            class="text-xs text-red-500 font-medium px-2"
          >Cambiar</button>
        </div>

        <!-- Crear sin tener que buscar primero. Antes solo salía al final de
             los resultados o en el "No encontrado", así que para un cliente
             nuevo había que buscarlo a propósito sabiendo que no estaba. -->
        <button
          v-if="!clienteSeleccionado && !modoNuevoCliente"
          type="button"
          @click="abrirNuevoCliente"
          class="mt-2 w-full flex items-center justify-center gap-1.5 py-2 rounded-xl border border-green-300 text-green-700 text-sm font-medium hover:bg-green-50 transition-colors"
        >
          <PlusIcon class="w-4 h-4" />
          Nuevo cliente
        </button>

        <!-- Resultados -->
        <ul v-if="clienteResultados.length" class="mt-1 bg-white rounded-xl shadow border border-gray-100 overflow-hidden">
          <li
            v-for="c in clienteResultados"
            :key="c.id"
            @click="seleccionarCliente(c)"
            class="px-4 py-3 hover:bg-blue-50 cursor-pointer flex items-center justify-between gap-2"
          >
            <div class="flex items-center gap-2 min-w-0 flex-1">
              <span class="font-medium text-sm text-gray-800 truncate">{{ c.nombre }}</span>
              <span
                v-if="c.tipo === 'interesado'"
                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-700 flex-shrink-0"
              >
                <UserGroupIcon class="w-3 h-3" />
                Interesado
              </span>
            </div>
            <span class="text-xs text-gray-400 flex-shrink-0">{{ c.telefono }}</span>
          </li>
          <!-- Siempre ofrecer crear nuevo al fondo, aunque haya resultados -->
          <li
            @click="abrirNuevoCliente"
            class="px-4 py-2.5 border-t border-gray-100 hover:bg-green-50 cursor-pointer flex items-center gap-2 text-green-700"
          >
            <PlusIcon class="w-4 h-4 flex-shrink-0" />
            <span class="text-sm font-medium">Crear "{{ clienteQuery }}"</span>
          </li>
        </ul>

        <!-- Sin resultados -->
        <div
          v-else-if="clienteQuery && !buscandoCliente && !clienteSeleccionado && clienteResultados.length === 0"
          class="mt-2 text-sm text-gray-500"
        >
          No encontrado.
          <button @click="abrirNuevoCliente" class="text-blue-600 font-medium ml-1">Crear nuevo</button>
          <QuisisteDecir class="mt-2" :texto="clienteQuery" fuente="clientes" @usar="clienteQuery = $event; buscarCliente()" />
        </div>

        <!-- Cliente seleccionado -->
        <div v-if="clienteSeleccionado" class="mt-2 space-y-2">
          <!-- Chip resumen del cliente -->
          <div :class="['rounded-lg px-3 py-2 text-sm flex items-center gap-2 flex-wrap', clienteRequiereCompletar ? 'bg-amber-50 border border-amber-200' : 'bg-blue-50']">
            <span class="font-semibold" :class="clienteRequiereCompletar ? 'text-amber-800' : 'text-blue-700'">{{ clienteSeleccionado.nombre }}</span>
            <span v-if="clienteSeleccionado.telefono" :class="clienteRequiereCompletar ? 'text-amber-600' : 'text-blue-500'">{{ clienteSeleccionado.telefono }}</span>
            <span
              v-if="clienteSeleccionado.tipo === 'interesado'"
              class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-700"
            >
              <UserGroupIcon class="w-3 h-3" />
              Interesado
            </span>
          </div>

          <!-- Aviso suave: datos se completarán en el paso de pago -->
          <div v-if="clienteRequiereCompletar && !modoCotizacion" class="bg-amber-50 border border-amber-200 rounded-xl px-3 py-2 flex items-center gap-2">
            <ExclamationTriangleIcon class="w-4 h-4 text-amber-500 flex-shrink-0" />
            <p class="text-xs text-amber-700">Los datos del cliente se completarán al finalizar la venta.</p>
          </div>

          <!-- Datos mal escritos de un cliente que ya existe: se corrigen aquí con un toque -->
          <AvisosCliente :cliente="clienteSeleccionado" :ocupado="corrigiendoCliente" @aplicar="arreglarClienteSeleccionado" />
        </div>
      </div>

      <!-- Contacto suelto: solo cotización y solo si no eligió cliente formal -->
      <div v-if="modoCotizacion && !clienteSeleccionado" class="bg-violet-50 border border-violet-200 rounded-xl p-3 space-y-2">
        <p class="text-xs font-semibold text-violet-800">¿A nombre de quién va? (opcional)</p>
        <p class="text-xs text-violet-600">
          Si el cliente no quiere dar sus datos, deja todo en blanco. Si te da el teléfono o el correo,
          anótalo aquí para hacerle seguimiento — no se crea un cliente en el sistema.
        </p>
        <input v-model="contactoNombre"   placeholder="Nombre o referencia (ej. Sr. Pérez)" class="input" />
        <div class="grid grid-cols-2 gap-2">
          <input v-numero="'tel'" v-model="contactoTelefono" placeholder="Teléfono" class="input" />
          <input v-model="contactoEmail"    placeholder="Correo" type="email" class="input" />
        </div>
      </div>

      <!-- Vigencia -->
      <div v-if="modoCotizacion">
        <label class="label">Validez de la cotización</label>
        <select v-model.number="diasVigencia" class="input" @change="vigenciaTocada = true">
          <option v-for="n in opcionesVigencia" :key="n" :value="n">{{ n }} días</option>
        </select>
        <p class="text-xs text-gray-500 mt-1">
          Aparece en el PDF. Después de esa fecha los precios quedan sujetos a cambio.
        </p>
      </div>

      <!-- Formulario nuevo cliente -->
      <div v-if="modoNuevoCliente" class="bg-gray-50 rounded-xl p-4 space-y-3">
        <p class="text-sm font-semibold text-gray-700">Nuevo cliente</p>

        <!-- Tipo -->
        <div>
          <label class="text-xs text-gray-500 mb-1">Tipo</label>
          <div class="flex gap-2">
            <button
              type="button"
              @click="nuevoCliente.tipo = 'oficial'"
              :class="[
                'flex-1 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                nuevoCliente.tipo === 'oficial'
                  ? 'bg-blue-600 text-white border-blue-600'
                  : 'bg-white text-gray-700 border-gray-300'
              ]"
            >Oficial</button>
            <button
              type="button"
              @click="nuevoCliente.tipo = 'interesado'"
              :class="[
                'flex-1 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                nuevoCliente.tipo === 'interesado'
                  ? 'bg-amber-500 text-white border-amber-500'
                  : 'bg-white text-gray-700 border-gray-300'
              ]"
            >Interesado</button>
          </div>
        </div>

        <!-- Para oficial todos los campos son requeridos; para interesado todos opcionales -->
        <div v-if="nuevoCliente.tipo === 'oficial'" class="text-xs text-gray-400">
          Todos los campos marcados con <span class="text-red-500">*</span> son obligatorios.
        </div>
        <!-- Persona o empresa: la factura electrónica la necesita así (una SAS va con NIT) -->
        <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
          <button type="button" @click="ponerTipoCliente(false)"
            :class="['flex-1 py-1.5 text-xs font-semibold rounded-lg', !esEmpresa(nuevoCliente) ? 'bg-white shadow-sm text-blue-600' : 'text-gray-500']">
            Persona
          </button>
          <button type="button" @click="ponerTipoCliente(true)"
            :class="['flex-1 py-1.5 text-xs font-semibold rounded-lg', esEmpresa(nuevoCliente) ? 'bg-white shadow-sm text-blue-600' : 'text-gray-500']">
            Empresa (NIT)
          </button>
        </div>
        <input
          v-model="nuevoCliente.nombre"
          class="input"
          :placeholder="esEmpresa(nuevoCliente)
            ? (nuevoCliente.tipo === 'oficial' ? 'Razón social (ej. Muebles El Roble SAS) *' : 'Razón social (opcional)')
            : (nuevoCliente.tipo === 'oficial' ? 'Nombre completo *' : 'Nombre completo (opcional)')"
        />
        <div>
          <input
            v-numero="modoDocumento(nuevoCliente.tipo_documento)"
            v-model="nuevoCliente.cedula"
            class="input"
            :placeholder="esEmpresa(nuevoCliente)
              ? (nuevoCliente.tipo === 'oficial' ? 'NIT sin el dígito de verificación *' : 'NIT (opcional)')
              : (nuevoCliente.tipo === 'oficial' ? 'Cédula *' : 'Cédula (opcional)')"
          />
          <p v-if="dvNuevoCliente" class="text-[11px] text-gray-400 mt-0.5">
            Dígito de verificación: <b class="text-gray-600">{{ dvNuevoCliente }}</b> · NIT {{ nuevoCliente.cedula.replace(/\D/g, '') }}-{{ dvNuevoCliente }}
          </p>
        </div>
        <input
          v-numero="'tel'"
          v-model="nuevoCliente.telefono"
          class="input"
          type="tel"
          :placeholder="nuevoCliente.tipo === 'oficial' ? 'Teléfono *' : 'Teléfono (opcional)'"
        />
        <input
          v-model="nuevoCliente.email"
          class="input"
          type="email"
          placeholder="Email (opcional)"
        />
        <input
          v-model="nuevoCliente.direccion"
          class="input"
          :placeholder="nuevoCliente.tipo === 'oficial' ? 'Dirección *' : 'Dirección (opcional)'"
        />
        <AvisosCliente :cliente="nuevoCliente" @aplicar="arreglarNuevoCliente" />
        <OrigenCliente v-model="nuevoCliente.origen" />

        <!-- Ya existe alguien con estos datos. Va debajo de los campos: arriba
             quedaba fuera de la pantalla del celular y corría lo que se escribía. -->
        <div v-if="posiblesDuplicados.length" class="bg-amber-50 border border-amber-300 rounded-xl p-3 space-y-2">
          <p class="text-xs font-semibold text-amber-800 flex items-center gap-1.5">
            <ExclamationTriangleIcon class="w-4 h-4 flex-shrink-0" />
            ¿Es {{ posiblesDuplicados.length === 1 ? 'este cliente' : 'alguno de estos clientes' }}? Ya está registrado
          </p>
          <ClientesRepetidosLista :clientes="posiblesDuplicados" @usar="usarClienteExistente" />
        </div>

        <!-- Campos para interesado -->
        <template v-if="nuevoCliente.tipo === 'interesado'">
          <div>
            <label class="text-xs text-gray-500 mb-1.5">Categorías de interés</label>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="cat in categoriasInteresOpts"
                :key="cat"
                type="button"
                @click="toggleCatInteresNuevo(cat)"
                class="px-2.5 py-1 text-xs rounded-full border transition-colors"
                :class="nuevoCliente.categorias_interes.includes(cat)
                  ? 'bg-amber-100 text-amber-700 border-amber-300 font-medium'
                  : 'bg-white text-gray-500 border-gray-200 hover:border-amber-300 hover:text-amber-600'"
              >{{ cat }}</button>
              <span v-if="!categoriasInteresOpts.length" class="text-xs text-gray-400 italic">Cargando...</span>
            </div>
          </div>
          <div>
            <label class="text-xs text-gray-500 mb-1">Notas de interés</label>
            <textarea v-model="nuevoCliente.notas_interes" rows="2" class="input text-sm resize-none" placeholder="¿En qué está interesado?"></textarea>
          </div>
        </template>

        <p v-if="errCliente" class="text-xs text-red-600">{{ errCliente }}</p>
        <div class="flex gap-2">
          <button @click="modoNuevoCliente = false" class="btn-secondary flex-1">Cancelar</button>
          <button @click="crearCliente()" :disabled="creandoCliente || !nuevoClienteValido()" class="btn-primary flex-1">
            {{ creandoCliente ? 'Guardando...' : 'Guardar' }}
          </button>
        </div>
        <ClienteRepetidoHoja
          v-if="repetidosAlGuardar.length"
          :clientes="repetidosAlGuardar"
          @usar="usarClienteExistente"
          @crear="crearCliente({ esOtro: true })"
          @cerrar="repetidosAlGuardar = []"
        />
      </div>

      <button
        @click="step = 2"
        :disabled="!paso1Valido() || !auth.usuario?.firma_url"
        class="btn-primary w-full mt-2"
      >Continuar → Productos</button>
    </template>

    <!-- ═══════════════════════════════════════════════════════ PASO 2 ══ -->
    <template v-else-if="step === 2">

      <!-- ── Catálogo ── -->

      <!-- Selector tienda de búsqueda -->
      <div>
        <label class="label">Buscar en</label>
        <select v-model="tiendaBusqueda" @change="productoResultados = []; fabricaStock = {}" class="input text-sm">
          <option v-for="t in tiendasConStock" :key="t.id" :value="t.id">
            {{ t.nombre }}{{ t.id == tiendaId ? ' (tu tienda)' : '' }}
          </option>
          <option v-if="fabricaId" :value="fabricaId">Bodega Fábrica (Reserva)</option>
        </select>
        <p v-if="tiendaBusqueda == fabricaId" class="mt-1 text-xs text-purple-600 font-medium">
          Consultando reserva de fábrica — los productos se toman directamente de fábrica al cliente
        </p>
        <p v-else-if="auth.isIndependiente" class="mt-1 text-xs text-amber-600 font-medium">
          El producto sale de esta tienda, pero la venta es tuya: no se le suma a ella.
        </p>
        <p v-else-if="tiendaBusqueda && tiendaBusqueda != tiendaId" class="mt-1 text-xs text-amber-600 font-medium">
          Consultando stock de otra tienda — la orden se registra en {{ tiendas.find(t => t.id == tiendaId)?.nombre }}
        </p>
      </div>

      <!-- Buscador de productos -->
      <div class="flex items-start gap-2">
        <Buscador
          v-model="productoQuery" class="flex-1 min-w-0" placeholder="Buscar producto..." fuente="productos"
          :sin-resultados="busquedaHecha && !productoResultados.length && !buscandoProducto"
          @buscar="productoQuery.trim() ? buscarProducto() : limpiarBusqueda()"
        />
        <button @click="buscarProducto" :disabled="buscandoProducto" class="btn-primary px-3 py-2.5">
          Buscar
        </button>
      </div>

      <!-- Cerrar los resultados sin tener que bajar hasta el final -->
      <div v-if="productoResultados.length" class="flex items-center justify-between">
        <p class="text-xs text-gray-400">
          {{ productoResultados.length }}
          {{ productoResultados.length === 1 ? 'resultado' : 'resultados' }}
        </p>
        <button
          type="button"
          @click="limpiarBusqueda"
          class="flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-800 transition-colors"
        >
          <XMarkIcon class="w-3.5 h-3.5" />
          Cerrar resultados
        </button>
      </div>

      <!-- Resultados de productos -->
      <ul v-if="productoResultados.length" class="space-y-2">
        <li
          v-for="p in productoResultados"
          :key="p.id"
          class="bg-white rounded-xl shadow-sm p-3 space-y-2"
        >
          <!-- Fila superior: thumbnail + info + precio -->
          <div class="flex items-center gap-3">
            <button
              @click="p.foto_url && verFoto(p)"
              :class="[
                'flex-shrink-0 w-11 h-11 rounded-lg overflow-hidden bg-gray-100 flex items-center justify-center',
                p.foto_url ? 'cursor-pointer hover:opacity-75 transition-opacity' : 'cursor-default'
              ]"
            >
              <img v-if="p.foto_url" :src="cloudinaryOpt(p.foto_url, 88)" :alt="p.nombre" class="w-full h-full object-cover" />
              <PhotoIcon v-else class="w-5 h-5 text-gray-300" />
            </button>

            <div class="flex-1 min-w-0">
              <p class="font-semibold text-sm text-gray-800 truncate">{{ p.nombre }}</p>
              <p class="text-xs text-gray-400 truncate">
                {{ p.categoria }}
                <span v-if="tiendaBusqueda && tiendaBusqueda != tiendaId"
                  class="ml-1 bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-full font-medium">
                  {{ nombreTiendaBusqueda() }}
                </span>
              </p>
              <!-- Para que el vendedor sepa que puede ofrecerla: "1.40 −15 %". -->
              <p v-if="promosDelProducto(promocionesVigentes, p.id).length" class="flex flex-wrap gap-1 mt-0.5">
                <span
                  v-for="pr in promosDelProducto(promocionesVigentes, p.id)" :key="pr.clave ?? pr.id"
                  class="bg-rose-100 text-rose-700 px-1.5 py-0.5 rounded-full text-xs font-semibold"
                >🏷️ {{ pr.version ? pr.version + ' ' : '' }}{{ textoRebaja(pr) }}</span>
              </p>
            </div>

            <span class="text-sm font-bold text-gray-800 flex-shrink-0">
              ${{ Number(p.precio_base).toLocaleString('es-CO') }}
            </span>
          </div>

          <!-- Fila inferior: stock + botones -->
          <div class="flex items-center justify-between gap-2 pt-0.5">
            <!-- Badges stock -->
            <div class="flex items-center gap-1.5 flex-wrap">
              <span :class="[
                'text-xs font-medium px-2 py-0.5 rounded-full',
                stockLibre(p) > 0 ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-600'
              ]">
                {{ stockLibre(p) > 0
                  ? (piezasPorJuego(p) ? `${enJuegos(stockLibre(p), piezasPorJuego(p))} en stock` : `${stockLibre(p)} en stock`)
                  : 'Sin stock' }}
              </span>
              <span v-if="fabricaStock[p.id] > 0"
                class="text-xs font-medium px-2 py-0.5 rounded-full bg-purple-100 text-purple-700">
                Fábrica: {{ fabricaStock[p.id] }}
              </span>
            </div>

            <!-- Botones de acción.
                 Fabricar y Personalizar salen SIEMPRE, haya stock o no: a veces
                 se manda a fabricar aunque el producto esté en tienda (el del
                 local es exhibición, lo quieren en otro acabado, etc.).
                 Cuando hay stock van en versión suave para que "+ Agregar"
                 siga siendo lo obvio y nadie mande a producción por error. -->
            <div class="flex items-center gap-1.5 flex-wrap justify-end">
              <button
                v-if="hayDisponible(p)"
                @click="agregarItem(p)"
                class="text-xs font-semibold px-3 py-1.5 rounded-lg bg-blue-600 text-white hover:bg-blue-700 transition-colors"
              >{{ p.tiene_tallas ? 'Seleccionar talla' : '+ Agregar' }}</button>

              <button
                @click="aPedidoConVariante(p, 'fabricar')"
                :class="['text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors',
                  hayDisponible(p)
                    ? 'border border-orange-300 text-orange-600 hover:bg-orange-50'
                    : 'bg-orange-500 text-white hover:bg-orange-600']"
              >Fabricar</button>

              <button
                v-if="p.personalizable"
                @click="aPedidoConVariante(p, 'personalizar')"
                :class="['text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors',
                  hayDisponible(p)
                    ? 'border border-purple-300 text-purple-600 hover:bg-purple-50'
                    : 'bg-purple-100 text-purple-700 hover:bg-purple-200']"
              >Personalizar</button>
            </div>
          </div>
        </li>
      </ul>

      <!-- Sin resultados: ofrecer crear producto nuevo -->
      <div
        v-if="auth.puedeCrearProductos && busquedaHecha && !productoResultados.length && !buscandoProducto && !mostrarCrearProducto"
        class="bg-gray-50 border border-dashed border-gray-300 rounded-xl p-4 text-center space-y-2.5"
      >
        <p class="text-sm text-gray-500">No se encontró <strong class="text-gray-700">"{{ productoQuery }}"</strong> en el catálogo.</p>

        <button
          @click="abrirCrearProducto"
          class="text-sm font-semibold text-green-700 border border-green-300 bg-green-50 px-4 py-2 rounded-lg hover:bg-green-100 transition-colors"
        >+ Registrar como nuevo producto</button>
      </div>

      <!-- Link para crear cuando SÍ hay resultados pero no es lo que busca -->
      <div v-if="auth.puedeCrearProductos && busquedaHecha && productoResultados.length && !mostrarCrearProducto" class="text-center">
        <button
          @click="abrirCrearProducto"
          class="text-xs text-gray-400 hover:text-green-700 transition-colors underline underline-offset-2"
        >¿No encuentras lo que buscas? Registrar nuevo producto</button>
      </div>

      <!-- Formulario crear producto nuevo -->
      <div v-if="mostrarCrearProducto" class="bg-green-50 border border-green-200 rounded-xl p-4 space-y-3">
        <div class="flex items-center justify-between">
          <p class="text-sm font-semibold text-green-800">Registrar nuevo producto</p>
          <button @click="mostrarCrearProducto = false" class="text-green-400 hover:text-green-600">
            <XMarkIcon class="w-4 h-4" />
          </button>
        </div>
        <p class="text-xs text-gray-500">El producto quedará guardado en el inventario para que otros vendedores puedan encontrarlo.</p>

        <!-- Nombre -->
        <input
          v-model="crearProductoForm.nombre"
          @input="onNombreNuevoInput"
          class="input text-sm"
          placeholder="Nombre del producto *"
        />

        <!-- Categoría + Precio -->
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label class="text-xs text-gray-600 mb-1 block">Categoría</label>
            <select
              :value="categoriaSelNuevo"
              @change="onCategoriaNuevoSelect($event.target.value)"
              class="input text-sm bg-white"
            >
              <option value="">Sin categoría</option>
              <option v-for="cat in categoriasNuevo" :key="cat" :value="cat">{{ cat }}</option>
              <option value="__nueva__">＋ Nueva…</option>
            </select>
            <input
              v-if="categoriaSelNuevo === '__nueva__'"
              v-model="crearProductoForm.categoria"
              class="input text-sm mt-1"
              placeholder="Escribe la categoría"
              autofocus
            />
          </div>
          <div>
            <label class="text-xs text-gray-600 mb-1 block">Precio base *</label>
            <InputPesos
              v-model="crearProductoForm.precio_base" permite-vacio
              class="input text-sm"
              placeholder="0"
              />
          </div>
        </div>

        <!-- Medidas + Material -->
        <div class="grid grid-cols-2 gap-2">
          <input v-model="crearProductoForm.medidas" class="input text-sm" placeholder="Medidas (ej: 200x90)" />
          <input v-model="crearProductoForm.material" class="input text-sm" placeholder="Material (ej: Cuero)" />
        </div>

        <!-- Foto -->
        <div>
          <label class="text-xs text-gray-600 mb-1.5 block">Foto del producto</label>
          <input ref="fotoNuevoInput" type="file" accept="image/*" class="hidden" @change="onFotoNuevoChange" />
          <div v-if="fotoNuevoPreview" class="space-y-1.5">
            <div class="relative rounded-xl overflow-hidden border-2 border-green-300 bg-white">
              <img :src="fotoNuevoPreview" alt="Vista previa" class="w-full object-contain" style="max-height:180px" />
              <button type="button" @click="quitarFotoNuevo" class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow">
                <XMarkIcon class="w-3.5 h-3.5" />
              </button>
            </div>
            <button type="button" @click="fotoNuevoInput.click()" class="text-xs text-green-700 font-medium hover:underline">Cambiar foto</button>
          </div>
          <button
            v-else
            type="button"
            @click="fotoNuevoInput.click()"
            class="w-full flex flex-col items-center gap-1.5 border-2 border-dashed border-green-300 rounded-xl p-4 hover:bg-green-100 transition-colors"
          >
            <PhotoIcon class="w-6 h-6 text-green-400" />
            <span class="text-xs text-gray-500">Toca para agregar foto</span>
          </button>
        </div>

        <!-- Descripción -->
        <textarea
          v-model="crearProductoForm.descripcion"
          rows="2"
          class="input text-sm resize-none"
          placeholder="Descripción (opcional)"
        />

        <!-- Es tapizado -->
        <label class="flex items-center gap-2 cursor-pointer select-none">
          <input type="checkbox" v-model="crearProductoForm.es_tapizado" class="rounded w-4 h-4 text-amber-600" />
          <span class="text-sm text-gray-700">Lleva tapizado <span class="text-gray-400">(activa selección de tela)</span></span>
        </label>

        <p v-if="crearProductoError" class="text-xs text-red-600">{{ crearProductoError }}</p>
        <p class="text-xs text-amber-600">Se creará con stock 0 y se agregará como fabricación bajo pedido.</p>
        <div class="flex gap-2">
          <button @click="mostrarCrearProducto = false" class="btn-secondary flex-1 text-sm">Cancelar</button>
          <button
            @click="crearYAgregarProducto"
            :disabled="creandoProducto || subiendoFotoNuevo || !crearProductoForm.nombre.trim() || !crearProductoForm.precio_base"
            class="btn-primary flex-1 text-sm disabled:opacity-40"
          >{{ subiendoFotoNuevo ? 'Subiendo foto…' : creandoProducto ? 'Creando…' : 'Crear y agregar' }}</button>
        </div>
      </div>

      <!-- Producto no catalogado -->
      <div>
        <button
          v-if="!modoProductoCustom"
          @click="modoProductoCustom = true"
          class="w-full text-sm text-purple-600 border border-dashed border-purple-300 rounded-xl py-2.5 hover:bg-purple-50 transition-colors font-medium"
        >
          + Producto no está en el catálogo
        </button>

        <div
          :class="['border rounded-xl p-4 space-y-3',
            productoCustomForm.unico ? 'bg-emerald-50 border-emerald-200' : 'bg-purple-50 border-purple-200']"
          v-else
        >
          <div class="flex items-center justify-between">
            <p :class="['text-sm font-semibold', productoCustomForm.unico ? 'text-emerald-800' : 'text-purple-800']">
              {{ productoCustomForm.unico ? 'Mueble único — ya está hecho' : 'Producto personalizado' }}
            </p>
            <button @click="modoProductoCustom = false" class="text-purple-400 hover:text-purple-600">
              <XMarkIcon class="w-4 h-4" />
            </button>
          </div>

          <!-- Modelos que salieron una sola vez: no paga meterlos al catálogo
               ni al inventario, pero tampoco pueden irse al taller, porque el
               mueble ya está terminado y no se va a fabricar otro. -->
          <label class="flex items-center gap-2.5 cursor-pointer select-none">
            <div class="cursor-pointer"
              @click="productoCustomForm.unico = !productoCustomForm.unico"
              :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', productoCustomForm.unico ? 'bg-emerald-500' : 'bg-gray-300']"
            >
              <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', productoCustomForm.unico ? 'translate-x-5' : 'translate-x-0.5']" />
            </div>
            <span class="text-xs text-gray-600">
              Ya lo tenemos hecho — <span class="font-medium">no va a producción</span>
            </span>
          </label>

          <div class="relative">
            <input
              v-model="productoCustomForm.nombre"
              class="input text-sm"
              :placeholder="productoCustomForm.unico ? 'Nombre del mueble * (o escoge uno que ya se vendió)' : 'Nombre del producto *'"
              @input="buscarUnicos(); mostrarUnicos = true"
              @focus="mostrarUnicos = true; buscarUnicos()"
              @blur="ocultarUnicos"
            />
            <!-- Los que ya se vendieron: uno del que salieron varias piezas
                 se escoge aquí en vez de escribirlo otra vez. -->
            <ul
              v-if="productoCustomForm.unico && mostrarUnicos && unicosSugeridos.length"
              class="mt-1 bg-white border border-emerald-200 rounded-xl max-h-64 overflow-y-auto divide-y divide-gray-100"
            >
              <li class="px-3 py-1.5 text-[11px] text-gray-400">Ya vendidos — escoge si es el mismo</li>
              <li
                v-for="u in unicosSugeridos" :key="u.nombre"
                @mousedown.prevent="elegirUnico(u)"
                class="flex items-center gap-2.5 px-3 py-2 cursor-pointer hover:bg-emerald-50"
              >
                <img v-if="u.fotos?.[0]" :src="u.fotos[0]" alt="" class="w-9 h-9 rounded-md object-cover border border-gray-200 flex-shrink-0" />
                <div v-else class="w-9 h-9 rounded-md bg-gray-100 flex-shrink-0" />
                <div class="min-w-0 flex-1">
                  <p class="text-sm font-medium text-gray-800 truncate">{{ u.nombre }}</p>
                  <p class="text-[11px] text-gray-500 truncate">
                    {{ u.categoria ? `${u.categoria} · ` : '' }}vendido {{ u.veces }} {{ u.veces === 1 ? 'vez' : 'veces' }}
                    <template v-if="u.precio_unitario"> · último ${{ Number(u.precio_unitario).toLocaleString('es-CO') }}</template>
                  </p>
                </div>
              </li>
            </ul>
          </div>
          <input
            v-model="productoCustomForm.categoria"
            class="input text-sm"
            placeholder="Categoría (ej: comedor, silla, sofá...)"
          />
          <div class="grid grid-cols-2 gap-2">
            <div>
              <label class="text-xs text-gray-500">Cantidad *</label>
              <input v-numero="'entero'" v-model.number="productoCustomForm.cantidad" type="number" min="1" class="input text-sm" />
            </div>
          </div>
          <!-- Fotos -->
          <div>
            <p class="text-xs text-gray-500 mb-1.5">
              {{ productoCustomForm.unico ? 'Fotos del mueble' : 'Fotos o referencia' }}
              <span class="text-gray-400">(opcional)</span>
            </p>
            <div class="flex flex-wrap gap-2">
              <div v-for="(f, i) in productoCustomForm.fotos" :key="f.preview" class="relative">
                <img :src="f.preview" alt="Foto" class="w-20 h-20 rounded-lg object-cover border border-gray-200" />
                <span v-if="f.url" class="absolute inset-0 flex items-center justify-center pointer-events-none"><PlayIcon class="w-7 h-7 text-white drop-shadow" /></span>
                <button
                  type="button"
                  @click="quitarFotoProductoCustom(i)"
                  class="absolute -top-1.5 -right-1.5 bg-white rounded-full p-0.5 shadow text-red-400 hover:text-red-600"
                ><XMarkIcon class="w-3.5 h-3.5" /></button>
              </div>
              <label
                :class="['w-20 h-20 flex flex-col items-center justify-center gap-1 border-2 border-dashed rounded-lg text-[11px] text-gray-400 cursor-pointer transition-colors',
                  productoCustomForm.unico ? 'border-emerald-200 hover:border-emerald-400 hover:text-emerald-600' : 'border-purple-200 hover:border-purple-400 hover:text-purple-600']"
              >
                <PhotoIcon class="w-5 h-5" />
                Subir foto
                <input type="file" accept="image/*" multiple class="hidden" @change="onFotosProductoCustom" />
              </label>
              <!-- Un video corto (máx. 30 s): pasa al carrito como las fotos. -->
              <AgregarVideo
                v-if="productoCustomForm.fotos.length < 10"
                carpeta="bocetos"
                :class="['w-20 h-20 flex flex-col items-center justify-center gap-1 border-2 border-dashed rounded-lg text-xs text-gray-400 cursor-pointer transition-colors',
                  productoCustomForm.unico ? 'border-emerald-200 hover:border-emerald-400 hover:text-emerald-600' : 'border-purple-200 hover:border-purple-400 hover:text-purple-600']"
                @subido="url => productoCustomForm.fotos.push({ blob: null, url, preview: miniatura(url) })"
              />
            </div>
          </div>

          <p v-if="productoCustomForm.unico" class="text-xs text-emerald-700">
            No entra al catálogo ni al inventario, y el taller no lo ve. El precio
            se lo pones abajo, en el carrito.
          </p>
          <p v-else class="text-xs text-amber-600">El precio se define después con el cotizador IA o manualmente.</p>
          <div class="flex gap-2">
            <button @click="cancelarProductoCustom" class="btn-secondary flex-1 text-sm">Cancelar</button>
            <button
              @click="agregarProductoCustom"
              :disabled="!productoCustomForm.nombre.trim() || productoCustomForm.cantidad < 1"
              class="btn-primary flex-1 text-sm disabled:opacity-40"
            >Agregar al carrito</button>
          </div>
        </div>
      </div>

      <!-- fin catálogo -->

      <!-- ── Restauración: mueble que trae el cliente ──
           Va plegado. Se abre solo si el cliente además trae algo para
           restaurar, sin sacar del carrito lo que ya se agregó del catálogo. -->
      <button
        type="button"
        @click="mostrarFormRestauracion = !mostrarFormRestauracion"
        :class="['w-full flex items-center justify-between gap-2 rounded-xl border px-4 py-3 text-sm font-medium transition-colors',
          mostrarFormRestauracion
            ? 'bg-indigo-600 text-white border-indigo-600'
            : 'bg-white text-indigo-700 border-indigo-200 hover:border-indigo-400']"
      >
        <span>🛠️ ¿Trae un mueble para restaurar?</span>
        <ChevronDownIcon :class="['w-4 h-4 transition-transform', mostrarFormRestauracion ? 'rotate-180' : '']" />
      </button>

      <template v-if="mostrarFormRestauracion">
        <div class="bg-indigo-50 border border-indigo-200 rounded-xl p-4 space-y-3">
          <p class="text-sm font-semibold text-indigo-800">Agregar mueble a restaurar</p>
          <p class="text-xs text-indigo-600 -mt-1">
            Mueble que trae el cliente (tapizado, laca, lijado…). No descuenta inventario y va directo a producción.
          </p>
          <input
            v-model="restauracionItem.nombre_mueble"
            class="input text-sm"
            placeholder="Mueble (ej: Sofá 3 puestos, Silla comedor...)"
          />
          <!-- Cantidad arriba: los trabajos dicen a cuántas unidades se les hace -->
          <div>
            <label class="text-xs text-gray-500">¿Cuántas unidades trae el cliente?</label>
            <input v-numero="'entero'" v-model.number="restauracionItem.cantidad" type="number" min="1" class="input text-sm" />
          </div>

          <!-- Trabajos a realizar, separados (lista de Gestión → Ajustes) -->
          <div class="space-y-1.5">
            <p class="text-xs font-semibold text-gray-600">Trabajos a realizar</p>
            <div
              v-for="(t, i) in restauracionItem.trabajos ?? []" :key="t.nombre"
              :class="['flex items-center gap-2 rounded-lg border px-2.5 py-1.5 bg-white',
                t.marcado ? 'border-indigo-400' : 'border-gray-200']"
            >
              <label class="flex items-center gap-2 flex-1 min-w-0 cursor-pointer select-none">
                <input type="checkbox" :checked="t.marcado" @change="marcarTrabajo(t)" class="w-4 h-4 rounded accent-indigo-600 flex-shrink-0" />
                <span :class="['text-sm truncate', t.marcado ? 'text-gray-800 font-medium' : 'text-gray-600']">{{ t.nombre }}</span>
              </label>
              <template v-if="t.marcado && restauracionItem.cantidad > 1">
                <input
                  v-numero="'entero'"
                  v-model.number="t.cantidad" type="number" min="1" :max="restauracionItem.cantidad"
                  class="w-14 rounded-md border border-gray-300 px-1.5 py-1 text-sm text-center"
                  :aria-label="`Cuántas unidades llevan ${t.nombre}`"
                />
                <span class="text-xs text-gray-400 whitespace-nowrap">de {{ restauracionItem.cantidad }}</span>
              </template>
              <button
                v-if="t.propio" type="button" @click="quitarTrabajoPropio(i)"
                class="text-gray-400 hover:text-red-500 flex-shrink-0" :aria-label="`Quitar ${t.nombre}`"
              ><XMarkIcon class="w-4 h-4" /></button>
            </div>
            <form class="flex gap-2" @submit.prevent="agregarTrabajoPropio">
              <input v-model="trabajoPropio" maxlength="60" class="input text-sm flex-1 min-w-0" placeholder="Otro trabajo (solo para este mueble)" />
              <button type="submit" :disabled="!trabajoPropio.trim()" class="px-3 py-2 bg-indigo-600 text-white rounded-lg text-xs font-semibold disabled:opacity-50">Agregar</button>
            </form>
          </div>

          <!-- Notas: salen junto a los trabajos en lo que hay que hacerle -->
          <div>
            <label class="text-xs text-gray-500">Notas de lo que hay que hacerle <span class="text-gray-400">(opcional)</span></label>
            <textarea
              v-model="restauracionItem.descripcion_trabajo"
              rows="2"
              class="input text-sm"
              placeholder="Ej: la pata trasera está suelta, conservar el color original"
            />
          </div>
          <p v-if="trabajoRestauracionTexto" class="text-xs text-indigo-800 bg-white border border-indigo-100 rounded-lg px-3 py-2">
            <span class="font-semibold">Quedará así:</span> {{ trabajoRestauracionTexto }}
          </p>

          <!-- Foto del mueble -->
          <div>
            <p class="text-xs text-gray-500 mb-1.5">Foto del mueble <span class="text-gray-400">(opcional — mejora el cálculo de la IA)</span></p>
            <div v-if="restauracionItem.foto_preview" class="relative">
              <img
                :src="restauracionItem.foto_preview"
                alt="Foto mueble"
                class="w-full rounded-xl object-cover border border-indigo-200 max-h-40"
              />
              <button
                type="button"
                @click="quitarFotoRestauracionForm"
                class="absolute top-2 right-2 bg-white rounded-full p-1 shadow text-red-400 hover:text-red-600"
              >
                <XMarkIcon class="w-4 h-4" />
              </button>
            </div>
            <label
              v-else
              class="flex items-center justify-center gap-2 border-2 border-dashed border-indigo-200 rounded-xl py-4 text-sm text-gray-400 cursor-pointer hover:border-indigo-400 hover:text-indigo-500 transition-colors"
            >
              <PhotoIcon class="w-5 h-5" />
              Subir foto
              <input type="file" accept="image/*" class="hidden" @change="onFotoRestauracionForm" />
            </label>
          </div>

          <div>
            <label class="text-xs text-gray-500">Precio{{ restauracionItem.cantidad > 1 ? ' por unidad' : '' }}</label>
            <InputPesos v-model="restauracionItem.precio_unitario" permite-vacio placeholder="0" class="input text-sm"
            />
          </div>

          <!-- Retapizar -->
          <label class="flex items-center gap-2 cursor-pointer select-none">
            <input
              type="checkbox"
              v-model="restauracionItem._retapizar"
              class="w-4 h-4 rounded accent-indigo-600"
            />
            <span class="text-sm text-gray-700 font-medium">Retapizar</span>
          </label>

          <div v-if="restauracionItem._retapizar" class="bg-amber-50 border border-amber-200 rounded-xl p-3 space-y-2">
            <p class="text-xs font-semibold text-amber-800">Selecciona la tela <span class="text-red-500">*</span></p>

            <TelaPicker :seleccion="getTelaSelection(restauracionItem, 'tela')" etiqueta="Tela" />

            <p v-if="!telaResumidaCampo(restauracionItem, 'tela')" class="text-xs text-amber-600 italic">
              Selecciona qué tela usará el tapicero
            </p>
          </div>

          <!-- Cotizador IA (en el formulario, antes de agregar) -->
          <div>
            <button
              type="button"
              @click="restauracionCalc.mostrar = !restauracionCalc.mostrar"
              :disabled="!restauracionItem.nombre_mueble.trim()"
              class="flex items-center gap-1.5 text-xs text-indigo-600 font-medium hover:text-indigo-800 transition-colors disabled:opacity-40"
            >
              <SparklesIcon class="w-3.5 h-3.5" />
              {{ restauracionCalc.mostrar ? 'Ocultar cotizador' : 'Calcular precio con IA' }}
            </button>

            <div v-if="restauracionCalc.mostrar" class="mt-2 bg-indigo-50 border border-indigo-200 rounded-xl p-3 space-y-3">
              <p class="text-xs text-gray-500">La IA usará el mueble, el trabajo y las tarifas de costo configuradas.</p>
              <button
                type="button"
                @click="calcularRestauracionForm"
                :disabled="restauracionCalc.calculando || !restauracionItem.nombre_mueble.trim()"
                class="w-full btn-primary text-xs py-2 disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="restauracionCalc.calculando" class="w-3.5 h-3.5" />
                <SparklesIcon  v-else class="w-3.5 h-3.5" />
                {{ restauracionCalc.calculando ? 'Calculando...' : 'Calcular precio' }}
              </button>

              <!-- El costo y el desglose solo llegan a quien ve costos (CostosVisibles en el servidor). -->
              <div v-if="restauracionCalc.resultado" class="bg-white rounded-lg border border-indigo-100 p-3 space-y-2">
                <div v-if="veElCosto(restauracionCalc.resultado)" class="flex justify-between items-center text-sm">
                  <span class="text-gray-500">Costo del servicio{{ restauracionCalc.resultado.cantidad > 1 ? ' (c/u)' : '' }}</span>
                  <span class="font-semibold text-gray-800">${{ (restauracionCalc.resultado.precio_fabricacion ?? 0).toLocaleString('es-CO') }}</span>
                </div>
                <div class="flex justify-between items-center text-sm">
                  <span class="text-gray-500">Precio sugerido al cliente{{ restauracionCalc.resultado.cantidad > 1 ? ' (c/u)' : '' }}</span>
                  <span class="font-bold text-green-700">${{ (restauracionCalc.resultado.precio_sugerido_venta ?? 0).toLocaleString('es-CO') }}</span>
                </div>

                <details v-if="veElCosto(restauracionCalc.resultado)" class="text-xs text-gray-500">
                  <summary class="cursor-pointer hover:text-gray-700 select-none">Ver desglose</summary>
                  <div class="mt-2 space-y-2">
                    <div v-if="restauracionCalc.resultado.desglose_materiales?.length">
                      <p class="font-medium text-gray-600 mb-1">Materiales</p>
                      <div v-for="m in restauracionCalc.resultado.desglose_materiales" :key="m.descripcion" class="flex justify-between">
                        <span>{{ m.descripcion }}</span>
                        <span>${{ (m.subtotal ?? 0).toLocaleString('es-CO') }}</span>
                      </div>
                    </div>
                    <div v-if="restauracionCalc.resultado.desglose_mano_obra?.length">
                      <p class="font-medium text-gray-600 mb-1">Mano de obra</p>
                      <div v-for="m in restauracionCalc.resultado.desglose_mano_obra" :key="m.descripcion" class="flex justify-between">
                        <span>{{ m.descripcion }}</span>
                        <span>${{ (m.subtotal ?? 0).toLocaleString('es-CO') }}</span>
                      </div>
                    </div>
                  </div>
                </details>

                <p v-if="restauracionCalc.resultado.notas && !restauracionCalc.resultado.notas.includes('⚠︎')" class="text-xs text-amber-600 italic">
                  {{ restauracionCalc.resultado.notas }}
                </p>
                <div v-if="restauracionCalc.resultado.notas?.includes('⚠︎')" class="bg-amber-50 border border-amber-300 rounded-lg p-2.5">
                  <p class="text-xs font-semibold text-amber-800 mb-1">Consultar antes de confirmar:</p>
                  <p v-for="l in restauracionCalc.resultado.notas.split('\n').filter(x => x.trim())" :key="l"
                     :class="['text-xs', l.includes('⚠︎') ? 'text-amber-700' : 'text-amber-600 italic']">{{ l }}</p>
                </div>

                <div :class="['grid gap-2 pt-1', veElCosto(restauracionCalc.resultado) ? 'grid-cols-2' : 'grid-cols-1']">
                  <button v-if="veElCosto(restauracionCalc.resultado)" type="button" @click="aplicarPrecioRestauracion(restauracionCalc.resultado.precio_fabricacion)" class="btn-secondary text-xs py-1.5">
                    Usar costo
                  </button>
                  <button type="button" @click="aplicarPrecioRestauracion(restauracionCalc.resultado.precio_sugerido_venta)" class="btn-primary text-xs py-1.5">
                    Usar sugerido
                  </button>
                </div>
              </div>
            </div>
          </div>

          <button
            @click="agregarItemRestauracion"
            :disabled="!restauracionItem.nombre_mueble.trim()"
            class="btn-primary w-full text-sm disabled:opacity-40"
          >+ Agregar al carrito</button>
        </div>
      </template>

      <!-- Carrito -->
      <div v-if="items.length" class="space-y-3">
        <p class="text-sm font-semibold text-gray-600">Carrito ({{ items.length }} ítem{{ items.length > 1 ? 's' : '' }})</p>

        <div
          v-for="{ item, idx } in carritoAlReves"
          :key="idx"
          class="bg-white rounded-xl shadow-sm p-3 space-y-2"
        >
          <div class="flex justify-between items-start">
            <div class="flex-1 min-w-0">
              <!-- Número de orden de compra -->
              <p class="text-[10px] font-bold text-blue-500 tracking-wide mb-0.5">ÍTEM #{{ idx + 1 }}</p>
              <!-- El nombre se corrige aquí mismo cuando lo escribió el
                   vendedor (restauración, diseño especial, producto sin
                   catálogo). Equivocarse en una letra no puede obligar a
                   borrar el ítem y volverlo a armar entero. El del catálogo
                   no se toca: ese nombre es el del producto. -->
              <input
                v-if="item.producto_id === null"
                :value="item.nombre"
                @input="renombrarItem(item, $event.target.value)"
                type="text"
                placeholder="Nombre del mueble"
                class="w-full font-medium text-sm text-gray-800 bg-transparent border-b border-dashed border-gray-300 focus:border-blue-500 focus:outline-none py-0.5"
              />
              <p v-else class="font-medium text-sm text-gray-800 truncate">{{ item.nombre }}</p>
              <div class="flex flex-wrap items-center gap-1 mt-0.5">
                <span v-if="item._fabricar_pedido"
                  class="bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-full text-xs font-semibold">
                  🔨 Para fabricar
                </span>
                <span v-else-if="item._producto_unico"
                  class="bg-emerald-100 text-emerald-700 px-1.5 py-0.5 rounded-full text-xs font-semibold">
                  🏷️ Único — ya hecho
                </span>
                <!-- Antes que "Diseño especial": por dentro una restauración
                     también es un personalizado sin catálogo, y salía así
                     (sobre todo al obsequiarla: el regalo esconde lo demás que
                     la nombra). Obsequiada sigue siendo una restauración
                     (usuario, 2026-11-28). Misma regla que OrdenItem::tipo_item. -->
                <span v-else-if="item._es_restauracion"
                  class="bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-full text-xs font-semibold">
                  🛠️ Restauración
                </span>
                <span v-else-if="item.producto_id === null && item.es_personalizado"
                  class="bg-indigo-100 text-indigo-700 px-1.5 py-0.5 rounded-full text-xs font-semibold">
                  ✏️ Diseño especial
                </span>
                <span v-else-if="item._retapizar"
                  class="bg-orange-100 text-orange-700 px-1.5 py-0.5 rounded-full text-xs font-semibold">
                  {{ trabajoInfo(item).icono }} {{ trabajoInfo(item).label }}
                </span>
                <span v-if="item.variante_label"
                  class="bg-purple-100 text-purple-700 px-1.5 py-0.5 rounded-full text-xs font-medium">
                  <SwatchIcon class="w-3 h-3 inline-block mr-0.5 -mt-0.5" />{{ item.variante_label }}
                </span>
                <span v-if="item.tienda_origen"
                  class="bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-full font-medium text-xs">
                  <MapPinIcon class="w-3.5 h-3.5 inline-block mr-0.5 -mt-0.5" />{{ item.tienda_origen }}
                </span>
                <span v-if="promoDe(item)"
                  class="bg-rose-100 text-rose-700 px-1.5 py-0.5 rounded-full text-xs font-semibold">
                  🏷️ Promoción {{ textoRebaja(promoDe(item)) }}
                </span>
                <span v-if="!item._fabricar_pedido && !(item.producto_id === null && item.es_personalizado) && !item.variante_label && !item.tienda_origen" class="text-xs text-gray-400">
                  {{ item.categoria }}
                </span>
              </div>
            </div>
            <button @click="quitarItem(idx)" class="text-red-400 hover:text-red-600 ml-2"><XMarkIcon class="w-5 h-5" /></button>
          </div>

          <!-- Se lo lleva ahora: solo lo que ya existe. El reloj sí, el comedor no. -->
          <label
            v-if="sePuedeLlevar(item)"
            :class="['flex items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs cursor-pointer select-none border',
              item._llevar_ahora ? 'bg-green-50 border-green-300 text-green-800' : 'bg-gray-50 border-gray-200 text-gray-600']"
          >
            <input type="checkbox" v-model="item._llevar_ahora" class="rounded border-gray-300 text-green-600 focus:ring-green-500" />
            <span class="font-medium">🛍️ Se lo lleva ahora</span>
            <span class="text-gray-400">— sale de la tienda con el cliente</span>
          </label>

          <!-- A pedido (personalizado o a fabricar) de un producto del
               catálogo: de cuál versión se parte —con baúl, otra medida—. -->
          <button
            v-if="item.producto_id && (item.es_personalizado || item._fabricar_pedido) && !item._producto_unico && !item._es_restauracion"
            type="button"
            @click="cambiarVersionAPedido(idx)"
            :disabled="abriendoCambio === idx"
            class="inline-flex items-center gap-1 text-xs font-medium text-purple-600 hover:text-purple-800 disabled:opacity-40"
          >
            <SwatchIcon class="w-3.5 h-3.5" />
            {{ abriendoCambio === idx ? 'Abriendo...' : (item.variante_label ? `Versión: ${item.variante_label} — cambiar` : 'Elegir versión (medida, con baúl…)') }}
          </button>

          <!-- Corregir la tela/medida y de dónde sale, sin sacarlo del carrito.
               Equivocarse de tela es el error más fácil de cometer vendiendo, y
               antes costaba borrar el ítem y volver a armarlo con su cantidad,
               su descuento y sus fotos. -->
          <div
            v-if="item.producto_id && !item._fabricar_pedido && !item.es_personalizado"
            class="flex flex-wrap items-center gap-2"
          >
            <button
              type="button"
              @click="cambiarVariante(idx)"
              :disabled="abriendoCambio === idx"
              class="inline-flex items-center gap-1 text-xs font-medium text-purple-600 hover:text-purple-800 disabled:opacity-40"
            >
              <SwatchIcon class="w-3.5 h-3.5" />
              {{ abriendoCambio === idx ? 'Abriendo...' : (item.variante_label ? 'Cambiar tela / medida' : 'Elegir tela / medida') }}
            </button>

            <div class="flex items-center gap-1 ml-auto">
              <MapPinIcon class="w-3.5 h-3.5 text-gray-400" />
              <select
                :value="item.tienda_origen_id ?? tiendaId"
                @change="cambiarTiendaItem(idx, $event.target.value)"
                :disabled="abriendoCambio === idx"
                class="text-xs text-gray-600 bg-transparent border border-gray-200 rounded-lg px-1.5 py-1 focus:outline-none focus:border-blue-400 disabled:opacity-40"
              >
                <option v-for="t in tiendasConStock" :key="t.id" :value="t.id">{{ t.nombre }}</option>
              </select>
              <span class="text-xs text-gray-400 whitespace-nowrap">
                {{ item._piezas_por_juego ? enJuegos(item.stock_libre, item._piezas_por_juego) : (item.stock_libre ?? 0) }} disp.
              </span>
            </div>
          </div>

          <!-- Sin esto solo se veía "0 disp." en gris y la orden se caía al crearla. -->
          <p v-if="!item._piezas_por_juego && !item.es_personalizado && !item._producto_unico && item.producto_id && item.stock_libre != null && item.cantidad > stockEnUnidad(item)"
            class="text-xs text-red-600 font-medium">
            {{ stockEnUnidad(item) > 0
              ? `Solo hay ${stockEnUnidad(item)} en esa tienda.`
              : 'Sin stock en esa tienda: cambia la medida o la tela, la tienda, o mándalo a fabricar.' }}
          </p>

          <!-- Producto que viene en juego: se vende completo o por piezas
               (el cliente quiere una sola, o solo queda media pareja). -->
          <div v-if="item._piezas_por_juego" class="space-y-1">
            <div class="flex rounded-lg border border-gray-200 overflow-hidden text-xs font-medium">
              <button type="button" @click="cambiarModoJuego(item, true)"
                :class="['flex-1 py-1.5 transition-colors', item._por_juego ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
                Juego completo ({{ item._piezas_por_juego }} piezas)
              </button>
              <button type="button" @click="cambiarModoJuego(item, false)"
                :class="['flex-1 py-1.5 transition-colors border-l border-gray-200', !item._por_juego ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
                Piezas sueltas
              </button>
            </div>
            <p v-if="!item.es_personalizado && item.cantidad > stockEnUnidad(item)" class="text-xs text-amber-600">
              Solo hay {{ enJuegos(item.stock_libre, item._piezas_por_juego) }} en esa tienda.
            </p>
          </div>

          <div class="grid grid-cols-2 gap-2">
            <div>
              <label class="text-xs text-gray-500">
                {{ item._piezas_por_juego ? (item._por_juego ? 'Juegos' : 'Piezas') : 'Cantidad' }}
              </label>
              <input
                v-numero="'entero'"
                v-model.number="item.cantidad"
                type="number" min="1"
                :max="item.es_personalizado ? undefined : stockEnUnidad(item)"
                class="input text-sm"
              />
            </div>
            <div>
              <label class="text-xs text-gray-500">
                {{ item._piezas_por_juego ? (item._por_juego ? 'Precio por juego' : 'Precio por pieza') : 'Precio unitario' }}
              </label>
              <div v-if="item._regalo" class="flex items-center gap-2 h-9 px-3 bg-pink-50 border border-pink-300 rounded-lg">
                <GiftIcon class="w-4 h-4 text-pink-500 flex-shrink-0" />
                <span class="text-xs text-pink-700 font-medium">Regalo · $0</span>
              </div>
              <div v-else-if="item.es_personalizado && item._cotizarPrecio" class="flex items-center gap-2 h-9 px-3 bg-violet-50 border border-violet-300 rounded-lg">
                <CurrencyDollarIcon class="w-4 h-4 text-violet-500 flex-shrink-0" />
                <span class="text-xs text-violet-700 font-medium">Por definir</span>
              </div>
              <InputPesos
                v-else
                v-model="item.precio_unitario"
                :class="['input text-sm', item.es_personalizado && !item.precio_unitario ? 'border-amber-400 bg-amber-50' : '']"
              />
            </div>
          </div>

          <!-- Promoción de la tienda: el precio de arriba es el de lista; lo
               que paga el cliente es este. Lo pone el sistema, no el vendedor. -->
          <div
            v-if="promoDe(item)"
            class="text-xs border border-rose-200 rounded-lg px-2.5 py-1.5 flex items-baseline gap-1.5 flex-wrap"
          >
            <span class="font-semibold text-rose-700">{{ promoDe(item).nombre || 'Promoción' }}</span>
            <span class="text-gray-400 line-through">${{ pesos(item.precio_unitario) }}</span>
            <span class="text-gray-400">→</span>
            <span class="font-bold text-gray-800">${{ pesos(item.precio_unitario - rebajaDePromo(promoDe(item), item)) }}</span>
            <span class="text-gray-400">· hasta el {{ textoHasta(promoDe(item).fecha_fin) }}</span>
            <span class="text-gray-500">· {{ textoAlcance(promoDe(item)) }}</span>
            <span v-if="promoDe(item).nota" class="w-full text-gray-500">{{ promoDe(item).nota }}</span>
          </div>

          <!-- Regalo / cortesía — cualquier ítem se puede obsequiar -->
          <label class="flex items-center gap-2.5 cursor-pointer select-none">
            <div class="cursor-pointer"
              @click="toggleRegalo(item)"
              :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', item._regalo ? 'bg-pink-500' : 'bg-gray-300']"
            >
              <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', item._regalo ? 'translate-x-5' : 'translate-x-0.5']" />
            </div>
            <span class="text-xs text-gray-600 flex items-center gap-1">
              <GiftIcon class="w-3.5 h-3.5 text-pink-500" /> Regalo / cortesía (precio $0)
            </span>
          </label>

          <!-- Descuento — en pesos o en %, lo que le resulte natural al vendedor -->
          <div v-if="!item._cotizarPrecio && !item._regalo" class="flex items-center gap-2 flex-wrap">
            <label class="text-xs text-gray-500 flex-shrink-0">Descuento c/u</label>

            <div class="flex items-center gap-1">
              <button
                v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
                :key="m.v" type="button"
                @click="item._descuento_modo = m.v"
                :class="['w-7 h-7 rounded-lg text-xs font-bold border transition-colors',
                  (item._descuento_modo ?? 'monto') === m.v
                    ? 'bg-gray-700 text-white border-gray-700'
                    : 'bg-white text-gray-500 border-gray-300']"
              >{{ m.t }}</button>
            </div>

            <InputPesos
              v-if="(item._descuento_modo ?? 'monto') !== 'pct'"
              v-model="item._descuento_valor"
              placeholder="0"
              class="w-24 input text-sm text-right"
            />
            <input
              v-numero="'decimal'"
              v-else
              v-model.number="item._descuento_valor"
              type="number"
              min="0"
              :max="(item._descuento_modo ?? 'monto') === 'pct' ? 99 : item.precio_unitario"
              step="1"
              placeholder="0"
              class="w-24 input text-sm text-right"
            />

            <!-- En cuánto estaba y en cuánto queda: lo justo para confirmar
                 que el descuento entró bien, sin ir a comprobarlo al total. -->
            <div
              v-if="descuentoItemMonto(item) > 0 && Number(item._descuento_valor)"
              class="text-xs bg-green-50 px-2 py-1 rounded-lg flex items-baseline gap-1.5 flex-shrink-0"
            >
              <!-- Con promoción, el descuento se hace sobre el precio de promoción. -->
              <span class="text-gray-400 line-through">${{ pesos(item.precio_unitario - rebajaDePromo(promoDe(item), item)) }}</span>
              <span class="text-gray-400">→</span>
              <span class="text-green-700 font-bold">${{ pesos(precioEfectivo(item)) }}</span>
            </div>
          </div>

          <!-- Toggle consultar precio — para cualquier ítem personalizado.
               El mueble único no: no hay nada que cotizar, ya está hecho. -->
          <label
            v-if="(item.es_personalizado || esCambioTela(item)) && !item._regalo && !item._producto_unico"
            class="flex items-center gap-2.5 cursor-pointer select-none mt-0.5"
          >
            <div class="cursor-pointer"
              @click="item._cotizarPrecio = !item._cotizarPrecio"
              :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', item._cotizarPrecio ? 'bg-violet-600' : 'bg-gray-300']"
            >
              <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', item._cotizarPrecio ? 'translate-x-5' : 'translate-x-0.5']" />
            </div>
            <span class="text-xs text-gray-600">
              {{ item._cotizarPrecio ? 'Consultar precio al enviar la orden' : 'Ingresar precio manualmente' }}
            </span>
          </label>

          <!-- Advertencia precio vacío — solo si no está en modo cotizar -->
          <p v-if="(item.es_personalizado || item._retapizar) && !item._fabricar_pedido && !item.precio_unitario && !item._cotizarPrecio && !item._regalo" class="text-xs text-amber-600 mt-0.5">
            {{ item._producto_unico ? 'Ponle el precio de venta'
              : esCambioTela(item) ? 'Sin precio — ponle el precio con la tela nueva o activa "Consultar precio"'
              : item._retapizar ? 'Sin precio — ponle el precio del mueble (súmale el arreglo si se cobra)'
              : 'Sin precio — usa el cotizador IA o ingrésalo manualmente' }}
          </p>

          <!-- Llevar a fábrica: el mueble que está en el almacén se aparta y
               se manda a la fábrica (cambio de tela, de color o un arreglo)
               antes de entregarlo. Solo para lo que es de stock: lo
               personalizado y lo que se fabrica ya pasan por el taller. -->
          <label
            v-if="sePuedeRetapizar(item)"
            :class="['flex items-center gap-2 rounded-lg px-2.5 py-1.5 text-xs cursor-pointer select-none border',
              item._retapizar ? 'bg-orange-50 border-orange-300 text-orange-800' : 'bg-gray-50 border-gray-200 text-gray-600']"
          >
            <input type="checkbox" :checked="item._retapizar" @change="toggleRetapizar(item)" class="rounded border-gray-300 text-orange-600 focus:ring-orange-500" />
            <span class="font-medium">🏭 Llevar a fábrica antes de entregar</span>
            <span class="text-gray-400">— arreglo o cambio; se aparta y entra a producción</span>
          </label>

          <div v-if="item._retapizar" class="grid grid-cols-2 sm:grid-cols-4 gap-1.5">
            <button
              v-for="t in TRABAJOS_FABRICA" :key="t.k" type="button"
              @click="elegirTrabajo(item, t.k)"
              :class="['rounded-lg border px-2 py-1.5 text-xs font-semibold transition-colors',
                trabajoDe(item) === t.k
                  ? 'bg-orange-600 border-orange-600 text-white'
                  : 'bg-white border-gray-200 text-gray-600 hover:border-orange-300']"
            >{{ t.icono }} {{ t.label }}</button>
          </div>

          <!-- Personalizado flag — oculto para fabricar bajo pedido, para el
               mueble único (que no es algo que se vaya a personalizar) y para
               el que se manda a cambiar de tela, que ya es una cosa o la otra. -->
          <label v-if="!item._es_restauracion && !item._fabricar_pedido && !item._producto_unico && !item._retapizar" :class="['flex items-center gap-2 text-sm text-gray-600', item.producto_id === null ? 'opacity-60 cursor-default' : 'cursor-pointer']">
            <input
              type="checkbox"
              :checked="item.es_personalizado"
              @change="togglePersonalizado(item)"
              :disabled="item.producto_id === null"
              class="rounded"
            />
            {{ item.producto_id === null ? 'Producto personalizado (sin catálogo)' : 'Ítem personalizado' }}
          </label>

          <!-- ── Para fabricar bajo pedido ──
               Es el mismo diseño del catálogo, pero casi nunca sale idéntico:
               otra tela u otro color, otra medida, un detalle. Antes solo se
               podía elegir la tela (y solo si era tapizado), y lo demás había
               que decirlo de palabra. Va todo a producción igual que un
               personalizado. -->
          <template v-if="item._fabricar_pedido">
            <div class="bg-amber-50 border border-amber-200 rounded-xl p-3 space-y-3">
              <p class="text-xs font-semibold text-amber-800">¿Cómo se fabrica?</p>

              <div class="space-y-1">
                <label class="text-xs text-gray-500">
                  Tela / color
                  <span v-if="item._esTapizado" class="text-red-500">*</span>
                  <span v-else class="text-gray-300">— opcional, si lleva</span>
                </label>
                <TelaPicker
                  :seleccion="getTelaSelection(item, 'tela')"
                  etiqueta="Tela"
                  :producto-id="item.producto_id"
                  :config-id="item._config_id"
                  :cantidad="item.cantidad"
                />
                <p v-if="item._esTapizado && !telaResumidaCampo(item, 'tela') && marcasConStock().length" class="text-xs text-amber-600 italic">
                  Selecciona la tela para que producción sepa cuál usar
                </p>
              </div>

              <div>
                <label class="text-xs text-gray-500">Medidas <span class="text-gray-300">— solo si cambian</span></label>
                <div class="grid grid-cols-3 gap-2 mt-0.5">
                  <div>
                    <label class="text-xs text-gray-400">Largo (cm)</label>
                    <input v-numero="'decimal'" v-model.number="item.specs.largo_cm" type="number" min="1" placeholder="ej: 220" class="input text-sm" />
                  </div>
                  <div>
                    <label class="text-xs text-gray-400">Ancho (cm)</label>
                    <input v-numero="'decimal'" v-model.number="item.specs.ancho_cm" type="number" min="1" placeholder="ej: 95" class="input text-sm" />
                  </div>
                  <div>
                    <label class="text-xs text-gray-400">Alto (cm)</label>
                    <input v-numero="'decimal'" v-model.number="item.specs.alto_cm" type="number" min="1" placeholder="ej: 88" class="input text-sm" />
                  </div>
                </div>
              </div>

              <div>
                <label class="text-xs text-gray-500">Notas para el taller <span class="text-gray-300">— opcional</span></label>
                <textarea
                  v-model="item.specs_notas"
                  placeholder="Ej: patas en negro mate, sin botones en el espaldar, laca nogal…"
                  rows="2"
                  class="input text-sm resize-none mt-0.5"
                />
              </div>
            </div>
          </template>

          <!-- ── Cambio de color o arreglo: no hay tela, hay que decir qué ── -->
          <div v-if="item._retapizar && !esCambioTela(item)" class="bg-orange-50 border border-orange-200 rounded-xl p-3 space-y-2">
            <div>
              <p class="text-xs font-semibold text-orange-800">
                {{ trabajoInfo(item).pregunta }}
                <span class="text-red-500">*</span>
              </p>
              <p class="text-xs text-gray-500 mt-0.5">
                Mueble:
                <span class="font-medium text-gray-700">{{ item.variante_label || 'sin especificar' }}</span>
                <span v-if="!item.variante_label"> — elígelo arriba en "Elegir tela / medida" para que la fábrica sepa cuál recoger.</span>
              </p>
            </div>
            <textarea
              v-model="item.specs_notas"
              :placeholder="trabajoInfo(item).ejemplo"
              rows="2"
              class="input text-sm resize-none"
            />
            <p v-if="!(item.specs_notas ?? '').trim()" class="text-xs text-orange-600 italic">
              Escríbelo para que producción sepa qué hacerle
            </p>
          </div>

          <!-- ── Cambio de tela a un mueble de stock ── -->
          <template v-if="esCambioTela(item)">
            <div class="bg-orange-50 border border-orange-200 rounded-xl p-3 space-y-2">
              <div>
                <p class="text-xs font-semibold text-orange-800">Tela nueva <span class="text-red-500">*</span></p>
                <p class="text-xs text-gray-500 mt-0.5">
                  Tela actual:
                  <span class="font-medium text-gray-700">{{ item.variante_label || 'sin especificar' }}</span>
                  <span v-if="!item.variante_label"> — elígela arriba en "Elegir tela / medida" para que la fábrica sepa cuál sofá recoger.</span>
                </p>
              </div>

              <TelaPicker
                :seleccion="getTelaSelection(item, 'tela')"
                :actual="item.variante_label || ''"
                etiqueta="Tela"
                :producto-id="item.producto_id"
                :config-id="item._config_id"
                :cantidad="item.cantidad"
              />

              <p v-if="!telaResumidaCampo(item, 'tela')" class="text-xs text-orange-600 italic">
                Selecciona la tela para que producción sepa cuál ponerle
              </p>

              <textarea
                v-model="item.specs_notas"
                placeholder="Notas para el taller (opcional): qué partes se cambian, detalles…"
                rows="2"
                class="input text-sm resize-none"
              />
            </div>
          </template>

          <!-- ── Personalización de producto del CATÁLOGO: solo tela + tamaño ── -->
          <template v-if="item.es_personalizado && item.producto_id && !item._fabricar_pedido">
            <div class="bg-purple-50 border border-purple-200 rounded-xl p-3 space-y-3">
              <div>
                <p class="text-xs font-semibold text-purple-700">¿Qué deseas cambiar?</p>
                <p v-if="item.variante_label" class="text-xs text-gray-400 mt-0.5">
                  Variante actual: <span class="font-medium text-gray-600">{{ item.variante_label }}</span>
                </p>
              </div>

              <!-- Tela — mismo selector en toda la app -->
              <div class="space-y-1">
                <label class="text-xs text-gray-500">Nueva tela <span class="text-gray-300">— opcional</span></label>
                <TelaPicker
                  :seleccion="getTelaSelection(item, 'tela')"
                  :actual="item.variante_label || ''"
                  etiqueta="Tela"
                  :producto-id="item.producto_id"
                  :config-id="item._config_id"
                  :cantidad="item.cantidad"
                />
              </div>

              <!-- Tamaño -->
              <div>
                <label class="text-xs text-gray-500">Nuevo tamaño <span class="text-gray-300">— opcional</span></label>
                <div class="grid grid-cols-3 gap-2 mt-0.5">
                  <div>
                    <label class="text-xs text-gray-400">Largo (cm)</label>
                    <input v-numero="'decimal'" v-model.number="item.specs.largo_cm" type="number" min="1" placeholder="ej: 220" class="input text-sm" />
                  </div>
                  <div>
                    <label class="text-xs text-gray-400">Ancho (cm)</label>
                    <input v-numero="'decimal'" v-model.number="item.specs.ancho_cm" type="number" min="1" placeholder="ej: 95" class="input text-sm" />
                  </div>
                  <div>
                    <label class="text-xs text-gray-400">Alto (cm)</label>
                    <input v-numero="'decimal'" v-model.number="item.specs.alto_cm" type="number" min="1" placeholder="ej: 88" class="input text-sm" />
                  </div>
                </div>
              </div>

              <!-- Notas -->
              <textarea
                v-model="item.specs_notas"
                placeholder="Notas adicionales (opcional)"
                rows="2"
                class="input text-sm resize-none"
              />
            </div>
          </template>

          <!-- ── Personalización de producto NUEVO (sin catálogo): form completo ──
               El mueble único queda fuera: sus especificaciones son las que
               tenga el mueble que ya está en el local, no algo que se le pida
               al taller. -->
          <template v-else-if="item.es_personalizado && !item.producto_id && !item._es_restauracion && !item._producto_unico">
            <div class="space-y-2">
              <p class="text-xs font-semibold text-purple-700">
                Especificaciones — {{ getTemplate(item).titulo }}
              </p>
              <div class="grid grid-cols-2 gap-x-2 gap-y-3">
                <template v-for="campo in getTemplate(item).campos" :key="campo.key">
                  <div :class="campo.type === 'text' || campo.type === 'select' || campo.useVariantes ? 'col-span-2' : ''">
                    <label class="block text-xs font-semibold text-gray-600 mb-1">{{ campo.label }}</label>
                    <!-- Tela: mismo selector en toda la app -->
                    <TelaPicker
                      v-if="campo.useVariantes"
                      :seleccion="getTelaSelection(item, campo.key)"
                      :etiqueta="campo.label"
                      :producto-id="campo.key === 'tela' ? item.producto_id : null"
                      :config-id="item._config_id"
                      :cantidad="item.cantidad"
                    />
                    <!-- Las opciones de Gestión → Ajustes → Listas de fabricación, o
                         "Otro…" y escribir la que sea (usuario, 2026-12-12). -->
                    <CampoOpciones
                      v-else-if="campo.type === 'select'"
                      :model-value="item.specs[campo.key] ?? ''"
                      :options="campo.options ?? []"
                      :etiqueta="campo.label"
                      @update:model-value="v => item.specs[campo.key] = v"
                    />
                    <!-- Text / Number (la unidad va dentro de la casilla) -->
                    <div v-else class="relative">
                      <input
                        v-numero="modoEspecificacion(campo)"
                        v-model="item.specs[campo.key]"
                        :type="campo.type"
                        :placeholder="campo.placeholder"
                        :min="campo.type === 'number' ? 1 : undefined"
                        :class="['input text-sm', campo.unit ? 'pr-10' : '']"
                      />
                      <span v-if="campo.unit" class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-gray-400">{{ campo.unit }}</span>
                    </div>
                  </div>
                </template>
              </div>
              <textarea v-model="item.specs_notas" placeholder="Notas adicionales (opcional)" rows="2" class="input text-sm resize-none" />
            </div>
          </template>

          <!-- Boceto (venta) / Fotos (restauración). El que se retapiza también
               las lleva: una foto del sofá tal cual está le ahorra al taller
               adivinar cuál es. -->
          <template v-if="item.es_personalizado || item._retapizar">

            <!-- Modo venta: boceto + fotos adicionales -->
            <div v-if="!item._es_restauracion" class="space-y-1.5">
              <p class="text-xs font-medium text-purple-700">
                <!-- Del mueble único no hay foto en ninguna parte, porque no
                     está en el catálogo: la de aquí es la que le dice a quien
                     despacha cuál es, y la que queda en el acta. -->
                {{ item._producto_unico ? 'Fotos del mueble' : 'Boceto / Fotos' }}
                <span class="text-gray-400 font-normal">(opcional)</span>
              </p>

              <!-- Grid de fotos cuando hay al menos una -->
              <div v-if="item.boceto_previews.length" class="grid grid-cols-3 gap-1.5">
                <div
                  v-for="(preview, fi) in item.boceto_previews"
                  :key="fi"
                  class="relative aspect-square"
                >
                  <img
                    :src="preview"
                    class="w-full h-full rounded-lg border-2 border-purple-200 object-cover bg-white"
                  />
                  <span v-if="esVideo(item.boceto_urls[fi])" class="absolute inset-0 flex items-center justify-center pointer-events-none">
                    <PlayIcon class="w-7 h-7 text-white drop-shadow" />
                  </span>
                  <button
                    type="button"
                    @click="onQuitarFotoItem(item, fi)"
                    class="absolute top-1 right-1 bg-white rounded-full p-0.5 shadow text-red-400 hover:text-red-600"
                  ><XMarkIcon class="w-3.5 h-3.5" /></button>
                </div>
              </div>

              <!-- Canvas de boceto cuando no hay foto en el slot 0. No para el
                   mueble único: no hay nada que dibujarle a alguien, existe. -->
              <BocetoCanvas
                v-if="!item.boceto_previews[0] && !item._producto_unico"
                :modelValue="item.boceto_blobs[0] ?? null"
                @update:modelValue="onBocetoUpdate(item, $event)"
              />

              <!-- Agregar fotos o un video corto (máx. 30 s, se recorta antes) -->
              <div class="flex gap-1.5">
                <label class="flex-1 flex items-center justify-center gap-1.5 border border-dashed border-purple-200 rounded-lg py-2 text-xs text-purple-500 cursor-pointer hover:border-purple-400 hover:text-purple-700 transition-colors">
                  <PhotoIcon class="w-4 h-4" />
                  {{ item.boceto_previews.length ? 'Agregar otra foto' : 'Subir foto' }}
                  <input type="file" accept="image/*" multiple class="hidden" @change="onAgregarFotosItem(item, $event)" />
                </label>
                <AgregarVideo
                  v-if="item.boceto_previews.length < 10"
                  carpeta="bocetos"
                  class="flex items-center justify-center gap-1.5 border border-dashed border-purple-200 rounded-lg py-2 px-3 text-xs text-purple-500 cursor-pointer hover:border-purple-400 hover:text-purple-700 transition-colors"
                  @subido="onVideoItem(item, $event)"
                />
              </div>
            </div>

            <!-- Modo restauración: trabajo, notas y fotos -->
            <div v-else class="space-y-1.5">
              <!-- Antes esto era texto fijo: si el trabajo quedaba mal escrito
                   había que borrar el ítem y volver a armarlo. Es justo lo que
                   más se corrige, porque se escribe con el cliente delante. -->
              <div class="space-y-1.5">
                <label class="text-xs font-medium text-indigo-700">Trabajo a realizar</label>
                <textarea
                  v-model="item.specs.descripcion_trabajo"
                  rows="2"
                  placeholder="Qué hay que hacerle al mueble"
                  class="input text-sm resize-none bg-indigo-50 border-indigo-200"
                />
                <textarea
                  v-model="item.specs_notas"
                  rows="2"
                  placeholder="Notas adicionales (opcional)"
                  class="input text-sm resize-none"
                />
              </div>
              <p class="text-xs font-medium text-gray-600">
                Fotos del mueble <span class="font-normal text-gray-400">(opcional)</span>
              </p>

              <!-- Grid con fotos + botón agregar inline -->
              <div v-if="item.boceto_previews.length" class="grid grid-cols-3 gap-1.5">
                <div
                  v-for="(preview, fi) in item.boceto_previews"
                  :key="fi"
                  class="relative aspect-square"
                >
                  <img :src="preview" class="w-full h-full rounded-xl object-cover border border-gray-200" />
                  <span v-if="esVideo(item.boceto_urls[fi])" class="absolute inset-0 flex items-center justify-center pointer-events-none">
                    <PlayIcon class="w-7 h-7 text-white drop-shadow" />
                  </span>
                  <button
                    type="button"
                    @click="onQuitarFotoItem(item, fi)"
                    class="absolute top-1 right-1 bg-white rounded-full p-0.5 shadow text-red-400"
                  ><XMarkIcon class="w-3.5 h-3.5" /></button>
                </div>
                <label class="flex flex-col items-center justify-center aspect-square border-2 border-dashed border-gray-200 rounded-xl text-gray-400 cursor-pointer hover:border-indigo-300 hover:text-indigo-500 transition-colors">
                  <PhotoIcon class="w-5 h-5" />
                  <span class="text-xs mt-0.5">Agregar</span>
                  <input type="file" accept="image/*" multiple class="hidden" @change="onAgregarFotosItem(item, $event)" />
                </label>
                <AgregarVideo
                  v-if="item.boceto_previews.length < 10"
                  carpeta="bocetos"
                  class="flex flex-col items-center justify-center aspect-square border-2 border-dashed border-gray-200 rounded-xl text-gray-400 cursor-pointer hover:border-indigo-300 hover:text-indigo-500 transition-colors text-xs"
                  @subido="onVideoItem(item, $event)"
                />
              </div>

              <!-- Estado vacío -->
              <label
                v-else
                class="flex items-center justify-center gap-2 border-2 border-dashed border-gray-200 rounded-xl py-5 text-sm text-gray-400 cursor-pointer hover:border-indigo-300 hover:text-indigo-500 transition-colors"
              >
                <PhotoIcon class="w-5 h-5" />
                Seleccionar fotos
                <input type="file" accept="image/*" multiple class="hidden" @change="onAgregarFotosItem(item, $event)" />
              </label>
              <AgregarVideo
                v-if="!item.boceto_previews.length"
                carpeta="bocetos"
                class="flex items-center justify-center gap-1.5 border border-dashed border-gray-200 rounded-xl py-2 text-xs text-gray-400 cursor-pointer hover:border-indigo-300 hover:text-indigo-500 transition-colors"
                @subido="onVideoItem(item, $event)"
              >
                o un video corto (máx. 30 s)
              </AgregarVideo>
            </div>

          </template>

          <!-- Declaración de diseños especiales: lo que el cliente aprueba y
               firma de este mueble (Gestión → Ajustes dice en cuáles). -->
          <FichaEspecialEditor
            v-if="pideDeclaracion(item)"
            v-model="item.ficha_especial"
            :specs="specsParaGuardar(item) ?? null"
            :nombre="item.nombre"
            :bocetos="item.boceto_previews.length"
            :firmada="anexo?.estado === 'firmado' && !!anexo?.declaracion"
          />

          <!-- Cotizador de precio con IA. El mueble único no lo lleva: no se
               estima lo que cuesta fabricar algo que ya está fabricado. -->
          <div v-if="item.es_personalizado && !item._producto_unico">
            <button
              type="button"
              @click="item._mostrarCalculadora = !item._mostrarCalculadora"
              :class="['flex items-center gap-1.5 text-xs font-medium transition-colors',
                item._es_restauracion
                  ? 'text-indigo-600 hover:text-indigo-800'
                  : 'text-purple-600 hover:text-purple-800']"
            >
              <SparklesIcon class="w-3.5 h-3.5" />
              {{ item._mostrarCalculadora ? 'Ocultar cotizador' : 'Calcular precio con IA' }}
            </button>

            <div v-if="item._mostrarCalculadora"
              :class="['mt-2 rounded-xl p-3 space-y-3 border',
                item._es_restauracion
                  ? 'bg-indigo-50 border-indigo-200'
                  : 'bg-purple-50 border-purple-200']"
            >
              <p class="text-xs text-gray-500">
                {{ item._es_restauracion
                  ? 'La IA estima el precio de la restauración con el trabajo, la foto y las tarifas configuradas.'
                  : 'El cotizador usa las especificaciones y medidas que ingresaste arriba.' }}
              </p>

              <!-- Precio de referencia — para productos únicos o complejos -->
              <div v-if="!item._es_restauracion">
                <label class="block text-xs font-medium text-gray-500 mb-1">
                  Precio de referencia <span class="font-normal text-gray-400">(opcional — si sabes cuánto costó uno similar)</span>
                </label>
                <InputPesos
                  v-model="item._precioReferencia"
                  placeholder="ej: 11000000"
                  class="w-full rounded-lg border border-purple-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-purple-400"
              />
              </div>

              <button
                type="button"
                @click="calcularPrecioIA(item)"
                :disabled="item._calculandoPrecio"
                class="w-full btn-primary text-xs py-2 disabled:opacity-50 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="item._calculandoPrecio" class="w-3.5 h-3.5" />
                <SparklesIcon  v-else class="w-3.5 h-3.5" />
                {{ item._calculandoPrecio ? 'Calculando...' : 'Calcular precio' }}
              </button>

              <!-- Error del cotizador -->
              <div v-if="item._precioCalc?.ok === false" class="bg-red-50 border border-red-200 rounded-lg px-3 py-2 text-xs text-red-700">
                {{ item._precioCalc.error || 'No se pudo calcular. Agrega más detalles del trabajo.' }}
              </div>

              <!-- Resultado -->
              <div v-else-if="item._precioCalc && (item._precioCalc.precio_fabricacion || !veElCosto(item._precioCalc))" class="bg-white rounded-lg border border-purple-100 p-3 space-y-2">
                <!-- El estimado no es plausible frente al catálogo: no se presenta como precio en firme -->
                <div v-if="item._precioCalc.requiere_revision" class="bg-red-50 border border-red-300 rounded-lg p-2.5 space-y-1">
                  <p class="text-xs font-semibold text-red-800">Estimado poco confiable — requiere revisión de un ebanista</p>
                  <p v-for="m in (item._precioCalc.revision_motivos ?? [])" :key="m" class="text-xs text-red-700">{{ m }}</p>
                  <p class="text-xs text-red-600 italic">Envía una consulta de costo antes de confirmar este precio con el cliente.</p>
                </div>

                <!-- Solo retapizado o solo ajuste sobre un producto del catálogo
                     (`costo_es_del_cambio`): el costo es solo el del cambio. "Usar
                     fabricación" pondría ese costo como precio de todo el mueble, por eso
                     no se ofrece. Con precio de catálogo, el sugerido es catálogo + cambio.
                     El costo y el desglose solo llegan a quien ve costos. -->
                <div v-if="veElCosto(item._precioCalc)" class="flex justify-between items-center text-sm">
                  <span class="text-gray-500">
                    {{ item._precioCalc.costo_es_del_cambio ? 'Costo del cambio' : 'Costo fabricación' }}{{ item._es_restauracion && item._precioCalc.cantidad > 1 ? ' (c/u)' : '' }}
                  </span>
                  <span class="font-semibold text-gray-800">${{ (item._precioCalc.precio_fabricacion ?? 0).toLocaleString('es-CO') }}</span>
                </div>
                <div v-if="item._precioCalc.precio_sugerido_venta" class="flex justify-between items-center text-sm">
                  <span class="text-gray-500">
                    {{ item._precioCalc.regla_venta === 'catalogo_mas_costo' ? 'Precio catálogo + cambio' : 'Precio venta sugerido' }}{{ item._es_restauracion && item._precioCalc.cantidad > 1 ? ' (c/u)' : '' }}
                  </span>
                  <span class="font-bold text-green-700">${{ (item._precioCalc.precio_sugerido_venta ?? 0).toLocaleString('es-CO') }}</span>
                </div>

                <details v-if="veElCosto(item._precioCalc)" class="text-xs text-gray-500">
                  <summary class="cursor-pointer hover:text-gray-700 select-none">Ver desglose</summary>
                  <div class="mt-2 space-y-2">
                    <div v-if="item._precioCalc.desglose_materiales?.length">
                      <p class="font-medium text-gray-600 mb-1">Materiales</p>
                      <div v-for="m in item._precioCalc.desglose_materiales" :key="m.descripcion" class="flex justify-between">
                        <span>{{ m.descripcion }}</span>
                        <span>${{ (m.subtotal ?? 0).toLocaleString('es-CO') }}</span>
                      </div>
                    </div>
                    <div v-if="item._precioCalc.desglose_mano_obra?.length">
                      <p class="font-medium text-gray-600 mb-1">Mano de obra</p>
                      <div v-for="m in item._precioCalc.desglose_mano_obra" :key="m.descripcion" class="flex justify-between">
                        <span>{{ m.descripcion }}</span>
                        <span>${{ (m.subtotal ?? 0).toLocaleString('es-CO') }}</span>
                      </div>
                    </div>
                  </div>
                </details>

                <!-- Notas normales -->
                <p v-if="item._precioCalc.notas && !item._precioCalc.notas.includes('⚠︎')" class="text-xs text-amber-600 italic">
                  {{ item._precioCalc.notas }}
                </p>
                <!-- Notas con consultas pendientes: más prominente -->
                <div v-if="item._precioCalc.notas && item._precioCalc.notas.includes('⚠︎')" class="bg-amber-50 border border-amber-300 rounded-lg p-2.5 space-y-1">
                  <p class="text-xs font-semibold text-amber-800">Consultar antes de confirmar precio:</p>
                  <template v-for="linea in item._precioCalc.notas.split('\n').filter(l => l.trim())" :key="linea">
                    <p v-if="linea.includes('⚠︎')" class="text-xs text-amber-700">{{ linea }}</p>
                    <p v-else class="text-xs text-amber-600 italic">{{ linea }}</p>
                  </template>
                </div>

                <div v-if="item._precioCalc.precio_sugerido_venta" :class="['grid gap-2 pt-1', ofreceElCosto(item._precioCalc) ? 'grid-cols-2' : 'grid-cols-1']">
                  <button v-if="ofreceElCosto(item._precioCalc)" type="button" @click="aplicarPrecio(item, item._precioCalc.precio_fabricacion)" class="btn-secondary text-xs py-1.5">
                    {{ item._es_restauracion ? 'Usar costo' : 'Usar fabricación' }}
                  </button>
                  <button type="button" @click="aplicarPrecio(item, item._precioCalc.precio_sugerido_venta)" class="btn-primary text-xs py-1.5">
                    Usar sugerido
                  </button>
                </div>
              </div>
            </div>
          </div>

          <p class="text-xs text-right text-gray-500">
            <!-- Con la promoción y el descuento: lo que suma al total. -->
            Subtotal: <strong class="text-gray-800">
              ${{ pesos(item.cantidad * precioEfectivo(item)) }}
            </strong>
          </p>
        </div>

        <!-- Descuento al total de la orden -->
        <div class="space-y-2">
          <!-- Lo rebajado producto por producto, sumado: antes había que sacar
               la cuenta a mano mirando cada producto. -->
          <template v-if="descuentoEnProductos > 0 || rebajaPromociones > 0">
            <div class="flex justify-between items-center text-sm">
              <span class="text-gray-500">Precio de lista</span>
              <span class="text-gray-500">${{ pesos(precioListaItems) }}</span>
            </div>
            <div v-if="rebajaPromociones > 0" class="flex justify-between items-center text-sm">
              <span class="text-rose-600">Promociones</span>
              <span class="text-rose-600">
                − ${{ pesos(rebajaPromociones) }}
                <span class="text-xs">({{ formatPct(pctDeMonto(rebajaPromociones, precioListaItems)) }}%)</span>
              </span>
            </div>
            <div v-if="descuentoEnProductos > 0" class="flex justify-between items-center text-sm">
              <span class="text-green-700">Descuentos por producto</span>
              <span class="text-green-700">
                − ${{ pesos(descuentoEnProductos) }}
                <span class="text-xs">({{ formatPct(pctDeMonto(descuentoEnProductos, precioListaItems)) }}%)</span>
              </span>
            </div>
          </template>
          <div class="flex justify-between items-center text-sm">
            <span class="text-gray-500">Subtotal</span>
            <span class="font-medium text-gray-700">${{ subtotalItems.toLocaleString('es-CO') }}</span>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <span class="text-sm text-gray-500 flex-shrink-0">Descuento al total</span>
            <div class="flex items-center gap-1 ml-auto">
              <!-- Unidad: en pesos es como se negocia, el % queda de alternativa -->
              <button
                v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
                :key="m.v" type="button"
                @click="descuentoModo = m.v; descuentoInput = 0"
                :class="['w-8 h-8 rounded-lg text-sm font-bold border transition-colors',
                  descuentoModo === m.v
                    ? 'bg-blue-600 text-white border-blue-600'
                    : 'bg-white text-gray-500 border-gray-300 hover:border-blue-400']"
              >{{ m.t }}</button>

              <template v-if="descuentoModo === 'pct'">
                <button
                  v-for="p in [5, 10]" :key="'p' + p" type="button"
                  @click="descuentoInput = p"
                  class="px-2 py-1 rounded-lg text-xs font-semibold border transition-colors"
                  :class="descuentoInput === p ? 'bg-blue-600 text-white border-blue-600' : 'border-gray-300 text-gray-600 hover:border-blue-400'"
                >{{ p }}%</button>
              </template>

              <InputPesos
                v-if="descuentoModo !== 'pct'"
                v-model="descuentoInput"
                placeholder="0"
                :class="['input text-sm text-right', descuentoModo === 'pct' ? 'w-16' : 'w-28']"
              />
              <input
                v-numero="'decimal'"
                v-else
                v-model.number="descuentoInput"
                type="number" min="0"
                :max="descuentoModo === 'pct' ? 100 : null"
                :step="descuentoModo === 'pct' ? 0.1 : 1000"
                placeholder="0"
                :class="['input text-sm text-right', descuentoModo === 'pct' ? 'w-16' : 'w-28']"
              />
              <span class="text-xs text-gray-400">{{ descuentoModo === 'pct' ? '%' : '$' }}</span>
            </div>
          </div>
          <p v-if="descuentoTotal > 0" class="text-xs text-green-700 text-right">
            − ${{ Number(descuentoTotal).toLocaleString('es-CO') }}
            <span class="text-green-600">({{ formatPct(descuentoPct) }}% del subtotal)</span>
          </p>

          <!-- Descuento condicionado al medio de pago -->
          <div class="border-t border-gray-100 pt-2 mt-1 space-y-1.5">
            <div class="flex items-center gap-2 flex-wrap">
              <span class="text-sm text-gray-500 flex-shrink-0">Descuento por efectivo/transferencia</span>
              <div class="flex items-center gap-1 ml-auto">
                <button
                  v-for="m in [{ v: 'monto', t: '$' }, { v: 'pct', t: '%' }]"
                  :key="'cm' + m.v" type="button"
                  @click="descuentoCondModo = m.v; descuentoCondInput = 0"
                  :class="['w-8 h-8 rounded-lg text-sm font-bold border transition-colors',
                    descuentoCondModo === m.v
                      ? 'bg-amber-600 text-white border-amber-600'
                      : 'bg-white text-gray-500 border-gray-300 hover:border-amber-400']"
                >{{ m.t }}</button>

                <template v-if="descuentoCondModo === 'pct'">
                  <button
                    v-for="p in [5, 10]" :key="'c' + p" type="button"
                    @click="descuentoCondInput = p"
                    class="px-2 py-1 rounded-lg text-xs font-semibold border transition-colors"
                    :class="descuentoCondInput === p ? 'bg-amber-600 text-white border-amber-600' : 'border-gray-300 text-gray-600 hover:border-amber-400'"
                  >{{ p }}%</button>
                </template>

                <InputPesos
                v-if="descuentoCondModo !== 'pct'"
                v-model="descuentoCondInput"
                placeholder="0"
                :class="['input text-sm text-right', descuentoCondModo === 'pct' ? 'w-16' : 'w-28']"
              />
              <input
                v-numero="'decimal'"
                v-else
                  v-model.number="descuentoCondInput"
                  type="number" min="0"
                  :max="descuentoCondModo === 'pct' ? 100 : null"
                  :step="descuentoCondModo === 'pct' ? 0.1 : 1000"
                  placeholder="0"
                  :class="['input text-sm text-right', descuentoCondModo === 'pct' ? 'w-16' : 'w-28']"
                />
                <span class="text-xs text-gray-400">{{ descuentoCondModo === 'pct' ? '%' : '$' }}</span>
              </div>
            </div>
            <p v-if="descuentoCondicionado > 0" class="text-xs text-amber-700 text-right">
              − ${{ Number(descuentoCondicionado).toLocaleString('es-CO') }}
              <span class="text-amber-600">({{ formatPct(descuentoCondicionadoPct) }}%)</span>
              · se pierde si paga con tarjeta
            </p>

            <!-- Se escribió más de lo que cabe. Antes se recortaba callado y la
                 orden quedaba en $0 sin que nadie se diera cuenta. -->
            <div v-if="descuentoRecortado || totalEnCero"
              class="bg-red-50 border border-red-300 rounded-lg px-3 py-2 flex items-start gap-2">
              <ExclamationTriangleIcon class="w-4 h-4 text-red-600 flex-shrink-0 mt-0.5" />
              <div class="text-xs text-red-700 leading-snug">
                <p v-if="totalEnCero" class="font-semibold">El total queda en $0.</p>
                <p v-else class="font-semibold">El descuento no cabe y se recortó.</p>
                <p v-if="descuentoCondModo === 'pct'">
                  El campo está en <strong>%</strong>. Si querías descontar pesos,
                  cambia a <strong>$</strong> — escribir 90000 en % es 90.000 por ciento.
                </p>
                <p v-else>
                  Máximo ${{ Number(baseCondicionado).toLocaleString('es-CO') }}.
                </p>
              </div>
            </div>
            <p v-if="descuentoCondicionado > 0" class="text-xs text-gray-500">
              Solo aplica si paga <strong>todo</strong> en efectivo o transferencia. Si al entregar
              paga cualquier parte con tarjeta, el sistema avisa y el total vuelve a subir.
            </p>
          </div>
        </div>

        <!-- Flete: un agregado que se cobra entero, después de los descuentos -->
        <div class="bg-white rounded-xl shadow-sm px-4 py-3 space-y-1">
          <div class="flex items-center gap-2">
            <TruckIcon class="w-4 h-4 text-gray-400 flex-shrink-0" />
            <span class="text-sm text-gray-600 flex-shrink-0">Flete (costo de envío)</span>
            <div class="flex items-center gap-1 ml-auto">
              <span class="text-xs text-gray-400">+$</span>
              <InputPesos v-model="costoEnvioInput" placeholder="0" class="input text-sm text-right w-28" />
            </div>
          </div>
          <p class="text-xs text-gray-400">
            Se suma al total y lo paga el cliente. No lleva descuentos ni suma a la meta ni a la bonificación.
          </p>
        </div>

        <!-- Total -->
        <div class="bg-blue-50 rounded-xl px-4 py-3 space-y-1">
          <div class="flex justify-between items-center">
            <span class="font-semibold text-gray-700">Total</span>
            <span class="text-lg font-bold text-blue-700">${{ valorTotal.toLocaleString('es-CO') }}</span>
          </div>
          <!-- Todo lo rebajado junto (promociones, cada producto, al total y
               por efectivo), en pesos y en % del precio de lista. -->
          <div v-if="descuentoGeneral > 0" class="flex justify-between items-center text-sm">
            <span class="text-green-700 font-medium">Descuento total</span>
            <span class="text-green-700 font-semibold">
              − ${{ pesos(descuentoGeneral) }} ({{ formatPct(pctDeMonto(descuentoGeneral, precioListaItems)) }}%)
            </span>
          </div>
        </div>
      </div>

      <div v-else class="text-center py-6 text-gray-400 text-sm">
        Busca productos del catálogo, o agrega un mueble para restaurar.
      </div>

      <!-- Cotización: se guarda aquí mismo, no hay paso de pago -->
      <div v-if="modoCotizacion" class="space-y-2">
        <!-- Preguntar el costo de lo que va sin precio. En una cotización el
             precio que responda el taller entra directo al documento. -->
        <div v-if="hayItemsCotizar" class="bg-violet-50 border border-violet-200 rounded-xl p-4 space-y-3 text-left">
          <div class="flex items-center gap-2">
            <CurrencyDollarIcon class="w-4 h-4 text-violet-600" />
            <p class="text-sm font-semibold text-violet-800">¿A quién le preguntas el costo?</p>
          </div>

          <div class="space-y-1">
            <p class="text-xs text-violet-600">Va sin precio:</p>
            <div class="flex flex-wrap gap-1.5">
              <span
                v-for="item in items.filter(i => i._cotizarPrecio)"
                :key="item.nombre"
                class="inline-flex items-center gap-1 text-xs bg-white text-violet-700 px-2 py-0.5 rounded-full border border-violet-200 font-medium"
              >
                {{ item.nombre }}
              </span>
            </div>
          </div>

          <div class="space-y-1.5">
            <div v-if="cargandoReceptores" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>
            <div v-else class="space-y-2">
              <label
                v-for="r in receptoresCotizar"
                :key="r.id"
                :class="[
                  'flex items-center gap-3 rounded-xl border p-3 cursor-pointer transition-colors bg-white',
                  cotizarReceptorId === r.id ? 'border-violet-500 bg-violet-50' : 'border-gray-200 hover:border-violet-300'
                ]"
              >
                <input type="radio" :value="r.id" v-model="cotizarReceptorId" class="accent-violet-600" />
                <div>
                  <p class="text-sm font-semibold text-gray-800">{{ r.nombre }}</p>
                  <p :class="['text-xs text-gray-400', r.rol_nombre ? '' : 'capitalize']">{{ r.rol_nombre ?? r.rol }}</p>
                </div>
              </label>
              <p v-if="!receptoresCotizar.length" class="text-xs text-gray-400">No hay supervisores ni ebanistas activos.</p>
            </div>
          </div>

          <div class="space-y-1">
            <label class="block text-xs font-semibold text-gray-700">Notas para el cotizador (opcional)</label>
            <textarea
              v-model="cotizarNotas"
              rows="2"
              placeholder="Materiales específicos, urgencia, referencias..."
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-xs focus:outline-none focus:ring-2 focus:ring-violet-400 resize-none"
            />
          </div>

          <p class="text-xs text-violet-700">
            Cuando responda, ese precio queda en la cotización y en el PDF. Se puede ajustar después.
          </p>
        </div>

        <button
          @click="submitCotizacion"
          :disabled="items.length === 0 || submitting || (hayItemsCotizar && !cotizarReceptorId)"
          class="w-full py-3 bg-violet-600 hover:bg-violet-700 text-white rounded-xl font-semibold disabled:opacity-50 transition-colors"
        >{{ submitting ? 'Guardando...' : (hayItemsCotizar ? 'Guardar y preguntar el costo' : 'Guardar cotización') }}</button>
        <p v-if="hayItemsCotizar && !cotizarReceptorId" class="text-xs text-center text-violet-600">
          Elige a quién le preguntas el costo.
        </p>
        <p v-else class="text-xs text-center text-gray-500">
          Después podrás descargar el PDF y enviárselo al cliente.
        </p>
      </div>

      <div v-else class="flex gap-2">
        <button
          @click="submitBorrador(false)"
          :disabled="items.length === 0 || submitting"
          class="btn-secondary flex-1"
        >{{ submitting && modoGuardarBorrador ? 'Guardando...' : 'Guardar borrador' }}</button>
        <button
          @click="irAPaso3"
          :disabled="items.length === 0"
          class="btn-primary flex-1"
        >Continuar → Pago</button>
      </div>
    </template>

    <!-- ═══════════════════════════════════════════════════════ PASO 3 ══ -->
    <template v-else-if="step === 3">


      <!-- Resumen de orden -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-1">
        <p class="text-xs font-semibold text-gray-500 uppercase mb-2">Resumen</p>
        <div class="flex justify-between text-sm">
          <span class="text-gray-600">Cliente</span>
          <span class="font-medium text-gray-800">{{ clienteSeleccionado?.nombre ?? '—' }}</span>
        </div>
        <div class="flex justify-between text-sm">
          <span class="text-gray-600">Tienda</span>
          <span class="font-medium text-gray-800">{{ tiendas.find(t => t.id == tiendaId)?.nombre }}</span>
        </div>
        <div class="flex justify-between text-sm">
          <span class="text-gray-600">Ítems</span>
          <span class="font-medium text-gray-800">{{ items.length }}</span>
        </div>
        <div class="flex justify-between text-sm font-bold border-t border-gray-100 pt-2 mt-2">
          <span>Total</span>
          <span class="text-blue-700">${{ valorTotal.toLocaleString('es-CO') }}</span>
        </div>
      </div>

      <!-- Orden con descuento especial (FV2) -->
      <div :class="['rounded-xl border p-4 space-y-2', esFv2 ? 'bg-amber-50 border-amber-300' : 'bg-white border-gray-200']">
        <label class="flex items-start gap-2.5 cursor-pointer">
          <input type="checkbox" v-model="esFv2" class="mt-0.5 w-4 h-4 accent-amber-600" />
          <span class="min-w-0">
            <span class="text-sm font-semibold text-gray-800">Orden con descuento especial (FV2)</span>
            <span class="block text-xs text-gray-500 mt-0.5">
              Lleva numeración propia FV2-N en vez de número de orden, pero es una venta normal:
              descuenta inventario, cuenta en las estadísticas y genera bonificación igual.
            </span>
          </span>
        </label>

        <div v-if="esFv2" class="space-y-1.5 pl-6">
          <input
            v-model="motivoSerie"
            placeholder="Motivo o a quién se le hace (opcional)"
            class="input text-sm"
          />
          <p class="text-xs text-amber-700">
            Queda registrado que la creaste tú. El descuento se aplica arriba, en el carrito.
          </p>
          <label v-if="auth.usuario?.puede_fv2_sin_iva"
                 class="flex items-start gap-2.5 cursor-pointer pt-1">
            <input type="checkbox" v-model="fv2SinIva" class="mt-0.5 w-4 h-4 accent-amber-600" />
            <span class="min-w-0">
              <span class="text-sm font-semibold text-gray-800">No se resta el IVA</span>
              <span class="block text-xs text-gray-500 mt-0.5">
                Tu bonificación de esta orden se saca sobre el valor completo, sin dividir por {{ divisor(reglasCom.iva_divisor) }}.
              </span>
            </span>
          </label>
        </div>
      </div>

      <!-- Bloque interesado: enviar cotización primero o completar datos para orden final -->
      <div v-if="clienteRequiereCompletar" class="bg-amber-50 border border-amber-300 rounded-xl p-4 space-y-3">
        <p class="text-sm font-semibold text-amber-800 flex items-center gap-1.5">
          <ExclamationTriangleIcon class="w-4 h-4 flex-shrink-0" />
          {{ clienteSeleccionado.tipo === 'interesado' ? 'Cliente interesado' : 'Datos del cliente incompletos' }} — elige cómo continuar
        </p>

        <!-- Opción A: enviar cotización (borrador) -->
        <div class="bg-white border border-amber-200 rounded-lg p-3 space-y-2">
          <p class="text-xs font-semibold text-gray-700">Opción A — Enviar cotización al cliente</p>
          <p class="text-xs text-gray-500">Guarda el pedido como borrador y comparte el PDF. Cuando el cliente confirme, vuelves y finalizas con los datos que falten.</p>

          <!-- Mini-form si el cliente no tiene email ni teléfono -->
          <template v-if="borradorNecesitaContacto">
            <p class="text-xs font-semibold text-blue-700 mt-1">¿Cómo le enviamos la cotización?</p>
            <p class="text-xs text-gray-500">El cliente no tiene email ni teléfono registrado. Ingresa al menos uno.</p>
            <input v-model="borradorEmailInput" type="email" placeholder="Email del cliente" class="input text-sm" />
            <input v-numero="'tel'" v-model="borradorTelefonoInput" type="tel" placeholder="Teléfono / WhatsApp" class="input text-sm" />
            <div class="flex gap-2 mt-1">
              <button @click="borradorNecesitaContacto = false" class="btn-secondary flex-1 text-xs py-1.5">Cancelar</button>
              <button
                @click="guardarContactoYBorrador"
                :disabled="guardandoContactoBorrador || (!borradorEmailInput.trim() && !borradorTelefonoInput.trim())"
                class="btn-primary flex-1 text-xs py-1.5 disabled:opacity-50"
              >{{ guardandoContactoBorrador ? 'Guardando...' : 'Guardar y enviar' }}</button>
            </div>
          </template>

          <button
            v-else
            @click="iniciarBorradorConEnvio"
            :disabled="submitting"
            class="mt-1 w-full py-2 bg-blue-600 text-white text-xs font-semibold rounded-lg hover:bg-blue-700 disabled:opacity-50 transition-colors flex items-center justify-center gap-1.5"
          >
            <IconoS v-if="submitting && modoGuardarBorrador" class="w-4 h-4" />
            {{ submitting && modoGuardarBorrador ? 'Guardando...' : 'Guardar borrador y enviar PDF' }}
          </button>
        </div>

        <!-- Opción B: completar datos que faltan y crear orden ahora -->
        <div class="bg-white border border-amber-200 rounded-lg p-3 space-y-2">
          <p class="text-xs font-semibold text-gray-700">Opción B — Completar información y crear la orden ahora</p>
          <div v-if="!clienteSeleccionado.nombre">
            <label class="text-xs text-gray-500 mb-1 block">Nombre completo <span class="text-red-500">*</span></label>
            <input v-model="formCompletarCliente.nombre" type="text" placeholder="Nombre y apellido" class="input" />
          </div>
          <div v-if="!clienteSeleccionado.cedula">
            <label class="text-xs text-gray-500 mb-1 block">Cédula / NIT <span class="text-red-500">*</span></label>
            <input v-numero="'documento'" v-model="formCompletarCliente.cedula" type="text" placeholder="Ej: 1012345678" class="input" />
          </div>
          <div v-if="!clienteSeleccionado.telefono">
            <label class="text-xs text-gray-500 mb-1 block">Teléfono <span class="text-red-500">*</span></label>
            <input v-numero="'tel'" v-model="formCompletarCliente.telefono" type="tel" placeholder="Ej: 3001234567" class="input" />
          </div>
          <div>
            <label class="text-xs text-gray-500 mb-1 block">Email <span class="text-gray-400 font-normal">(opcional)</span></label>
            <input v-model="formCompletarCliente.email" type="email" placeholder="correo@ejemplo.com" class="input" />
          </div>
          <div v-if="!clienteSeleccionado.direccion">
            <label class="text-xs text-gray-500 mb-1 block">Dirección <span class="text-red-500">*</span></label>
            <input v-model="formCompletarCliente.direccion" type="text" placeholder="Dirección de entrega" class="input" />
          </div>
          <AvisosCliente :cliente="{ ...clienteSeleccionado, ...formCompletarCliente }" @aplicar="arreglarCompletarCliente" />
          <p v-if="errCompletarCliente" class="text-xs text-red-600">{{ errCompletarCliente }}</p>
          <button
            @click="completarYConvertirCliente"
            :disabled="guardandoCompletarCliente"
            class="w-full py-2 bg-amber-500 text-white text-xs font-semibold rounded-lg hover:bg-amber-600 disabled:opacity-50 transition-colors flex items-center justify-center gap-1.5"
          >
            <IconoS v-if="guardandoCompletarCliente" class="w-3.5 h-3.5" />
            {{ guardandoCompletarCliente ? 'Guardando...' : 'Guardar y continuar' }}
          </button>
        </div>
      </div>

      <!-- "Se lo lleva ahora": por producto. El interruptor marca todo lo que
           está en la tienda; cada ítem del carrito tiene su propia casilla. -->
      <div v-if="puedeEntregaInmediata" class="rounded-xl border p-3"
        :class="seLlevaAlgo ? 'border-green-300 bg-green-50' : 'border-gray-200 bg-white'">
        <label class="flex items-center gap-2.5 cursor-pointer select-none">
          <div class="cursor-pointer"
            @click="marcarTodoParaLlevar(!entregaInmediata)"
            :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', entregaInmediata ? 'bg-green-600' : 'bg-gray-300']"
          >
            <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', entregaInmediata ? 'translate-x-5' : 'translate-x-0.5']" />
          </div>
          <span class="text-sm font-medium text-gray-700 flex items-center gap-1">
            🛍️ Se lleva ahora todo lo que está en la tienda
            <span class="text-xs text-gray-400 font-normal">({{ itemsQueSePuedenLlevar.length }} de {{ items.length }})</span>
          </span>
        </label>
        <p v-if="seLlevaTodo" class="text-xs text-green-700 mt-1.5 ml-[52px]">
          La orden quedará <strong>entregada</strong> y el inventario se descuenta de una. Si el cliente no paga todo, el saldo queda pendiente y lo cobras luego desde el detalle.
        </p>
        <p v-else-if="seLlevaAlgo" class="text-xs text-green-700 mt-1.5 ml-[52px]">
          Lo marcado sale hoy; el resto sigue su camino (taller o despacho) y la orden mostrará <strong>entrega parcial</strong>. El saldo se cobra en la última entrega.
        </p>
        <p v-else class="text-xs text-gray-400 mt-1.5 ml-[52px]">
          También puedes marcarlo producto por producto en el carrito: "Se lo lleva ahora".
        </p>
      </div>

      <!-- "Lo recoge en la tienda": queda de ir por él después; el camión no lo lleva. -->
      <div v-if="puedeRecogerEnTienda" class="rounded-xl border p-3"
        :class="recogeEnTienda ? 'border-blue-300 bg-blue-50' : 'border-gray-200 bg-white'">
        <label class="flex items-center gap-2.5 cursor-pointer select-none">
          <div class="cursor-pointer"
            @click="recogeEnTienda = !recogeEnTienda"
            :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', recogeEnTienda ? 'bg-blue-600' : 'bg-gray-300']"
          >
            <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', recogeEnTienda ? 'translate-x-5' : 'translate-x-0.5']" />
          </div>
          <span class="text-sm font-medium text-gray-700">🏬 Lo recoge en la tienda más tarde</span>
        </label>
        <p v-if="recogeEnTienda" class="text-xs text-blue-700 mt-1.5 ml-[52px]">
          Queda apartado en la tienda y <strong>no va en el camión</strong>. Cuando el cliente llegue, entrégalo desde el detalle de la orden con "Entregar ahora".
        </p>
        <p v-else class="text-xs text-gray-400 mt-1.5 ml-[52px]">
          Para cuando el cliente va por él en unos días. Si no lo marcas, la orden va a la cola de despacho.
        </p>
      </div>

      <!-- Anticipo — oculto cuando hay ítems con cotización pendiente -->
      <template v-if="!hayItemsCotizar">
        <SaldoAFavorAnticipo :model-value="saldosFavor" @update:model-value="ponerSaldos"
          :cliente-id="clienteSeleccionado?.id ?? null" :tope="valorTotal" />
        <div v-if="saldoUsado > 0" class="bg-gray-50 rounded-xl px-3 py-2.5 text-sm space-y-1">
          <div class="flex justify-between gap-3"><span class="text-gray-600">Saldo a favor</span><span class="font-semibold">${{ pesos(saldoUsado) }}</span></div>
          <div class="flex justify-between gap-3"><span class="text-gray-600">Paga ahora</span><span class="font-semibold">${{ pesos(anticipo_monto) }}</span></div>
          <div class="flex justify-between gap-3 border-t border-gray-200 pt-1 font-bold">
            <span>Anticipo total</span><span class="text-blue-700">${{ pesos(saldoUsado + (Number(anticipo_monto) || 0)) }} ({{ anticipoPctActual }}%)</span>
          </div>
        </div>
        <div v-if="!pagoSplit">
          <label class="label">Anticipo rápido</label>
          <div class="flex gap-2 flex-wrap">
            <button
              @click="anticipo_pct = 0; anticipo_monto = 0"
              :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
                anticipo_monto === 0
                  ? 'bg-gray-700 text-white border-gray-700'
                  : 'bg-white text-gray-700 border-gray-300']"
            >$0</button>
            <button v-for="pct in [30, 50, 70, 100]" :key="pct"
              @click="anticipo_pct = pct; anticipo_monto = minimoAnticipo"
              :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
                (anticipo_monto > 0 || saldoUsado > 0) && anticipoPctActual === pct
                  ? 'bg-blue-600 text-white border-blue-600'
                  : 'bg-white text-gray-700 border-gray-300']"
            >{{ pct }}%</button>
          </div>
        </div>

        <!-- Pusieron el 5 % de efectivo y el anticipo va con tarjeta/Addi/otro:
             el descuento no aplica y el total ya se ve sin él (igual que lo
             guarda el servidor y lo ve el cliente al firmar). -->
        <p v-if="anticipoPierdeDescuento && Number(descuentoCondInput) > 0"
          class="text-xs text-amber-700 border border-amber-300 rounded-lg px-3 py-2">
          Con este medio de pago no aplica el descuento por pagar en efectivo o transferencia:
          el total ya está sin él. Si el cliente paga en efectivo o transferencia, cambia el medio y el descuento vuelve.
        </p>

        <!-- Modo pago simple (un solo método) -->
        <template v-if="!pagoSplit">
          <div>
            <label class="label">{{ saldoUsado > 0 ? 'Cuánto paga ahora' : 'Monto anticipo' }}</label>
            <InputPesos v-model="anticipo_monto" class="input"
              />
            <p v-if="valorTotal > 0 && anticipo_monto > 0" class="mt-1 text-xs text-gray-400">
              = {{ anticipoPctActual }}% del total{{ saldoUsado > 0 ? ', con el saldo a favor' : '' }}
            </p>
            <p v-else-if="soloConSaldo" class="mt-1 text-xs text-gray-500">Hoy no paga nada más: el anticipo sale del saldo a favor.</p>
            <p v-else-if="anticipo_monto === 0" class="mt-1 text-xs text-amber-500">
              Sin anticipo — la orden queda pendiente de pago
            </p>
          </div>
          <div>
            <label class="label">Método de pago</label>
            <div class="flex gap-2 flex-wrap">
              <button v-for="m in metodosOpts" :key="m.value" @click="anticipo_metodo = m.value"
                :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
                  anticipo_metodo === m.value ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300']">
                {{ m.label }}
              </button>
            </div>
          </div>
          <div v-if="anticipo_metodo !== 'efectivo'">
            <label class="label">Referencia / número transacción</label>
            <input v-model="anticipo_referencia" class="input" placeholder="Opcional" />
          </div>
        </template>

        <!-- Toggle pago en dos métodos -->
        <div v-if="anticipo_monto > 0 || pagoSplit" class="flex items-center justify-between pt-1">
          <span class="text-sm text-gray-600">Pago en dos métodos</span>
          <button type="button" @click="togglePagoSplit"
            :class="['relative inline-flex h-6 w-11 items-center rounded-full transition-colors', pagoSplit ? 'bg-blue-600' : 'bg-gray-200']">
            <span :class="['inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform', pagoSplit ? 'translate-x-6' : 'translate-x-1']" />
          </button>
        </div>

        <!-- Modo pago dividido: divide el anticipo entre dos métodos -->
        <template v-if="pagoSplit">
          <!-- Encabezado: total fijo a dividir -->
          <div class="bg-gray-50 rounded-xl px-3 py-2.5 flex items-center justify-between">
            <span class="text-xs text-gray-500">Total anticipo a dividir</span>
            <span class="text-sm font-bold text-gray-800">${{ anticipo_monto.toLocaleString('es-CO') }}</span>
          </div>

          <!-- Primer pago: monto editable -->
          <div class="border border-blue-200 rounded-xl p-3 space-y-2.5 bg-blue-50/40">
            <p class="text-xs font-semibold text-blue-700">Primer pago</p>
            <div>
              <label class="label">Monto</label>
              <InputPesos v-model="anticipo_monto1_input" class="input" placeholder="0"
              />
              <p v-if="anticipo_monto1_input > anticipo_monto" class="text-xs text-red-500 mt-1">No puede superar el total</p>
            </div>
            <div>
              <label class="label">Método</label>
              <div class="flex gap-2 flex-wrap">
                <button v-for="m in metodosOpts" :key="m.value" @click="anticipo_metodo = m.value"
                  :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
                    anticipo_metodo === m.value ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300']">
                  {{ m.label }}
                </button>
              </div>
            </div>
            <div v-if="anticipo_metodo !== 'efectivo'">
              <label class="label">Referencia</label>
              <input v-model="anticipo_referencia" class="input" placeholder="Opcional" />
            </div>
          </div>

          <!-- Segundo pago: monto calculado automáticamente -->
          <div class="border border-gray-200 rounded-xl p-3 space-y-2.5">
            <div class="flex items-center justify-between">
              <p class="text-xs font-semibold text-gray-600">Segundo pago</p>
              <span class="text-sm font-bold text-gray-700">${{ Math.max(0, anticipo_monto - anticipo_monto1_input).toLocaleString('es-CO') }}</span>
            </div>
            <div>
              <label class="label">Método</label>
              <div class="flex gap-2 flex-wrap">
                <button v-for="m in metodosOpts" :key="m.value" @click="anticipo_metodo2 = m.value"
                  :class="['px-3 py-1.5 rounded-lg text-sm font-medium border transition-colors',
                    anticipo_metodo2 === m.value ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300']">
                  {{ m.label }}
                </button>
              </div>
            </div>
            <div v-if="anticipo_metodo2 !== 'efectivo'">
              <label class="label">Referencia</label>
              <input v-model="anticipo_referencia2" class="input" placeholder="Opcional" />
            </div>
          </div>
        </template>
      </template>

      <!-- Aviso anticipo cuando hay cotización pendiente -->
      <div v-else class="bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 flex items-start gap-3">
        <ExclamationTriangleIcon class="w-5 h-5 text-amber-500 flex-shrink-0 mt-0.5" />
        <div class="text-sm text-amber-800 space-y-1">
          <p class="font-semibold">Anticipo pendiente</p>
          <p class="text-xs text-amber-700">
            La orden quedará guardada en <strong>pendiente</strong> hasta que se confirme el precio.
            Podrás registrar el anticipo desde el detalle de la orden cuando el cliente acepte.
          </p>
        </div>
      </div>

      <!-- Media venta para otra tienda (50/50). Antes solo independientes. -->
      <div v-if="tiendasAbonables.length" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-center gap-2">
          <BuildingStorefrontIcon class="w-5 h-5 text-emerald-500" />
          <span class="text-sm font-semibold text-gray-700">Compartir la venta con otra tienda</span>
        </div>
        <p class="text-xs text-gray-500 -mt-1">
          Si otra tienda ayudó o pasó el contacto, la venta se reparte 50/50:
          la mitad cuenta para su meta y su bonificación, y la otra mitad para ti.
        </p>

        <div class="grid grid-cols-2 gap-2">
          <button
            type="button"
            @click="tiendaAbonadaId = null"
            :class="['px-3 py-2 rounded-lg border text-sm font-medium transition-colors',
              !tiendaAbonadaId
                ? 'border-emerald-500 bg-emerald-50 text-emerald-800'
                : 'border-gray-200 bg-white text-gray-600 hover:border-emerald-300']"
          >Sin compartir</button>
          <button
            v-for="t in tiendasAbonables"
            :key="t.id"
            type="button"
            @click="tiendaAbonadaId = t.id"
            :class="['px-3 py-2 rounded-lg border text-sm font-medium transition-colors',
              tiendaAbonadaId === t.id
                ? 'border-emerald-500 bg-emerald-50 text-emerald-800'
                : 'border-gray-200 bg-white text-gray-600 hover:border-emerald-300']"
          >{{ t.nombre }}</button>
        </div>

      </div>

      <!-- Venta compartida -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-center justify-between">
          <div class="flex items-center gap-2">
            <UserGroupIcon class="w-5 h-5 text-indigo-500" />
            <span class="text-sm font-semibold text-gray-700">Venta compartida</span>
          </div>
          <button
            type="button"
            @click="esCompartida = !esCompartida"
            :class="['relative inline-flex h-6 w-11 items-center rounded-full transition-colors',
              esCompartida ? 'bg-indigo-600' : 'bg-gray-200']"
          >
            <span
              :class="['inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform',
                esCompartida ? 'translate-x-6' : 'translate-x-1']"
            />
          </button>
        </div>

        <p v-if="!esCompartida" class="text-xs text-gray-400">
          Activa si otro asesor de diferente tienda participó en esta venta. El valor se divide 50/50 para ambas metas.
        </p>

        <template v-if="esCompartida">
          <p v-if="covendedorAyuda" class="text-xs text-indigo-700 bg-indigo-50 rounded-lg px-3 py-2">
            Tu mitad, <strong>${{ Math.round((valorTotal - costoEnvio) / 2).toLocaleString('es-CO') }}</strong>, suma a tu meta.
            {{ covendedorAyuda.nombre }} no es de una tienda: cobra su bonificación sobre su mitad y esa mitad no suma a ninguna meta.
          </p>
          <p v-else class="text-xs text-indigo-700 bg-indigo-50 rounded-lg px-3 py-2">
            Cada vendedor suma <strong>${{ Math.round((valorTotal - costoEnvio) / 2).toLocaleString('es-CO') }}</strong> a su meta mensual.
          </p>

          <div v-if="cargandoVendedores" class="text-xs text-gray-400 text-center py-2">Cargando asesores...</div>

          <template v-else>
            <label class="label">Co-vendedor <span class="text-red-500">*</span></label>
            <div class="grid gap-2 max-h-48 overflow-y-auto">
              <button
                v-for="v in vendedoresLista"
                :key="v.id"
                type="button"
                @click="covendedorId = v.id"
                :class="['flex items-center justify-between px-3 py-2 rounded-lg border text-sm transition-colors',
                  covendedorId === v.id
                    ? 'border-indigo-500 bg-indigo-50 text-indigo-800 font-semibold'
                    : 'border-gray-200 bg-white text-gray-700 hover:border-indigo-300']"
              >
                <span>{{ v.nombre }}</span>
                <span class="text-xs text-gray-400">{{ v.ayuda_en_ventas ? 'Ayuda en ventas' : v.tienda }}</span>
              </button>
              <p v-if="!vendedoresLista.length" class="text-xs text-gray-400 text-center py-2">No hay otros asesores activos.</p>
            </div>
          </template>
        </template>
      </div>

      <!-- La fecha que se acuerda acá ES la fecha de entrega: entra sola en la
           orden y en el taller. Antes era solo una referencia y alguien tenía
           que ir orden por orden poniendo la de verdad. -->
      <div class="space-y-2">
        <!-- Separado (usuario, 2026-12-11): el cliente paga pero todavía no dice
             para cuándo; él avisa cuándo empezar a fabricar. La orden queda sin
             fecha y no sale atrasada; un supervisor se la pone en el detalle. -->
        <div v-if="!seLlevaTodo" class="rounded-xl border p-3"
          :class="esSeparado ? 'border-violet-300 bg-violet-50' : 'border-gray-200 bg-white'">
          <label class="flex items-center gap-2.5 cursor-pointer select-none">
            <div class="cursor-pointer"
              @click="esSeparado = !esSeparado"
              :class="['w-10 h-5 rounded-full transition-colors relative flex-shrink-0', esSeparado ? 'bg-violet-600' : 'bg-gray-300']"
            >
              <div :class="['absolute top-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform', esSeparado ? 'translate-x-5' : 'translate-x-0.5']" />
            </div>
            <span class="text-sm font-medium text-gray-700">Es un separado: sin fecha de entrega todavía</span>
          </label>
          <p v-if="esSeparado" class="text-xs text-violet-700 mt-1.5 ml-[52px]">
            La orden queda sin fecha y <strong>no sale atrasada</strong>. Cuando el cliente diga para cuándo lo quiere,
            un supervisor le pone la fecha en el detalle de la orden.
          </p>
          <p v-else class="text-xs text-gray-400 mt-1.5 ml-[52px]">
            Para cuando el cliente paga pero todavía no dice cuándo se lo entregan.
          </p>
        </div>

        <div v-if="!esSeparado || seLlevaTodo">
          <label class="label">¿Para qué fecha se la prometiste al cliente?</label>
          <input
            v-model="fechaSugeridaVendedor"
            type="date"
            :min="hoy"
            :class="['input', !fechaSugeridaVendedor ? 'border-amber-300 bg-amber-50' : '']"
          />
          <AvisoDiaCerrado :fecha="fechaSugeridaVendedor" que="La entrega" @usar="f => fechaSugeridaVendedor = f" />
          <FechaSugeridaTaller :muebles="mueblesParaElTaller" :fecha="fechaSugeridaVendedor" @usar="f => fechaSugeridaVendedor = f" @sugerida="s => tallerSugerida = s" />
          <p v-if="fechaSugeridaVendedor" class="text-xs text-gray-500 mt-1">
            Esta queda como la fecha de entrega de la orden. Producción trabaja con ella.
          </p>
          <p v-else class="text-xs text-amber-700 mt-1">
            Sin esto la orden queda sin fecha de entrega y alguien tiene que ponérsela después.
          </p>
        </div>
      </div>

      <!-- Notas -->
      <div>
        <label class="label">Notas (opcional)</label>
        <textarea v-model="notas" rows="2" class="input resize-none" placeholder="Observaciones de la orden..." />
      </div>

      <!-- Dirección de envío -->
      <DireccionColombia
        v-model:departamento="departamentoEnvio"
        v-model:ciudad="ciudadEnvio"
        v-model:direccion="direccionEnvio"
        :sugerencia="clienteSeleccionado?.direccion || ''"
        permite-otro
      />

      <!-- ── Anexo de garantías ──
           En la tienda se firma aquí mismo; a distancia se le manda el
           enlace al cliente y su firma aparece aquí al instante. -->
      <div class="rounded-xl border border-gray-200 bg-white p-4 space-y-3">
        <div class="flex items-center justify-between gap-2">
          <p class="text-sm font-semibold text-gray-800">Firma del cliente y anexo de garantías</p>
          <span v-if="anexo?.estado === 'firmado'" class="text-[11px] font-semibold text-green-700 bg-green-50 border border-green-200 rounded-full px-2 py-0.5">Firmado ✓</span>
          <span v-else-if="anexo?.estado === 'pendiente'" class="text-[11px] font-semibold text-amber-700 bg-amber-50 border border-amber-200 rounded-full px-2 py-0.5">Esperando firma</span>
        </div>

        <!-- Firmado -->
        <template v-if="anexo?.estado === 'firmado'">
          <p class="text-xs text-gray-600">
            Lo firmó <strong>{{ anexo.nombre_firmante }}</strong>
            {{ anexo.modo === 'remoto' ? 'desde su teléfono' : 'en la tienda' }}.
            Su firma queda también como firma de la orden.
          </p>
          <!-- Firmar se puede igual, pero si algo no le quedó claro hay que explicárselo. -->
          <div v-if="anexo.respuestas_no?.length" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 space-y-1">
            <p class="font-semibold">El cliente respondió "No" en el check list:</p>
            <p v-for="q in anexo.respuestas_no" :key="q">• {{ q }}</p>
            <p>Explícaselo antes de cerrar la venta.</p>
          </div>
          <p v-if="anexo.declaracion && !declaracionDesactualizada" class="text-xs text-green-800 bg-green-50 border border-green-200 rounded-lg px-3 py-2">
            Con la declaración de diseños especiales: aprobó
            {{ anexo.productos_declarados?.length ? anexo.productos_declarados.join(', ') : 'los productos especiales' }}.
          </p>
          <!-- La orden que viajó con el enlace: creándose sola, o por crear -->
          <p v-if="esperandoOrdenSola" class="text-xs text-blue-600 border border-blue-200 rounded-lg px-3 py-2 flex items-center gap-2">
            <IconoS class="w-4 h-4" /> Creando la orden… aparece aquí sola en unos segundos.
          </p>
          <div v-else-if="anexo.orden_guardada && !anexo.orden_id" class="text-xs rounded-lg px-3 py-2 space-y-2"
            :class="anexo.orden_auto_estado === 'fallo' ? 'text-red-600 border border-red-200' : 'text-gray-700 bg-gray-50 border border-gray-200'">
            <p v-if="anexo.orden_auto_estado === 'fallo'">
              <strong>No se pudo crear sola:</strong> {{ anexo.orden_auto_error }}
              Corrige lo que dice y créala desde aquí, o con "Crear orden" abajo.
            </p>
            <p v-else>Firmó la orden que le mandaste. Créala cuando quieras: queda guardada con su firma por 30 días.</p>
            <button
              type="button" @click="crearOrdenDelEnlace(anexo)" :disabled="!!creandoDeAnexo || anexoDesactualizado"
              class="w-full rounded-lg py-2 text-xs font-semibold bg-blue-600 text-white disabled:opacity-40"
            >{{ creandoDeAnexo === anexo.id ? 'Creando…' : 'Crear la orden que firmó' }}</button>
          </div>
          <div v-if="anexoDesactualizado" class="text-xs text-red-700 bg-red-50 border border-red-200 rounded-lg px-3 py-2 space-y-2">
            <p v-if="declaracionDesactualizada && anexo.declaracion">Cambiaste la ficha de un producto especial después de que el cliente la aprobó: lo que firmó ya no es lo que se va a fabricar.</p>
            <p v-else-if="declaracionDesactualizada">El cliente firmó sin la declaración de los productos especiales que tiene la orden: tiene que aprobarlos y firmar otra vez.</p>
            <p v-else>Cambiaste la orden después de que el cliente la firmó: lo que firmó ya no es lo que va. Envíasela de nuevo.</p>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
              <button v-if="canal === 'fisica'" type="button" @click="quitarAnexo(); firmarAnexoAqui()" class="font-semibold underline">Firmar de nuevo aquí</button>
              <button type="button" @click="quitarAnexo(); enviarAnexoAlCliente()" class="font-semibold underline">Enviar de nuevo</button>
            </div>
          </div>
          <div class="flex gap-2">
            <button type="button" @click="verPdfAnexo" class="flex-1 text-xs font-semibold border border-gray-300 rounded-lg py-2 hover:bg-gray-50">Anexo (PDF)</button>
            <button v-if="anexo.declaracion" type="button" @click="verPdfDeclaracion" class="flex-1 text-xs font-semibold border border-gray-300 rounded-lg py-2 hover:bg-gray-50">Declaración (PDF)</button>
            <button type="button" @click="quitarAnexo" class="text-xs font-medium text-gray-500 px-3 hover:text-red-600">Quitar</button>
          </div>
        </template>

        <!-- Enviado al cliente, esperando -->
        <template v-else-if="anexo?.estado === 'pendiente'">
          <p class="text-xs text-gray-600 flex items-center gap-2">
            <IconoS class="w-4 h-4" />
            Esperando a que {{ clienteSeleccionado?.nombre?.split(' ')[0] ?? 'el cliente' }} revise y firme. Aparece aquí solo, sin recargar.
          </p>
          <p v-if="anexo.declaracion" class="text-xs text-gray-500">
            Incluye la declaración de diseños especiales: {{ anexo.productos_declarados?.join(', ') }}.
          </p>
          <!-- Qué pasa cuando firme: se puede cambiar mientras espera. -->
          <div v-if="anexo.orden_guardada" class="flex items-center justify-between gap-3 rounded-lg border border-gray-200 px-3 py-2">
            <p class="text-xs text-gray-700">
              {{ anexo.crear_al_firmar ? 'La orden se crea sola apenas firme.' : 'Cuando firme, tú creas la orden (tienes 30 días).' }}
            </p>
            <button
              v-if="puedeCrearSola" type="button" @click="alternarCrearAlFirmar"
              class="text-xs font-semibold text-blue-600 whitespace-nowrap"
            >{{ anexo.crear_al_firmar ? 'Mejor la creo yo' : 'Que se cree sola' }}</button>
          </div>
          <p v-if="anexo.vence_at" class="text-[11px] text-gray-400">
            El enlace sirve hasta el {{ new Date(anexo.vence_at).toLocaleDateString('es-CO', { day: 'numeric', month: 'long' }) }}.
          </p>
          <!-- El cliente revisó y pidió un cambio en vez de firmar -->
          <div v-if="anexo.cambio_pedido" class="text-xs text-amber-900 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 space-y-1">
            <p class="font-semibold">{{ clienteSeleccionado?.nombre?.split(' ')[0] ?? 'El cliente' }} pidió un cambio:</p>
            <p class="whitespace-pre-wrap">"{{ anexo.cambio_pedido }}"</p>
            <p>Corrige la orden y mándale la nueva versión.</p>
            <button type="button" @click="quitarAnexo(); enviarAnexoAlCliente()" class="font-semibold underline">Ya lo corregí: enviar la nueva</button>
          </div>
          <div v-if="anexoDesactualizado" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
            Cambiaste la orden después de enviarla: el cliente está viendo la versión anterior.
            <button type="button" @click="quitarAnexo(); enviarAnexoAlCliente()" class="font-semibold underline">Enviar la nueva</button>
          </div>
          <div class="grid grid-cols-2 gap-2">
            <button type="button" @click="abrirWhatsAppAnexo" class="text-xs font-semibold rounded-lg py-2 bg-green-600 text-white hover:bg-green-700">WhatsApp</button>
            <button type="button" @click="copiarEnlaceAnexo" class="text-xs font-semibold rounded-lg py-2 border border-gray-300 hover:bg-gray-50">Copiar enlace</button>
          </div>
          <div class="flex gap-2">
            <input v-model="emailAnexo" type="email" placeholder="Correo del cliente" class="input text-sm flex-1" />
            <button type="button" @click="enviarCorreoAnexo" :disabled="enviandoAnexoEmail || !emailAnexo.trim()" class="text-xs font-semibold rounded-lg px-3 border border-gray-300 hover:bg-gray-50 disabled:opacity-40">
              {{ enviandoAnexoEmail ? '…' : 'Enviar' }}
            </button>
          </div>
          <div class="flex items-center justify-between">
            <button type="button" @click="refrescarAnexo" class="text-xs text-blue-600 font-medium">Ya firmó, revisar</button>
            <button type="button" @click="quitarAnexo" class="text-xs text-gray-500 hover:text-red-600">Cancelar envío</button>
          </div>
        </template>

        <!-- Vencido -->
        <template v-else-if="anexo?.estado === 'vencido'">
          <p class="text-xs text-gray-600">El enlace venció sin que el cliente firmara.</p>
          <button type="button" @click="quitarAnexo(); enviarAnexoAlCliente()" class="text-xs font-semibold text-blue-600">Enviar uno nuevo</button>
        </template>

        <!-- Sin anexo todavía -->
        <template v-else>
          <p v-if="exigeAnexo && !tieneAnexo" class="text-xs text-amber-600 flex items-center gap-1">
            <ExclamationTriangleIcon class="w-4 h-4 text-amber-500 flex-shrink-0" />
            Obligatorio en la venta: fírmalo aquí o sube la foto del anexo en papel.
          </p>
          <p v-else-if="canal === 'fisica' && tipoOrden === 'restauracion'" class="text-xs text-gray-400">
            En una restauración el anexo es opcional.
          </p>
          <p v-if="itemsDeclaracion.length" class="text-xs text-blue-800 bg-blue-50 border border-blue-200 rounded-lg px-3 py-2">
            Lleva la declaración de diseños especiales: el cliente aprueba
            {{ itemsDeclaracion.length === 1 ? `"${itemsDeclaracion[0].nombre}"` : `los ${itemsDeclaracion.length} productos especiales` }}
            (ficha y bocetos) y firma una sola vez.
            <span v-if="fichaIncompleta" class="block mt-1 text-amber-700 font-medium">
              Antes llena la ficha de "{{ fichaIncompleta.item.nombre }}": falta {{ fichaIncompleta.falta }}.
            </span>
          </p>
          <p class="text-xs text-gray-500">
            El cliente lee el anexo, responde el check list y firma con el dedo; esa firma es también la de la orden.
            {{ canal === 'fisica'
              ? 'Hazlo aquí en la tienda, o mándaselo si se fue: desde su teléfono ve toda la orden antes de firmar.'
              : 'Mándaselo: desde su teléfono ve toda la orden (productos, valor, entrega y sus datos) antes de firmar.' }}
          </p>
          <!-- Antes de mandarlo: ¿la orden se crea sola cuando firme? -->
          <div class="rounded-lg border border-gray-200 px-3 py-2.5 space-y-1.5">
            <p class="text-xs font-semibold text-gray-700">Si se lo mandas, cuando el cliente firme:</p>
            <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
              <button
                type="button" @click="crearAlFirmar = true" :disabled="!puedeCrearSola"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold transition-colors disabled:opacity-40',
                  crearAlFirmar && puedeCrearSola ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500']"
              >Crear la orden sola</button>
              <button
                type="button" @click="crearAlFirmar = false"
                :class="['flex-1 rounded-lg py-1.5 text-xs font-semibold transition-colors',
                  !crearAlFirmar || !puedeCrearSola ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500']"
              >Esperar y crearla yo</button>
            </div>
            <p class="text-[11px] text-gray-500">
              <template v-if="!puedeCrearSola">Con precio por consultar la creas tú (hay que pedir la consulta de costo).</template>
              <template v-else-if="crearAlFirmar">Apenas firme se crea con todo lo que tienes aquí (anticipo, entrega, notas) y te avisa. Si algo no deja crearla, te dice qué.</template>
              <template v-else>La orden queda guardada con su firma: la creas cuando quieras, dentro de 30 días, aunque cierres esta pantalla.</template>
            </p>
          </div>
          <div :class="['grid gap-2', canal === 'fisica' ? 'grid-cols-1 sm:grid-cols-2' : 'grid-cols-1']">
            <button
              v-if="canal === 'fisica'"
              type="button"
              @click="firmarAnexoAqui"
              :disabled="preparandoAnexo || !clienteSeleccionado"
              class="rounded-lg py-2.5 text-sm font-semibold bg-gray-900 text-white hover:bg-gray-800 disabled:opacity-40"
            >{{ preparandoAnexo ? 'Abriendo…' : 'Llenar y firmar aquí' }}</button>
            <button
              type="button"
              @click="enviarAnexoAlCliente"
              :disabled="preparandoAnexo || !clienteSeleccionado"
              :class="['rounded-lg py-2.5 text-sm font-semibold disabled:opacity-40',
                canal === 'fisica' ? 'border border-gray-300 text-gray-700 hover:bg-gray-50' : 'bg-gray-900 text-white hover:bg-gray-800']"
            >{{ preparandoAnexo && canal !== 'fisica' ? 'Preparando…' : 'Enviar al cliente para revisar y firmar' }}</button>
          </div>
        </template>
      </div>

      <!-- Foto del anexo en papel — sigue siendo posible en la tienda -->
      <div v-if="canal === 'fisica' && anexo?.estado !== 'firmado'">
        <label class="label">
          ¿Lo firmó en papel? Foto o PDF del anexo
          <span v-if="!exigeAnexo" class="text-xs font-normal text-gray-400 ml-1">(opcional)</span>
        </label>
        <p class="text-xs text-gray-400 mb-2">Si el cliente firmó el documento impreso, súbele la foto o el PDF escaneado.</p>

        <!-- También la que ya estaba subida en el borrador (sin archivo en el teléfono). -->
        <div v-if="anexoFotoFile || anexoFotoUrl" class="space-y-2">
          <div class="relative">
            <TarjetaPdf
              v-if="anexoFotoUrl ? esUrlDePdf(anexoFotoUrl) : esPdf(anexoFotoFile)"
              :href="anexoFotoUrl || anexoFotoPreview"
              :nombre="anexoFotoFile?.name || 'Anexo firmado'"
              class="pr-12"
            />
            <img
              v-else
              :src="anexoFotoUrl || anexoFotoPreview"
              alt="Vista previa anexo"
              class="w-full rounded-xl border-2 border-gray-200 object-contain bg-gray-50"
              style="max-height: 200px;"
            />
            <button
              @click="anexoFotoFile = null; anexoFotoUrl = ''; anexoFotoPreview = ''"
              class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow-lg"
            >
              <XMarkIcon class="w-4 h-4" />
            </button>
          </div>
          <p v-if="anexoFotoFile" class="text-xs text-gray-400 truncate">{{ anexoFotoFile.name }}</p>
          <p v-if="subiendoAnexo" class="text-xs text-blue-600">Subiendo anexo...</p>
        </div>
        <label v-else class="flex flex-col items-center gap-2 border-2 border-dashed border-gray-300 rounded-xl p-5 cursor-pointer hover:border-blue-400 hover:bg-blue-50 transition-colors">
          <PhotoIcon class="w-7 h-7 text-gray-300" />
          <span class="text-sm text-gray-500">Toca para adjuntar foto o PDF del anexo</span>
          <span class="text-xs text-gray-400">JPG, PNG o PDF — máx 10 MB</span>
          <input
            type="file"
            accept="image/*,application/pdf"
            @change="onAnexoFotoChange"
            class="hidden"
          />
        </label>
      </div>

      <!-- Foto de la declaración de diseños especiales en papel -->
      <div v-if="canal === 'fisica' && itemsDeclaracion.length && !(anexo?.estado === 'firmado' && anexo.declaracion && !declaracionDesactualizada)">
        <label class="label">
          ¿La declaración de diseños especiales la firmó en papel? Foto
          <span v-if="!exigeDeclaracion" class="text-xs font-normal text-gray-400 ml-1">(opcional)</span>
        </label>
        <p class="text-xs text-gray-400 mb-2">Si no la firmó en el sistema con el anexo, súbele la foto del papel firmado.</p>
        <div v-if="declaracionFotoFile || declaracionFotoUrl" class="relative">
          <img
            :src="declaracionFotoUrl || declaracionFotoPreview"
            alt="Declaración en papel"
            class="w-full rounded-xl border-2 border-gray-200 object-contain bg-gray-50"
            style="max-height: 200px;"
          />
          <button
            type="button"
            @click="declaracionFotoFile = null; declaracionFotoUrl = ''; declaracionFotoPreview = ''"
            class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow-lg"
            aria-label="Quitar la foto de la declaración"
          >
            <XMarkIcon class="w-4 h-4" />
          </button>
          <p v-if="subiendoDeclaracion" class="text-xs text-blue-600 mt-1">Subiendo imagen...</p>
        </div>
        <label v-else class="flex flex-col items-center gap-2 border-2 border-dashed border-gray-300 rounded-xl p-5 cursor-pointer hover:border-blue-400 hover:bg-blue-50 transition-colors">
          <PhotoIcon class="w-7 h-7 text-gray-300" />
          <span class="text-sm text-gray-500">Toca para adjuntar foto de la declaración</span>
          <input type="file" accept="image/*" @change="onDeclaracionFotoChange" class="hidden" />
        </label>
      </div>

      <!-- Foto o PDF del comprobante -->
      <div>
        <label class="label">
          {{ pagosDivididos ? 'Fotos de los comprobantes (una por cada pago)' : 'Foto del comprobante' }}
          <span class="text-red-500 ml-0.5">*</span>
        </label>
        <div v-if="facturaFotos.length" class="space-y-2">
          <div :class="facturaFotos.length > 1 ? 'grid grid-cols-2 gap-2' : ''">
            <div v-for="(f, i) in facturaFotos" :key="f.preview" class="relative">
              <TarjetaPdf
                v-if="f.file ? esPdf(f.file) : esUrlDePdf(f.url)"
                :href="f.url || f.preview"
                :nombre="f.file?.name || `Comprobante ${i + 1}`"
                :compacta="facturaFotos.length > 1"
                :class="facturaFotos.length > 1 ? '' : 'pr-12'"
              />
              <img
                v-else
                :src="f.url ? miniatura(f.url) : f.preview"
                :alt="`Comprobante ${i + 1}`"
                :class="['w-full rounded-xl border-2 border-gray-200 bg-gray-50', facturaFotos.length > 1 ? 'h-32 object-cover' : 'object-contain']"
                :style="facturaFotos.length > 1 ? '' : 'max-height: 240px;'"
              />
              <span v-if="esVideo(f.url)" class="absolute inset-0 flex items-center justify-center pointer-events-none">
                <PlayIcon class="w-9 h-9 text-white drop-shadow" />
              </span>
              <p v-if="pagosDivididos?.[i]" class="text-[11px] text-gray-500 mt-1 truncate">
                Pago {{ i + 1 }} · {{ pagosDivididos[i].metodo }} · ${{ pesos(pagosDivididos[i].monto) }}
              </p>
              <button
                @click="removeFacturaFoto(i)"
                class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow-lg"
              >
                <XMarkIcon class="w-4 h-4" />
              </button>
            </div>
          </div>
          <p v-if="subiendoFactura" class="text-xs text-blue-600">Subiendo comprobantes...</p>
          <!-- Falta el del segundo pago: se pide en grande, igual que el primero -->
          <label v-if="pagoSinComprobante" class="flex flex-col items-center gap-1 border-2 border-dashed border-amber-300 rounded-xl p-5 cursor-pointer hover:border-blue-400 hover:bg-blue-50 transition-colors">
            <PhotoIcon class="w-7 h-7 text-amber-300" />
            <span class="text-sm font-medium text-gray-600">Toca para adjuntar el comprobante del pago {{ pagoSinComprobante.n }}</span>
            <span class="text-xs text-gray-400">{{ pagoSinComprobante.metodo }} · ${{ pesos(pagoSinComprobante.monto) }}</span>
            <input type="file" accept="image/*,application/pdf" multiple @change="onFacturaFotoChange" class="hidden" />
          </label>
          <label v-else-if="facturaFotos.length < 10" class="flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg py-2 cursor-pointer text-xs text-gray-500 hover:border-blue-400">
            <PhotoIcon class="w-4 h-4 text-gray-400" /> Agregar otra foto o PDF del comprobante
            <input type="file" accept="image/*,application/pdf" multiple @change="onFacturaFotoChange" class="hidden" />
          </label>
          <AgregarVideo
            v-if="facturaFotos.length < 10"
            carpeta="facturas"
            class="flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg py-2 cursor-pointer text-xs text-gray-500 hover:border-blue-400"
            @subido="onVideoComprobante"
          >o un video corto del comprobante (máx. 30 s)</AgregarVideo>
        </div>
        <label v-else class="flex flex-col items-center gap-2 border-2 border-dashed border-amber-300 rounded-xl p-6 cursor-pointer hover:border-blue-400 hover:bg-blue-50 transition-colors">
          <PhotoIcon class="w-8 h-8 text-amber-300" />
          <template v-if="pagoSinComprobante">
            <span class="text-sm text-gray-500">Toca para adjuntar el comprobante del pago 1</span>
            <span class="text-xs text-gray-400">{{ pagoSinComprobante.metodo }} · ${{ pesos(pagoSinComprobante.monto) }}</span>
          </template>
          <template v-else>
            <span class="text-sm text-gray-500">Toca para adjuntar foto o PDF del comprobante</span>
          </template>
          <span class="text-xs text-gray-400">JPG, PNG o PDF — puedes subir varios</span>
          <input
            type="file"
            accept="image/*,application/pdf"
            multiple
            @change="onFacturaFotoChange"
            class="hidden"
          />
        </label>
        <AgregarVideo
          v-if="!facturaFotos.length"
          carpeta="facturas"
          class="mt-1.5 flex items-center justify-center gap-1.5 border border-dashed border-gray-300 rounded-lg py-2 cursor-pointer text-xs text-gray-500 hover:border-blue-400"
          @subido="onVideoComprobante"
        >o un video corto del comprobante (máx. 30 s)</AgregarVideo>
        <p v-if="soloConSaldo" class="text-xs text-gray-500 mt-1">Con el saldo a favor no hace falta comprobante.</p>
        <p v-else-if="!facturaFotos.length || faltanComprobantes" class="text-xs text-amber-600 flex items-center gap-1 mt-1">
          <ExclamationTriangleIcon class="w-4 h-4 text-amber-500 inline-block" />
          {{ comprobantesRequeridos === 2
            ? `Se requiere el comprobante de los dos pagos para crear la orden (llevas ${facturaFotos.length} de 2)`
            : 'Se requiere foto del comprobante para crear la orden' }}
        </p>
      </div>

      <!-- Cotización de costo — visible solo si hay ítems sin precio -->
      <div v-if="hayItemsCotizar" class="bg-violet-50 border border-violet-200 rounded-xl p-4 space-y-3">
        <div class="flex items-center gap-2">
          <CurrencyDollarIcon class="w-4 h-4 text-violet-600" />
          <p class="text-sm font-semibold text-violet-800">Consulta de costo pendiente</p>
        </div>

        <div class="space-y-1">
          <p class="text-xs text-violet-600">Ítems sin precio que serán cotizados:</p>
          <div class="flex flex-wrap gap-1.5">
            <span
              v-for="item in items.filter(i => i._cotizarPrecio)"
              :key="item.nombre"
              class="inline-flex items-center gap-1 text-xs bg-white text-violet-700 px-2 py-0.5 rounded-full border border-violet-200 font-medium"
            >
              {{ item.nombre }}
            </span>
          </div>
        </div>

        <p v-if="consultaYaPedida" class="text-xs text-violet-700 bg-white border border-violet-200 rounded-lg px-3 py-2">
          Ya se pidió el precio al guardar el borrador. Esa consulta sigue abierta: no hace falta pedirla otra vez.
        </p>
        <div v-else class="space-y-1.5">
          <label class="block text-xs font-semibold text-gray-700">Enviar consulta a <span class="text-red-500">*</span></label>
          <div v-if="cargandoReceptores" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>
          <div v-else class="space-y-2">
            <label
              v-for="r in receptoresCotizar"
              :key="r.id"
              :class="[
                'flex items-center gap-3 rounded-xl border p-3 cursor-pointer transition-colors bg-white',
                cotizarReceptorId === r.id ? 'border-violet-500 bg-violet-50' : 'border-gray-200 hover:border-violet-300'
              ]"
            >
              <input type="radio" :value="r.id" v-model="cotizarReceptorId" class="accent-violet-600" />
              <div>
                <p class="text-sm font-semibold text-gray-800">{{ r.nombre }}</p>
                <p :class="['text-xs text-gray-400', r.rol_nombre ? '' : 'capitalize']">{{ r.rol_nombre ?? r.rol }}</p>
              </div>
            </label>
            <p v-if="!receptoresCotizar.length" class="text-xs text-gray-400">No hay supervisores ni ebanistas activos.</p>
          </div>
        </div>

        <div v-if="!consultaYaPedida" class="space-y-1">
          <label class="block text-xs font-semibold text-gray-700">Notas para el cotizador (opcional)</label>
          <textarea
            v-model="cotizarNotas"
            rows="2"
            placeholder="Materiales específicos, urgencia, referencias..."
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-xs focus:outline-none focus:ring-2 focus:ring-violet-400 resize-none"
          />
        </div>
      </div>

      <!-- Firma del cliente — solo cuando ya se conoce el precio -->
      <div v-if="!hayItemsCotizar">
        <label class="label">
          Firma del cliente
          <span class="text-red-500 ml-0.5">*</span>
        </label>
        <!-- Ya firmó: en el anexo, o al guardar el borrador. No se le pide otra vez. -->
        <div v-if="firmaUrl && !firmaBlob" class="rounded-xl border border-green-200 bg-green-50 p-3 space-y-2">
          <img :src="firmaUrl" alt="Firma del cliente" class="h-20 mx-auto object-contain bg-white papel rounded-lg border border-green-100" />
          <p class="text-xs text-green-800 text-center">
            {{ firmaDesdeAnexo ? 'Es la firma que puso en el anexo de garantías.' : 'Ya había firmado.' }}
          </p>
          <button type="button" @click="firmaUrl = ''" class="w-full text-xs font-medium text-gray-600 hover:text-gray-900">Firmar de nuevo aquí</button>
        </div>
        <FirmaCanvas v-else v-model="firmaBlob" />
        <p v-if="!tieneFirma" class="text-xs text-amber-600 flex items-center gap-1 mt-1">
          <ExclamationTriangleIcon class="w-4 h-4 text-amber-500 inline-block mr-1" />Se requiere la firma del cliente para confirmar la orden
        </p>
      </div>

      <!-- Aviso firma cuando hay cotización pendiente -->
      <div v-else class="bg-gray-50 border border-gray-200 rounded-xl px-4 py-3 flex items-start gap-3">
        <ExclamationTriangleIcon class="w-5 h-5 text-gray-400 flex-shrink-0 mt-0.5" />
        <p class="text-xs text-gray-500">
          La firma se recogerá cuando el cliente confirme el precio definitivo.
        </p>
      </div>

       <!-- No crea de una: primero el resumen para revisar (ver revisarAntesDeCrear). -->
       <button
         @click="revisarAntesDeCrear"
         :disabled="submitting || subiendoFactura || cooldown > 0 || clienteRequiereCompletar || (!hayItemsCotizar && !tieneFirma) || (!facturaFotos.length && !soloConSaldo) || faltanComprobantes || anexoDesactualizado"
         class="btn-primary w-full text-base py-3 flex items-center justify-center gap-2"
       >
         <IconoS v-if="submitting && !modoGuardarBorrador" class="w-5 h-5" />
         {{ subiendoFactura ? 'Subiendo foto...' : (submitting && !modoGuardarBorrador) ? 'Guardando...' : cooldown > 0 ? `Reintentar en ${cooldown}s...` : seLlevaTodo ? 'Registrar venta directa (entregada)' : seLlevaAlgo ? 'Crear orden y entregar lo marcado' : 'Crear orden' }}
       </button>

       <button
         v-if="!clienteRequiereCompletar"
         @click="submitBorrador(false)"
         :disabled="submitting || cooldown > 0"
         class="btn-secondary w-full py-3 flex items-center justify-center gap-2"
       >
         <IconoS v-if="submitting && modoGuardarBorrador" class="w-5 h-5" />
         {{ (submitting && modoGuardarBorrador) ? 'Guardando borrador...' : 'Guardar como borrador' }}
       </button>
    </template>

  </div>

  <!-- Revisar todo antes de crear la orden -->
  <ResumenOrdenModal
    :show="mostrarResumen"
    :resumen="resumenOrden"
    :texto-confirmar="seLlevaTodo ? 'Confirmar venta directa' : seLlevaAlgo ? 'Confirmar y entregar lo marcado' : 'Confirmar y crear'"
    @volver="mostrarResumen = false"
    @confirmar="confirmarYCrear"
  />

  <!-- Anexo de garantías en la tienda: pantalla completa para que el
       cliente lo lea con calma en el teléfono o la tableta. -->
  <Transition name="fade">
    <div v-if="mostrarAnexoAqui && anexoContenido" class="fixed inset-0 z-[75] bg-white overflow-y-auto">
      <div class="max-w-lg mx-auto px-4 pb-10">
        <div class="flex items-center justify-between py-3">
          <div>
            <p class="text-base font-bold text-gray-800">Anexo de garantías</p>
            <p class="text-xs text-gray-500">Para que {{ clienteSeleccionado?.nombre?.split(' ')[0] ?? 'el cliente' }} lo lea y firme</p>
          </div>
          <button type="button" @click="mostrarAnexoAqui = false" class="text-gray-400 text-2xl leading-none" aria-label="Cerrar">&times;</button>
        </div>
        <AnexoFirma
          :contenido="anexoContenido.contenido"
          :declaracion="anexoContenido.declaracion"
          :nombre="anexoContenido.cliente?.nombre ?? clienteSeleccionado?.nombre ?? ''"
          :documento="anexoContenido.cliente?.cedula ?? clienteSeleccionado?.cedula ?? ''"
          :enviando="firmandoAnexo"
          @firmar="guardarAnexoAqui"
        />
      </div>
    </div>
  </Transition>

  <Transition name="fade">
    <!-- Orden sin terminar guardada en el teléfono. No se cierra tocando
         afuera: si se escribe encima sin decidir, lo nuevo pisaría lo que
         había y justo eso es lo que se quiere evitar. -->
    <div v-if="borradorPendiente && !cargandoBorradorServidor" class="fixed inset-0 z-[80] flex items-end sm:items-center justify-center">
      <div class="absolute inset-0 bg-black/50" />
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 flex flex-col gap-4">
        <div>
          <h3 class="text-base font-bold text-gray-800">
            Tienes {{ modoCotizacion ? 'una cotización' : 'una orden' }} sin terminar
          </h3>
          <p class="text-xs text-gray-500 mt-0.5">
            Se guardó {{ borradorPendiente.aparato ? `en ${borradorPendiente.aparato}` : 'en este aparato' }}
            {{ haceCuanto(borradorPendiente.guardadoEn) }}.
          </p>
        </div>
        <div v-if="borradorPendiente.resumen" class="bg-gray-50 border border-gray-200 rounded-xl p-3">
          <p class="text-sm font-semibold text-gray-800 truncate">{{ borradorPendiente.resumen.titulo }}</p>
          <p class="text-xs text-gray-500 mt-0.5">{{ borradorPendiente.resumen.detalle }}</p>
        </div>
        <!-- Borrar es lo único que no tiene vuelta atrás: va discreto, lejos
             del botón principal, y pide confirmar. Un dedo apurado que tocaba
             debajo de "Continuar" se llevaba la orden. -->
        <div v-if="!confirmandoDescarte" class="flex flex-col gap-3">
          <button @click="borradorLocal.continuar()" class="btn-primary w-full py-3 text-sm font-semibold">
            Continuar donde iba
          </button>
          <button @click="confirmandoDescarte = true" class="self-center text-xs text-gray-400 underline py-2 px-3">
            Empezar de cero
          </button>
        </div>
        <div v-else class="flex flex-col gap-2">
          <p class="text-sm text-red-700 bg-red-50 border border-red-200 rounded-lg p-3">
            ¿Seguro? Se borra
            <strong>{{ borradorPendiente.resumen?.titulo ?? (modoCotizacion ? 'la cotización' : 'la orden') }}</strong><template v-if="borradorPendiente.resumen"> ({{ borradorPendiente.resumen.detalle }})</template>
            y no se puede recuperar.
          </p>
          <button @click="confirmandoDescarte = false" class="btn-primary w-full py-3 text-sm font-semibold">
            No, volver
          </button>
          <button
            @click="confirmandoDescarte = false; borradorLocal.descartar()"
            class="w-full py-2 text-sm text-red-600 border border-red-200 rounded-lg hover:bg-red-50"
          >
            Sí, borrarla y empezar de cero
          </button>
        </div>
      </div>
    </div>
  </Transition>

  <!-- Modal picker de variante. Va en su propio Transition: compartía uno con
       el aviso de borrador de arriba, y un Transition admite un solo hijo; en
       desarrollo eso tumbaba la pantalla entera ("expects exactly one child"). -->
  <Transition name="fade">
    <div v-if="mostrarVariantePicker" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center" @click.self="mostrarVariantePicker = false">
      <div class="absolute inset-0 bg-black/50" @click="mostrarVariantePicker = false" />
      <!-- Se topa en la pantalla y rueda la LISTA, no el modal entero: un
           producto con muchas telas crecía hasta salirse, y como en el celular
           el modal se ancla abajo, lo que quedaba fuera era lo de arriba --
           justo donde está "Sin especificar tela". Sin poder alcanzarla, y con
           el botón de agregar bloqueado hasta elegir algo, no había forma de
           vender sin decir la tela. El botón queda siempre a la vista. -->
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 flex flex-col gap-4 max-h-[85vh]">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="text-base font-bold text-gray-800">Seleccionar variante</h3>
            <p class="text-xs text-gray-500 mt-0.5 truncate">{{ productoParaVariante?.nombre }}</p>
          </div>
          <button @click="mostrarVariantePicker = false" class="text-gray-400 text-2xl leading-none">&times;</button>
        </div>

        <div v-if="cargandoVariantes" class="text-center py-6 text-gray-400 text-sm">Cargando variantes...</div>

        <div v-else class="space-y-2 flex-1 min-h-0 overflow-y-auto -mx-1 px-1">
          <!-- Opción sin variante (solo para tapizado, no para tallas) -->
          <button
            v-if="!productoParaVariante?.tiene_tallas"
            @click="varianteSeleccionada = null"
            :class="['w-full text-left px-3 py-2.5 rounded-xl border text-sm transition-colors',
              varianteSeleccionada === null
                ? 'border-blue-500 bg-blue-50 text-blue-700 font-medium'
                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
          >
            Sin especificar tela
            <span class="text-xs text-gray-400 ml-1">(stock base: {{ stockLibre(productoParaVariante) }})</span>
            <span class="block text-[11px] text-gray-400 mt-0.5">
              Solo si de verdad da igual cuál se lleve: la orden saldrá sin decir la tela.
            </span>
          </button>

          <!-- Variantes disponibles -->
          <button
            v-for="v in variantesDisponibles"
            :key="v._config_id ? 'c' + v._config_id + '-v' + v.id : 'var-' + v.id"
            @click="varianteSeleccionada = v"
            :disabled="!productoParaVariante?.tiene_tallas && !v.personalizable && v.stock_libre <= 0"
            :class="['w-full text-left px-3 py-2.5 rounded-xl border text-sm transition-colors',
              (varianteSeleccionada?._config_id ? (varianteSeleccionada._config_id === v._config_id && varianteSeleccionada.id === v.id) : varianteSeleccionada?.id === v.id && !v._config_id)
                ? 'border-blue-500 bg-blue-50 text-blue-700 font-medium'
                : (productoParaVariante?.tiene_tallas || v.stock_libre > 0)
                  ? 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                  : 'border-gray-100 bg-gray-50 text-gray-300 cursor-not-allowed']"
          >
            <!-- Se sabe la medida, no la tela: se escoge después desde la orden. -->
            <template v-if="v._tela_por_definir">
              <span class="font-medium">{{ v._config_label }}</span>
              <template v-if="pideTela">
                <span class="text-gray-400 mx-1">·</span>
                <span class="text-amber-600">tela por definir</span>
              </template>
              <span v-if="v.precio_variante" class="text-xs ml-2 font-semibold text-blue-600">
                ${{ Number(v.precio_variante).toLocaleString('es-CO') }}
              </span>
            </template>
            <template v-else-if="v.medida">
              <span class="font-medium">{{ v.medida }}</span>
              <span v-if="v.precio_variante" class="text-xs ml-2 font-semibold text-blue-600">
                ${{ Number(v.precio_variante).toLocaleString('es-CO') }}
              </span>
            </template>
            <template v-else>
              <template v-if="v.marca">
                <span class="text-xs text-gray-400">{{ v.marca }}</span>
                <span class="text-gray-300 mx-1">·</span>
              </template>
              <span class="font-medium">{{ v.marca_tela }}</span>
              <span class="text-gray-400 mx-1">·</span>
              {{ v.nombre_color }}
              <template v-if="v._config_label">
                <span class="text-indigo-400 mx-1">·</span>
                <span class="text-indigo-600 font-semibold">{{ v._config_label }}</span>
              </template>
              <span v-if="v.precio_variante" class="text-xs ml-2 font-semibold text-blue-600">
                ${{ Number(v.precio_variante).toLocaleString('es-CO') }}
              </span>
            </template>
            <span :class="['text-xs ml-2 font-semibold', v.stock_libre > 0 ? 'text-green-600' : productoParaVariante?.tiene_tallas ? 'text-gray-400' : 'text-red-400']">
              {{ v.stock_libre > 0 ? `${v.stock_libre} disponible${v.stock_libre > 1 ? 's' : ''}` : 'Sin stock' }}
            </span>
          </button>

          <p v-if="!variantesDisponibles.length" class="text-xs text-gray-400 text-center py-2">
            No hay variantes registradas para esta tienda.
          </p>
        </div>

        <p v-if="varianteSeleccionada === undefined && !cargandoVariantes" class="text-xs text-amber-600 font-medium text-center">
          Elige la tela antes de agregar. Queda escrita en la orden y en el acta
          de entrega, para que no se despache la que no es.
        </p>

        <button
          @click="confirmarVariante"
          :disabled="varianteSeleccionada === undefined"
          class="w-full bg-blue-600 text-white rounded-xl py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
        >
          {{ editandoIdx !== null ? 'Guardar cambio' : 'Agregar al carrito' }}
        </button>
      </div>
    </div>
  </Transition>

  <!-- Modal picker variante FÁBRICA (tapizado) -->
  <Transition name="fade">
    <!-- ── Picker variantes personalizadas (custom) ── -->
    <div v-if="mostrarVCPicker" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center" @click.self="mostrarVCPicker = false">
      <div class="absolute inset-0 bg-black/50" @click="mostrarVCPicker = false" />
      <!-- Tenía scroll, pero del modal entero: con varios grupos el botón de
           agregar se iba hasta el fondo. Ahora rueda solo la lista. -->
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 flex flex-col gap-4 max-h-[85vh]">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="text-base font-bold text-gray-800">
              {{ vcPickerModo === 'stock' ? 'Selecciona variantes' : '¿De cuál versión se parte?' }}
            </h3>
            <p class="text-xs text-indigo-600 mt-0.5 truncate">{{ vcPickerProd?.nombre }}</p>
            <p v-if="vcPickerModo !== 'stock'" class="text-[11px] text-gray-500 mt-1">
              {{ vcPickerModo === 'fabricar' ? 'Se manda a fabricar' : 'Se personaliza' }} a partir de esta versión:
              no importa si hay en stock. Elige solo lo que cambia.
            </p>
          </div>
          <button @click="mostrarVCPicker = false" class="text-gray-400 text-2xl leading-none">&times;</button>
        </div>

        <div v-if="vcPickerCargando" class="text-center py-6 text-gray-400 text-sm">Cargando variantes...</div>

        <div v-else class="space-y-4 flex-1 min-h-0 overflow-y-auto -mx-1 px-1">
          <div v-for="grupo in vcPickerGrupos" :key="grupo.tipo_variante_id" class="space-y-2">
            <p class="text-xs font-bold text-gray-500 uppercase tracking-wide">{{ grupo.tipo.nombre }}</p>
            <div class="space-y-1.5">
              <button
                v-for="opt in grupo.items"
                :key="opt.id"
                :disabled="!opcionVCElegible(opt)"
                @click="elegirOpcionVC(grupo, opt)"
                :class="['w-full text-left px-3 py-2.5 rounded-xl border text-sm transition-colors',
                  vcPickerSelec[grupo.tipo_variante_id]?.config_id === opt.id
                    ? 'border-indigo-500 bg-indigo-50 text-indigo-700 font-medium'
                    : opcionVCElegible(opt)
                      ? 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                      : 'border-gray-100 bg-gray-50 text-gray-300 cursor-not-allowed']"
              >
                <span class="font-medium">{{ opt.opcion_nombre }}</span>
                <span v-if="(opt.precio_adicional ?? 0) > 0" class="text-xs ml-2 text-indigo-600 font-semibold">
                  ${{ Number(opt.precio_adicional).toLocaleString('es-CO') }}
                </span>
                <span v-if="vcPickerModo === 'stock'" class="text-xs ml-2 font-semibold" :class="(opt.stock_disponible ?? 0) > 0 ? 'text-green-600' : 'text-red-400'">
                  <!-- En juego el stock está en piezas; cada opción con su juego -->
                  <template v-if="piezasDeOpcion(vcPickerProd, opt.id)">
                    juego de {{ piezasDeOpcion(vcPickerProd, opt.id) }} ·
                    {{ enJuegos(opt.stock_disponible, piezasDeOpcion(vcPickerProd, opt.id)) }} disp.
                  </template>
                  <template v-else>{{ opt.stock_disponible ?? 0 }} disp.</template>
                </span>
              </button>
            </div>
          </div>
        </div>

        <button
          @click="confirmarVCPickerOrden"
          :disabled="!vcPickerValido"
          class="w-full bg-indigo-600 text-white rounded-xl py-2.5 text-sm font-semibold hover:bg-indigo-700 disabled:opacity-40"
        >
          {{ editandoIdx !== null ? 'Guardar cambio' : 'Agregar al pedido' }}
        </button>
        <button
          v-if="vcPickerModo !== 'stock'"
          type="button"
          @click="confirmarVCAPedido(true)"
          class="w-full -mt-2 text-xs font-medium text-gray-500 hover:text-gray-700 py-1"
        >Sin variante — la versión normal</button>
      </div>
    </div>
  </Transition>

  <Transition name="fade">
    <div v-if="mostrarFabricaVariantePicker" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center" @click.self="mostrarFabricaVariantePicker = false">
      <div class="absolute inset-0 bg-black/50" @click="mostrarFabricaVariantePicker = false" />
      <!-- Mismo tope y misma lista que ruedan que en el selector de tienda:
           la reserva de fábrica también tiene productos con muchas variantes. -->
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 flex flex-col gap-4 max-h-[85vh]">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="text-base font-bold text-gray-800">Variante de fábrica</h3>
            <p class="text-xs text-purple-600 mt-0.5 truncate">{{ fabricaVariantesProd?.nombre }}</p>
          </div>
          <button @click="mostrarFabricaVariantePicker = false" class="text-gray-400 text-2xl leading-none">&times;</button>
        </div>

        <div v-if="cargandoFabricaVariantes" class="text-center py-6 text-gray-400 text-sm">Cargando variantes...</div>

        <div v-else class="space-y-2 flex-1 min-h-0 overflow-y-auto -mx-1 px-1">
          <button
            v-for="v in fabricaVariantesDisponibles"
            :key="v._config_id ? 'c' + v._config_id + '-v' + v.id : 'var-' + v.id"
            @click="fabricaVarianteSeleccionada = v"
            :class="['w-full text-left px-3 py-2.5 rounded-xl border text-sm transition-colors',
              (fabricaVarianteSeleccionada?._config_id ? (fabricaVarianteSeleccionada._config_id === v._config_id && fabricaVarianteSeleccionada.id === v.id) : fabricaVarianteSeleccionada?.id === v.id && !v._config_id)
                ? 'border-purple-500 bg-purple-50 text-purple-700 font-medium'
                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50']"
          >
            <template v-if="v.medida">
              <span class="font-medium">{{ v.medida }}</span>
              <span v-if="v.precio_variante" class="text-xs ml-2 font-semibold text-blue-600">
                ${{ Number(v.precio_variante).toLocaleString('es-CO') }}
              </span>
            </template>
            <template v-else>
              <template v-if="v.marca">
                <span class="text-xs text-gray-400">{{ v.marca }}</span>
                <span class="text-gray-300 mx-1">·</span>
              </template>
              <span class="font-medium">{{ v.marca_tela }}</span>
              <span class="text-gray-400 mx-1">·</span>
              {{ v.nombre_color }}
              <template v-if="v._config_label">
                <span class="text-indigo-400 mx-1">·</span>
                <span class="text-indigo-600 font-semibold">{{ v._config_label }}</span>
              </template>
              <span v-if="v.precio_variante" class="text-xs ml-2 font-semibold text-blue-600">
                ${{ Number(v.precio_variante).toLocaleString('es-CO') }}
              </span>
            </template>
            <span :class="['text-xs ml-2 font-semibold', v.stock_libre > 0 ? 'text-green-600' : 'text-red-400']">
              {{ v.stock_libre > 0 ? `${v.stock_libre} en fábrica` : 'Sin stock' }}
            </span>
          </button>

          <p v-if="!fabricaVariantesDisponibles.length" class="text-xs text-gray-400 text-center py-2">
            No hay variantes con stock en fábrica para este producto.
          </p>
        </div>

        <button
          @click="confirmarFabricaVariante"
          :disabled="!fabricaVarianteSeleccionada"
          class="w-full bg-purple-600 text-white rounded-xl py-2.5 text-sm font-semibold hover:bg-purple-700 disabled:opacity-40"
        >
          {{ editandoIdx !== null ? 'Guardar cambio' : 'Tomar de fábrica' }}
        </button>
      </div>
    </div>
  </Transition>

  </div>
</template>

<style scoped>
.label {
  display: block;
  font-size: 0.875rem;
  font-weight: 500;
  color: #374151;
  margin-bottom: 0.25rem;
}
.input {
  width: 100%;
  border-radius: 0.5rem;
  border: 1px solid #d1d5db;
  padding: 0.5rem 0.75rem;
  font-size: 0.875rem;
  background-color: white;
}
.input:focus {
  outline: none;
  --tw-ring-shadow: 0 0 0 2px rgba(59, 130, 246, 0.5);
  box-shadow: var(--tw-ring-shadow);
}
.btn-primary {
  background: #2563eb;
  color: white;
  border-radius: 0.5rem;
  padding: 0.5rem 1rem;
  font-size: 0.875rem;
  font-weight: 600;
  transition: background-color 0.15s;
}
.btn-primary:hover {
  background: #1d4ed8;
}
.btn-primary:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
.btn-secondary {
  background: #f3f4f6;
  color: #374151;
  border-radius: 0.5rem;
  padding: 0.5rem 1rem;
  font-size: 0.875rem;
  font-weight: 600;
  transition: background-color 0.15s;
}
.btn-secondary:hover {
  background: #e5e7eb;
}
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
