<script setup>
// Las cifras de comisión de los textos salen de las reglas (Comisiones → Reglas).
import BotonAtras from '@/components/common/BotonAtras.vue'
import { useReglasComision } from '@/composables/useReglasComision'
import { hoyBogota } from '@/utils/fechas'
import { miniatura } from '@/utils/video'
import { num } from '@/utils/reglasComision'
const reglasCom = useReglasComision()
import IconoS from '@/components/common/IconoS.vue'
import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import InputPesos from '@/components/common/InputPesos.vue'
import { cloudinaryOpt, esUrlDePdf } from '@/utils/cloudinary'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import { useVisorFoto } from '@/composables/useVisorFoto'
import { descargarFoto } from '@/utils/fotos'
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import SolicitudesCambioPanel from '@/components/ordenes/SolicitudesCambioPanel.vue'
import SolicitarCambioModal from '@/components/ordenes/SolicitarCambioModal.vue'
import PapelAntesDespues from '@/components/ordenes/PapelAntesDespues.vue'
import PedirCambioDineroModal from '@/components/ordenes/PedirCambioDineroModal.vue'
import PedirProductosModal from '@/components/ordenes/PedirProductosModal.vue'
import { revisarCambiosDePlata } from '@/api/ordenes'
import { devolverPlata as devolverPlataApi, destinosSaldoAFavor, aplicarSaldoAFavor } from '@/api/ordenes'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { marcarRecogeEnTienda } from '@/api/ordenes'
import CajaDeSalida from '@/components/common/CajaDeSalida.vue'
import { getOrden, updateEstado, previsualizarAnulacion, revertirEntrega, descargarPdfOrden, descargarActaEntrega, reenviarCotizacion, asignarFechasEntrega, confirmarCotizacion, editarPago, eliminarBorrador as eliminarBorradorApi, previsualizarEliminacion, eliminarOrden as eliminarOrdenApi, previsualizarNumeracion, convertirSerie, cambiarNumeroOrden } from '@/api/ordenes'
import api from '@/api'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { despachoPorOrden, crearEntregaDirecta, cancelarEntregaDirecta, entregasDeOrden, deshacerEntrega as deshacerEntregaApi } from '@/api/despacho'
import EntregaDetalleModal from '@/components/despacho/EntregaDetalleModal.vue'
import OrdenEntregaVistaPrevia from '@/components/despacho/OrdenEntregaVistaPrevia.vue'
import { getDevoluciones, crearDevolucion } from '@/api/devoluciones'
import { getGarantias } from '@/api/garantias'
import ReportarGarantiaModal from '@/components/garantias/ReportarGarantiaModal.vue'
import GarantiaTarjeta from '@/components/garantias/GarantiaTarjeta.vue'
import FirmaRemotaOrden from '@/components/ordenes/FirmaRemotaOrden.vue'
import CambiarFechaVentaModal from '@/components/ordenes/CambiarFechaVentaModal.vue'
import AgregarEntregadoModal from '@/components/ordenes/AgregarEntregadoModal.vue'
import DeclaracionOrden from '@/components/anexo/DeclaracionOrden.vue'
import { ShieldCheckIcon } from '@heroicons/vue/24/outline'
import { tomarFacturacion, marcarFacturada } from '@/api/pagos'
import { getReceptores, crearConsulta, getConsultas, ajustarPrecio as ajustarPrecioApi } from '@/api/consultas'
import { pdfAnexo } from '@/api/anexos'
import { useTextosNegocio, rellenar, datosEmpresa } from '@/utils/textosNegocio'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import RegistroPagoModal from '@/components/ordenes/RegistroPagoModal.vue'
import EditarOrdenModal from '@/components/ordenes/EditarOrdenModal.vue'
import CambioProductoModal from '@/components/ordenes/CambioProductoModal.vue'
import RecogidaAcciones from '@/components/despacho/RecogidaAcciones.vue'
import ChatOrden from '@/components/ordenes/ChatOrden.vue'
// Se usaba sin importar: mientras cargaba la orden no se veía nada
import AppSpinner from '@/components/common/AppSpinner.vue'
import { SparklesIcon, XMarkIcon } from '@heroicons/vue/24/solid'
import { ArrowsRightLeftIcon, TrashIcon as TrashIconOutline } from '@heroicons/vue/24/outline'
import { DocumentIcon, DocumentTextIcon, EnvelopeIcon, ChatBubbleLeftEllipsisIcon, ArrowDownTrayIcon, CalendarIcon, BuildingOffice2Icon, TruckIcon, PencilSquareIcon, ClockIcon, CheckBadgeIcon, LockClosedIcon, WrenchScrewdriverIcon, CheckCircleIcon, UserGroupIcon, CurrencyDollarIcon, BanknotesIcon, ExclamationTriangleIcon, SwatchIcon, ArrowUturnLeftIcon } from '@heroicons/vue/24/outline'
import FirmaCanvas from '@/components/FirmaCanvas.vue'
import { comprimirImagen, comprimirAlTomar } from '@/utils/comprimirImagen'
import { pctDeMonto, formatPct, descuentoDelItem } from '@/utils/descuentos'
import { textoRebaja } from '@/utils/promociones'
import { formatoDuracion } from '@/utils/duracion'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { PhotoIcon, PlusCircleIcon } from '@heroicons/vue/24/outline'
import { SPECS_TEMPLATES, resolverCategoria } from '@/constants/specsConfig'
import { restauracionCompartidaCon } from '@/utils/ordenCompartida'
import { pdfAImagen, sePuedeCompartir, compartirImagen, descargarImagen } from '@/utils/pdfAImagen'
import { confirmar } from '@/composables/useConfirmar'

const route = useRoute()
const { cargar: cargarTipos, nombre: nombreProceso } = useTiposProceso()
const router = useRouter()
const auth = useAuthStore()
const textosNegocio = useTextosNegocio()
const toast = useToast()

const orden = ref(null)
// Lo que volvió del camión. Se muestra en la orden y NO en el PDF: esa hoja se
// la lleva el cliente y es el comprobante de lo que compró.
const devoluciones = ref([])
const loading = ref(true)
// Fotos en grande (facturas, comprobantes, bocetos…) con Descargar y Compartir.
const { abrirFoto } = useVisorFoto()

/** Las fotos de lo entregado en una entrega: todas las de cada producto, o la única de las entregas de antes. */
function urlsFotosProducto(e) {
  if (e?.fotos_producto?.length) return e.fotos_producto.map(f => f.url)
  return e?.foto_producto ? [e.foto_producto] : []
}
const error = ref('')
// La orden no existe (se eliminó, o el enlace o aviso es viejo): no es una falla,
// se muestra como pantalla propia y no como texto rojo del servidor.
const noExiste = ref(null)   // { mensaje, eliminada }
const showPagoModal   = ref(false)
const showEditarModal = ref(false)
const changingEstado  = ref(false)
const estadoError = ref('')
const enviandoEmail = ref(false)
const emailManual = ref('')
const mostrarEmailManual = ref(false)
// Qué se le manda al cliente (correo y WhatsApp) cuando la orden tiene el
// anexo firmado en el sistema: la orden, el anexo o los dos juntos (pedido
// del usuario, 2026-12-04). `anexo_enlaces` lo manda el servidor solo a quien
// puede mandarlo; sin él, va la orden como siempre.
const documentosCorreo = ref('ambos')
const puedeMandarAnexo = computed(() => !!(orden.value?.anexo_garantia && orden.value?.anexo_enlaces?.anexo))
const queMandar = computed(() => puedeMandarAnexo.value ? documentosCorreo.value : 'orden')
const OPCIONES_CORREO = [
  { valor: 'orden', texto: 'Orden' },
  { valor: 'anexo', texto: 'Anexo' },
  { valor: 'ambos', texto: 'Los dos' },
]

const fechasEdicion = ref({})

/** Copia la fecha que el vendedor prometió a todos los ítems de la orden. */
function usarFechaSugerida() {
  const f = String(orden.value?.fecha_sugerida_vendedor ?? '').substring(0, 10)
  if (!f) return
  for (const item of orden.value?.items ?? []) {
    fechasEdicion.value[item.id] = f
  }
}
const guardandoFechas = ref(false)

const despachoEntrega = ref(null)
const cargandoDespacho = ref(false)

const pruebaEntregaVisible = computed(() =>
  orden.value?.estado === 'entregado' && despachoEntrega.value
)

// ── Entrega directa (sin conductor) ────────────────────────────────────────
// Medida temporal mientras los conductores no usan el programa: el vendedor
// o supervisor dueño entrega su propia orden con la misma pantalla del
// conductor (foto, comprobante, acta, devoluciones).
const entregaModalId  = ref(null)
const abriendoEntrega = ref(false)

// La entrega directa que YO empecé y no he terminado (para "Continuar" / "Cancelar").
const miEntregaDirectaPendiente = computed(() => {
  const d = despachoEntrega.value
  return d && d.despacho?.tipo === 'directa' && d.estado === 'pendiente'
    && d.despacho?.entregado_por?.id === auth.usuario?.id
    ? d : null
})

// El despacho que de verdad la tiene tomada. Una orden puede arrastrar el
// despacho de una ruta que ya se cerró sin entregarla, o de una entrega que
// se revirtió; esa fila vieja no la está despachando nadie y no debe tapar el
// botón. Tampoco la parada que ya se entregó en una ruta que sigue andando
// (entrega parcial: lo que falta se entrega aparte). Es el mismo criterio del
// backend (DespachoItem::scopeVivas).
const ESTADOS_DESPACHO_VIVO = ['borrador', 'asignado', 'en_ruta']
const despachoActivo = computed(() => {
  const d = despachoEntrega.value
  return d && d.estado === 'pendiente' && ESTADOS_DESPACHO_VIVO.includes(d.despacho?.estado) ? d : null
})

// Quién la tiene agarrada, en palabras. No toda entrega viva es "una ruta":
// puede ser una entrega directa que OTRA persona empezó y no terminó —esa no
// sale ni en la cola ni en Asignadas— o una ruta que sigue en borrador.
const avisoDespacho = computed(() => {
  const d = despachoActivo.value
  if (!d) return null
  const desp = d.despacho
  if (desp.tipo === 'directa') {
    const quien = desp.entregado_por?.nombre ?? 'Alguien'
    return {
      titulo: `${quien} empezó a entregarla y no terminó`,
      texto: d.foto_producto
        ? 'Ya registró fotos o pago. Tiene que completar la entrega desde esta orden.'
        : 'Por eso no sale en la cola de Despacho. Que la termine o la cancele, o cancélala aquí para que vuelva a la cola.',
      // Mismo criterio del backend: supervisor y sin fotos/pago todavía.
      puedeCancelar: auth.isSupervisor && d.estado === 'pendiente' && !d.foto_producto,
    }
  }
  const ruta = desp.nombre_ruta ? `«${desp.nombre_ruta}»` : `#${desp.id}`
  if (desp.estado === 'borrador') {
    return {
      titulo: `En la ruta ${ruta}, sin enviar`,
      texto: 'La ruta sigue en borrador: está en Despacho → Rutas, todavía no en Asignadas.',
    }
  }
  return {
    titulo: `Orden asignada a la ruta ${ruta}`,
    texto: `${desp.conductor?.nombre ? `La lleva ${desp.conductor.nombre}. ` : ''}El estado se actualizará cuando se registre la entrega.`,
  }
})

// ¿Mostrar el botón de "Entregar ahora"? Con permiso, algo que ya se pueda
// entregar (lo de catálogo siempre; lo fabricado cuando el taller lo dé por
// listo) y sin nadie más despachándola — todo eso ya viene resuelto en
// `puede_entregar_directo`. Ya no espera a que la orden entera esté lista:
// el reloj se entrega hoy y el mueble cuando salga.
const puedeEntregarDirecto = computed(() =>
  auth.puedeEntregar && orden.value?.puede_entregar_directo
)

/** Cómo va la entrega de un producto, para el renglón del ítem. */
function entregaDeItem(item) {
  const hechas = Number(item.cantidad_entregada) || 0
  if (item.devuelto_en) return null
  if (hechas <= 0) return null
  if (hechas >= item.cantidad) return { texto: '✓ Entregado', cls: 'text-emerald-700 bg-emerald-50 border-emerald-200' }
  return { texto: `✓ Entregados ${hechas} de ${item.cantidad}`, cls: 'text-teal-700 bg-teal-50 border-teal-200' }
}

async function abrirEntregaDirecta() {
  if (abriendoEntrega.value) return
  abriendoEntrega.value = true
  try {
    const { data } = await crearEntregaDirecta(orden.value.id)
    entregaModalId.value = data.despacho_item_id
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo abrir la entrega.')
  } finally {
    abriendoEntrega.value = false
  }
}

function continuarEntregaDirecta() {
  if (miEntregaDirectaPendiente.value) entregaModalId.value = miEntregaDirectaPendiente.value.id
}

async function cancelarMiEntregaDirecta() {
  if (!await confirmar('¿Cancelar esta entrega? La orden vuelve a quedar lista para despachar.', { boton: 'Cancelar entrega', cancelar: 'Volver', tono: 'peligro' })) return
  try {
    await cancelarEntregaDirecta(orden.value.id)
    toast.success('Entrega cancelada.')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo cancelar.')
  }
}

async function trasEntregaDirecta() {
  entregaModalId.value = null
  await cargarOrden()
}

// Al cerrar sin terminar: recargar para que aparezca "Continuar / Cancelar".
async function cerrarEntregaModal() {
  const estaba = entregaModalId.value
  entregaModalId.value = null
  if (estaba) await cargarOrden()
}

/**
 * Una orden que ya salió se sigue pudiendo corregir, pero sólo en los papeles:
 * la foto de la factura salió borrosa, falta el anexo firmado, la dirección
 * quedó mal escrita. Lo que ya se cobró y ya descontó bodega no se toca desde
 * aquí — cambiar un producto entregado tiene su propio botón.
 */
const SOLO_PAPELES = ['listo_entrega', 'en_camino', 'entregado']

const soloPapeles = computed(() => SOLO_PAPELES.includes(orden.value?.estado))

// Etiqueta del tipo de cliente para el bloque "Datos del cliente".
const clienteTipo = computed(() => {
  const t = orden.value?.cliente?.tipo
  if (t === 'interesado') return { label: 'Interesado', clase: 'bg-amber-100 text-amber-700' }
  if (t === 'oficial')    return { label: 'Oficial',     clase: 'bg-emerald-100 text-emerald-700' }
  return null
})

// La venta compartida es de los dos: del vendedor y de su covendedor, o de
// la tienda a la que se le abona la mitad. Misma regla que el backend
// (Orden::laPuedeEditar): quien la ve porque es parte, la edita y le cobra.
// ¿Puede cobrarla / editarla quien la mira? Lo dice el servidor
// (`puede_cobrar`, `puede_editar`, con Orden::laPuedeCobrar / laPuedeEditar):
// ahí está la regla de "las ventas de la tienda son de la tienda", que la
// pantalla no puede repetir (no sabe cuál es la sede de independientes). Si
// la respuesta no lo trae (servidor viejo), la regla de antes.
function esParteDeLaOrden(campo) {
  const o  = orden.value
  if (!o) return false
  if (typeof o[campo] === 'boolean') return o[campo]
  const yo = Number(auth.usuario?.id)
  if (Number(o.vendedor_id) === yo || Number(o.covendedor_id) === yo) return true
  const miTienda = Number(auth.usuario?.tienda_default_id)
  return !!o.tienda_abonada_id && !!miTienda && Number(o.tienda_abonada_id) === miTienda && o.estado !== 'borrador'
}

// "Tela por definir" apagado en Gestión → Ajustes: lo vendido así no espera
// la tela ni muestra el aviso, y el texto guardado ("Cuero · tela por
// definir") se lee como la medida sola.
const ajustesSistema = useAjustesSistema()
const pideTela = computed(() => ajustesSistema.value.tela_por_definir !== false)
function textoVariante(item) {
  const t = item.variante_texto ?? ''
  return item.tela_por_definir && !pideTela.value ? t.replace(/ · tela por definir/i, '') : t
}

const puedeEditar = computed(() => {
  if (!orden.value) return false
  if (orden.value.estado === 'cancelado') return false
  if (!auth.isSupervisor && !esParteDeLaOrden('puede_editar')) return false
  return true
})

// Lo que el cliente ya tiene no necesita fecha: una orden entregada pedía
// "Falta la fecha de entrega" después de cambiar un producto (#4368).
const yaLoTiene = i => orden.value?.estado === 'entregado'
  || (Number(i.cantidad_entregada) || 0) >= (Number(i.cantidad) || 1)
const todasFechasAsignadas = computed(() => {
  const vivos = (orden.value?.items ?? []).filter(i => !i.devuelto_en)
  return vivos.length > 0 && vivos.every(i => i.fecha_entrega_prom || yaLoTiene(i))
})

/**
 * ¿Lo que está puesto sigue siendo lo que se le prometió al cliente?
 *
 * Se compara contra lo que hay escrito en los campos, no contra lo guardado:
 * el botón de volver a la fecha prometida solo tiene sentido mientras alguien
 * la esté cambiando, y una vez que la deja igual otra vez, sobra.
 */
const fechasIgualesALaPrometida = computed(() => {
  const prometida = String(orden.value?.fecha_sugerida_vendedor ?? '').substring(0, 10)
  if (!prometida) return false

  return (orden.value?.items ?? []).every(
    i => String(fechasEdicion.value[i.id] ?? '').substring(0, 10) === prometida
  )
})

// Cuándo se entrega la orden completa: la fecha más lejana de sus ítems,
// porque el cliente recibe todo cuando esté listo el último. Si a alguno le
// falta fecha no se muestra ninguna — media orden con fecha no es una fecha
// de entrega. Misma regla que Orden::fechaEntregaEstimada() en el PDF.
const fechaEntregaOrden = computed(() => {
  if (!todasFechasAsignadas.value) return null
  return orden.value.items
    .filter(i => !i.devuelto_en && i.fecha_entrega_prom)
    .map(i => String(i.fecha_entrega_prom).substring(0, 10))
    .sort()
    .at(-1) ?? null
})

// ── Numeración: convertir a serie (o volver a normal) y corregir consecutivos ──
// El caso real: al vendedor se le olvidó marcar la venta como FV2 y ya se
// hicieron órdenes encima. Convertirla libera su número y deja un hueco, así
// que se ofrece correr las siguientes para que el sistema siga alineado con
// el talonario de papel.
//
// El caso contrario también pasa: se marcó FV2 o R por error y en realidad
// era una venta normal. Ahí "NORMAL" le pide al backend el siguiente número
// normal DE SU TIENDA — Pereira lleva su propio consecutivo aparte de Armenia,
// así que el número correcto sale solo, no hay que elegirlo a mano.
// Fecha de la venta: solo super admin (ver CambiarFechaVentaModal).
const mostrarFechaVenta = ref(false)

const mostrarNumeracion = ref(false)
const numSerie          = ref('FV2')
const numCorrer         = ref(true)
const numMotivo         = ref('')
const numPrevia         = ref(null)
const numCargando       = ref(false)
const numAplicando      = ref(false)
const numNuevoNumero    = ref('')
const numGuardandoNum   = ref(false)

// Una orden ya convertida no se puede volver a convertir a lo mismo que ya es.
// Preguntarlo igual solo produce un error, así que la vista previa ni se pide.
// "NORMAL" no se guarda en `serie`: ya es normal cuando no tiene ninguna.
const numYaEsSerie = computed(() => {
  if (!orden.value) return false
  return numSerie.value === 'NORMAL' ? !orden.value.serie : orden.value.serie === numSerie.value
})

// El placeholder del motivo guiaba solo el caso original (marcar FV2 de más);
// con R y Venta normal como destino también, ese texto ya no le calza a los
// otros dos.
const numMotivoPlaceholder = computed(() => ({
  FV2:    'Se le olvidó marcarla como descuento especial',
  R:      'Se le olvidó marcarla como restauración',
  NORMAL: 'Se marcó como especial por error: es una venta normal',
}[numSerie.value]))

// Cómo se escribe el número que la orden tiene AHORA (antes de convertir):
// "#4289" si es normal, "R-1103" si es de serie. Para mostrar bien de dónde
// queda el hueco cuando no se corre nada detrás.
const numPrefijoActual = computed(() => orden.value?.serie ? `${orden.value.serie}-` : '#')

async function abrirNumeracion() {
  // Si ya tiene serie, lo más probable es que se le haya puesto de más:
  // arranca ofreciendo volverla a venta normal. Si no tiene, arranca en FV2.
  numSerie.value = orden.value?.serie ? 'NORMAL' : 'FV2'
  numCorrer.value = true
  numMotivo.value = ''
  numNuevoNumero.value = orden.value?.numero_orden ?? ''
  numPrevia.value = null
  mostrarNumeracion.value = true
  await cargarPreviaNumeracion()
}

async function cargarPreviaNumeracion() {
  numPrevia.value = null
  if (numYaEsSerie.value) return

  numCargando.value = true
  try {
    const { data } = await previsualizarNumeracion(orden.value.id, numSerie.value, numCorrer.value)
    numPrevia.value = data
  } catch (e) {
    toast.error(e.response?.data?.message
      || Object.values(e.response?.data?.errors ?? {}).flat()[0]
      || 'No se pudo calcular la vista previa')
  } finally {
    numCargando.value = false
  }
}
watch([numSerie, numCorrer], () => { if (mostrarNumeracion.value) cargarPreviaNumeracion() })

async function aplicarConversion() {
  const n = numPrevia.value?.corridas?.length ?? 0
  // El número es lo de menos: si los muebles cambian de bando, cambia lo que
  // la orden paga de comisión y lo que le suma a la meta. Va en el aviso.
  const m = numPrevia.value?.items_a_tocar ?? 0
  const porItems = m
    ? `\n\n${m} mueble(s) ${numSerie.value === 'R' ? 'pasan a ser del cliente' : 'dejan de ser restauración'}: cambia cómo se bonifica esta orden.`
    : ''
  const aviso = (n
    ? `Se convierte a ${numPrevia.value.orden.a} y se corren ${n} orden(es).`
    : `Se convierte a ${numPrevia.value.orden.a} sin correr las siguientes (queda el hueco).`)
    + porItems
    + '\n\nEsto NO se deshace con un botón. ¿Seguro?'
  if (!await confirmar(aviso, { titulo: '¿Cambiar el número de la orden?', boton: 'Cambiar número', tono: 'aviso' })) return

  numAplicando.value = true
  try {
    const { data } = await convertirSerie(orden.value.id, {
      serie: numSerie.value,
      correr: numCorrer.value,
      motivo: numMotivo.value.trim() || null,
    })
    toast.success(`Ahora es ${data.referencia}${data.corridas.length ? ` · ${data.corridas.length} orden(es) corridas` : ''}`)
    mostrarNumeracion.value = false
    // Antes llamaba a un `cargar()` que no existe en esta vista: la conversión
    // ya estaba guardada, pero el ReferenceError caía en el catch y salía
    // "No se pudo convertir" encima del aviso de éxito.
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message
      || Object.values(e.response?.data?.errors ?? {}).flat()[0]
      || 'No se pudo convertir')
  } finally {
    numAplicando.value = false
  }
}

async function aplicarNumeroManual() {
  const n = parseInt(numNuevoNumero.value, 10)
  if (!n || n < 1) { toast.error('Escribe un número válido'); return }
  if (n === orden.value.numero_orden) { toast.error('Es el mismo número que ya tiene'); return }
  if (!await confirmar(`Cambiar ${orden.value.referencia} a #${n}.\n\nNo corre ninguna otra orden. ¿Seguro?`, { titulo: '¿Cambiar el número?', boton: 'Cambiar número', tono: 'aviso' })) return

  numGuardandoNum.value = true
  try {
    const { data } = await cambiarNumeroOrden(orden.value.id, n)
    toast.success(`Ahora es ${data.referencia}`)
    mostrarNumeracion.value = false
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message
      || Object.values(e.response?.data?.errors ?? {}).flat()[0]
      || 'No se pudo cambiar el número')
  } finally {
    numGuardandoNum.value = false
  }
}

const variasFechasEntrega = computed(() => {
  const fechas = (orden.value?.items ?? [])
    .filter(i => !i.devuelto_en)
    .map(i => i.fecha_entrega_prom ? String(i.fecha_entrega_prom).substring(0, 10) : null)
    .filter(Boolean)
  return new Set(fechas).size > 1
})

// A qué estados se puede pedir pasar a mano. Lo manda el servidor
// (`estados_a_mano`, de EstadosOrden::A_MANO, la misma tabla que revisa al
// guardar); esta copia solo queda para una respuesta de un servidor viejo.
// 'entregado' directo: el cliente se llevó el producto de la tienda al pagar y
// no se marcó entrega inmediata al hacer la orden. No pasa por despacho porque
// nadie lo transportó, pero descuenta inventario igual.
const transicionesValidas = {
  borrador: ['cancelado'],
  pendiente_cotizacion: ['cancelado'],
  pendiente_anticipo: ['en_produccion', 'listo_entrega', 'entregado', 'cancelado'],
  en_produccion: ['listo_entrega', 'entregado', 'cancelado'],
  // Desmarcarla va por su propio botón ("Devolver a espera").
  listo_entrega: ['cancelado'],
  en_camino: [],
  entregado: [],
  cancelado: [],
}

const nuevoEstado = ref('')

const estadosLabel = {
  pendiente_cotizacion: 'Pendiente costo',
  pendiente_anticipo: 'En espera',
  en_produccion: 'En producción',
  listo_entrega: 'Listo entrega',
  entregado: 'Entregado',
  cancelado: 'Cancelado',
}

// ── Producto dañado (antes de entregarlo) ───────────────────────────────────
// Se rayó en la tienda o llegó golpeado del taller. Se registra como una
// devolución sin entrega: queda esperando que producción decida si se
// arregla, se cambia por otro igual o por otro producto.
const danoItem       = ref(null)
const danoMotivo     = ref('')
const danoCantidad   = ref(1)
const danoPreferencia = ref('')
const danoFotoFile   = ref(null)
const danoFotoPreview = ref('')
const danoGuardando  = ref(false)

async function onDanoFoto(e) {
  // Achicada al tomarla: la original de la cámara llena la memoria del teléfono.
  const original = e.target.files?.[0] ?? null
  e.target.value = ''
  const f = original ? await comprimirAlTomar(original) : null
  if (danoFotoPreview.value) URL.revokeObjectURL(danoFotoPreview.value)
  danoFotoFile.value    = f
  danoFotoPreview.value = f ? URL.createObjectURL(f) : ''
}
function quitarDanoFoto() {
  if (danoFotoPreview.value) URL.revokeObjectURL(danoFotoPreview.value)
  danoFotoFile.value = null
  danoFotoPreview.value = ''
}
const PREFERENCIAS_DANO = [
  { v: 'arreglar',      t: 'Que lo arreglen',            d: 'Vuelve al taller y se le entrega el mismo, reparado.' },
  { v: 'cambiar_mismo', t: 'Otro igual',                 d: 'Se le cambia por otra unidad del mismo producto.' },
  { v: 'cambiar_otro',  t: 'Otro producto',              d: 'Escoge otro; si vale más paga la diferencia, si vale menos queda a favor.' },
]

const puedeReportarDano = computed(() =>
  orden.value && !['entregado', 'cancelado', 'borrador', 'cotizacion', 'pendiente_cotizacion', 'devuelto'].includes(orden.value.estado)
)

// ── Cambiar o quitar un producto desde su tarjeta (usuario, 2026-12-14) ─────
// Atajo de Editar orden: abre la misma pantalla con solo ese producto. Al
// vendedor no se le aplica: va como solicitud al supervisor que escoja, con
// motivo y soporte, igual que desde Editar. Las mismas condiciones que el
// botón Editar: no en una orden que ya salió ni pasados los días de garantía,
// y solo lo que todavía no se ha entregado.
const atajoProducto = ref(null)   // { itemId, accion }
const itemsVivos = computed(() => (orden.value?.items ?? []).filter(i => !i.devuelto_en))
function puedeCambiarItem(item) {
  const o = orden.value
  if (!o || !puedeEditar.value || soloPapeles.value || o.edicion_vencida) return false
  return !item.devuelto_en && !(Number(item.cantidad_entregada) > 0)
}
// Quitar el único producto dejaría la orden vacía: para eso está cancelarla.
function puedeQuitarItem(item) {
  return puedeCambiarItem(item) && itemsVivos.value.length > 1
}

function puedeDanarse(item) {
  return puedeReportarDano.value && !item.devuelto_en
    && (Number(item.pendiente_entregar ?? (item.cantidad - (item.cantidad_entregada || 0))) > 0)
}

// ── Definir la tela ──────────────────────────────────────────────────────
// Se vendió la medida sin escoger tela ("la 1.40, la tela la escoge en la
// casa"). Mientras no se defina, despacho no la deja cargar.
const telaItem      = ref(null)
const telaOpciones  = ref([])
const telaCargando  = ref(false)
const telaElegida   = ref(null)
const telaGuardando = ref(false)

async function abrirDefinirTela(item) {
  telaItem.value     = item
  telaElegida.value  = null
  telaOpciones.value = []
  telaCargando.value = true
  try {
    // Las telas solas (sin cruzarlas con las medidas): la medida ya está.
    const { data } = await api.get(`/productos/${item.producto_id}/variantes`, {
      params: { tienda_id: item.tienda_origen_id ?? orden.value.tienda_id, skip_combos: 1 },
    })
    telaOpciones.value = (data ?? []).filter(v => v.marca_tela || v.nombre_color)
  } catch {
    toast.error('No se pudieron cargar las telas.')
  } finally {
    telaCargando.value = false
  }
}

async function guardarTela() {
  if (!telaItem.value || !telaElegida.value || telaGuardando.value) return
  telaGuardando.value = true
  try {
    await api.post(`/ordenes/${orden.value.id}/items/${telaItem.value.id}/definir-tela`, { variante_id: telaElegida.value })
    toast.success('Tela definida.')
    telaItem.value = null
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo definir la tela.')
  } finally {
    telaGuardando.value = false
  }
}

function abrirDano(item) {
  danoItem.value = item
  danoMotivo.value = ''
  danoCantidad.value = 1
  danoPreferencia.value = ''
  quitarDanoFoto()
}

async function guardarDano() {
  if (!danoItem.value) return
  if (danoMotivo.value.trim().length < 3) { toast.error('Escribe qué le pasó al producto.'); return }
  danoGuardando.value = true
  try {
    let fotoUrl = null
    if (danoFotoFile.value) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(danoFotoFile.value), 'dano.jpg')
      fd.append('folder', 'devoluciones')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      fotoUrl = up.url
    }
    await crearDevolucion({
      orden_item_id: danoItem.value.id,
      cantidad: Number(danoCantidad.value) || 1,
      motivo: danoMotivo.value.trim(),
      foto_url: fotoUrl,
      fecha: hoyBogota(),
      preferencia_cliente: danoPreferencia.value || undefined,
    })
    toast.success('Registrado. Producción decide si se arregla o se cambia.')
    danoItem.value = null
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo registrar.')
  } finally {
    danoGuardando.value = false
  }
}

// ── Garantías (después de entregado) ────────────────────────────────────────
// Se dañó algo que el cliente ya tenía en la casa. Se reporta por producto;
// quien decide lo manda al taller, a domicilio, lo cambia o lo cierra. Si va
// al taller, el producto vuelve a estar "por entregar" en esta misma orden y
// se le entrega otra vez con acta.
const garantias     = ref([])
const garantiaItem  = ref(null)

async function cargarGarantias(ordenId) {
  try {
    garantias.value = (await getGarantias({ orden_id: ordenId }, { silencioso: true })).data
  } catch {
    garantias.value = []
  }
}

const ESTADOS_SIN_GARANTIA = ['cancelado', 'borrador', 'cotizacion', 'pendiente_cotizacion']

/** Unidades que el cliente tiene en la casa y no están ya en un reclamo sin dictamen. */
function reclamables(item) {
  const enTramite = garantias.value
    .filter(g => g.orden_item_id === item.id && ['pendiente', 'a_domicilio', 'por_devolver'].includes(g.estado))
    .reduce((s, g) => s + g.cantidad, 0)
  return Number(item.cantidad_entregada || 0) - enTramite
}

function puedeGarantia(item) {
  return orden.value && !ESTADOS_SIN_GARANTIA.includes(orden.value.estado)
    && !item.devuelto_en && reclamables(item) > 0
}

/** La garantía abierta de este renglón, o la que lo trajo como reemplazo. */
function garantiaDeItem(item) {
  const abierta = garantias.value.find(g => g.orden_item_id === item.id
    && !['resuelta', 'no_procede'].includes(g.estado))
  if (abierta) return { texto: 'En garantía', cls: 'bg-blue-50 text-blue-700 border-blue-200' }
  if (garantias.value.some(g => g.orden_item_nuevo_id === item.id)) {
    return { texto: 'Reposición por garantía', cls: 'bg-teal-50 text-teal-700 border-teal-200' }
  }
  return null
}

async function garantiaGuardada() {
  garantiaItem.value = null
  await cargarOrden()
}

/** Las fotos del comprobante de un pago; los viejos traen una sola. */
function fotosDePago(pago) {
  const lista = pago?.comprobante_fotos
  if (Array.isArray(lista) && lista.length) return lista.filter(Boolean)
  return pago?.comprobante_url ? [pago.comprobante_url] : []
}

/** Abre el visor con las fotos del comprobante de ese pago (sin los PDF), desde la que se tocó. */
function verComprobantesPago(pago, url) {
  const fotos = fotosDePago(pago).filter(u => !esUrlDePdf(u))
  abrirFoto(fotos, { indice: Math.max(0, fotos.indexOf(url)), nombre: `Comprobante ${pago.tipo ?? ''}`.trim() })
}

/** Todas las fotos del comprobante; las órdenes viejas traen una sola. */
const fotosComprobante = computed(() => {
  const lista = (orden.value?.factura_fotos ?? []).filter(Boolean)
  const suelta = orden.value?.factura_foto_url
  if (!lista.length) return suelta ? [suelta] : []
  // Editar cambiaba solo la foto suelta y dejaba la lista vieja: en esas
  // órdenes la suelta es la más reciente y va en lugar de la primera.
  if (suelta && lista[0] !== suelta) return [suelta, ...lista.slice(1)]
  return lista
})

// Lo que falta por pagar (negativo: el cliente tiene plata a favor).
const saldoOrden = computed(() => Math.round(Number(
  orden.value?.saldo_pendiente ?? (orden.value?.valor_total ?? 0) - (orden.value?.total_pagado ?? 0)) || 0))
const porcentajePagado = computed(() => {
  if (!orden.value || !orden.value.valor_total) return 0
  return Math.min(100, Math.round((orden.value.total_pagado / orden.value.valor_total) * 100))
})

// ── Corregir un pago: el anticipo o cualquier abono ──────────────────────────
// Si un pago quedó como efectivo cuando fue transferencia, la caja de la tienda
// muestra plata que no está: el medio se arregla en cualquier estado. Si se
// digitó mal la cifra de un abono, el monto se arregla mientras la orden no
// haya salido (antes solo se podía con el anticipo, desde Editar).
// El vendedor también puede corregir (la de su venta, la del compañero o la
// que se compartió con su tienda, como al cobrar): lo de plata le llega a un
// supervisor para aprobar. Lo que no se puede es negarlo después: cada cambio
// queda firmado con nombre y hora.
const puedeCorregirMedio = computed(() => {
  if (!orden.value) return false
  if (auth.isSupervisor) return true
  return esParteDeLaOrden('puede_cobrar') || puedeEditar.value
})

/**
 * Si este pago ya fue corregido (el medio o el monto), quién lo hizo y
 * cuándo: la última corrección de cada cosa. "Anticipo registrado" también se
 * anota como pago_X_monto, pero sin "antes": eso no es una corrección.
 */
function correccionesDe(pago) {
  const campos = { [`pago_${pago.id}_metodo`]: 'metodo', [`pago_${pago.id}_monto`]: 'monto' }
  const hallado = {}
  for (const e of (orden.value?.ediciones ?? [])) {
    for (const c of (e.cambios ?? [])) {
      // Corregido por una solicitud aprobada: el cambio va adentro.
      const filas = c.tipo === 'aprobacion_dinero'
        ? (c.cambios ?? []).map(x => ({ ...x, usuario: `${c.revisado_por} (lo pidió ${c.solicitado_por})` }))
        : [{ ...c, usuario: e.usuario?.nombre ?? 'alguien' }]
      for (const f of filas) {
        const que = campos[f.campo]
        if (!que || hallado[que] || f.antes === null || f.antes === undefined) continue
        hallado[que] = { ...f, que, fecha: e.created_at }
      }
    }
  }
  return ['monto', 'metodo'].map(q => hallado[q]).filter(Boolean)
}

const valorCorregido = (c, v) => c.que === 'monto'
  ? '$' + Math.round(Number(v) || 0).toLocaleString('es-CO')
  : v

// ── Corregir un pago (anticipo o abono) ──────────────────────────────────────
// El medio se corrige en cualquier estado; el monto, mientras la orden no haya
// salido (la misma regla del servidor, PagoController::ESTADOS_CORRIGE_MONTO).
// Un vendedor no lo guarda directo: va como solicitud, con motivo y soporte.
const ESTADOS_CORRIGE_MONTO = ['borrador', 'pendiente_anticipo', 'en_produccion', 'listo_entrega', 'en_camino']
const pagoCorrigiendo = ref(null)
const montoNuevo      = ref(0)
const medioNuevo      = ref('efectivo')
const referenciaNueva = ref('')
const guardandoMedio  = ref(false)
// Los medios que se escogen al corregir (los mismos valores que guarda el servidor).
const mediosPago = [
  { valor: 'efectivo',      nombre: 'Efectivo' },
  { valor: 'transferencia', nombre: 'Transferencia' },
  { valor: 'tarjeta',       nombre: 'Tarjeta / datáfono' },
  { valor: 'addi',          nombre: 'Addi' },
  { valor: 'otro',          nombre: 'Otro' },
]

const puedeCorregirMonto = computed(() => ESTADOS_CORRIGE_MONTO.includes(orden.value?.estado))
const correccionVaAAprobacion = computed(() =>
  auth.usuario?.rol === 'vendedor' && orden.value?.estado !== 'borrador')

// El descuento por efectivo/transferencia se pierde si el pago pasa a tarjeta,
// Addi u otro (la misma regla del servidor, Pago::pierdeDescuentoSiPasaA).
const correccionPierdeDescuento = computed(() => {
  const o = orden.value, p = pagoCorrigiendo.value
  if (!o || !p) return false
  return Number(o.descuento_condicionado) > 0 && !o.descuento_condicionado_revertido_at
    && medioNuevo.value !== p.metodo && !['efectivo', 'transferencia'].includes(medioNuevo.value)
})

// Y al revés: si la orden lo perdió y el pago con tarjeta fue en efectivo o
// transferencia, vuelve, mientras no quede otro pago con tarjeta. El servidor
// decide al final (si ya pagó el precio completo, no vuelve).
const correccionRecuperaDescuento = computed(() => {
  const o = orden.value, p = pagoCorrigiendo.value
  if (!o || !p || !o.descuento_condicionado_revertido_at) return false
  if (medioNuevo.value === p.metodo || !['efectivo', 'transferencia'].includes(medioNuevo.value)) return false
  return !(o.pagos ?? []).some(x => x.id !== p.id && x.tipo !== 'reembolso'
    && x.metodo && !['efectivo', 'transferencia'].includes(x.metodo))
})

// Hasta cuánto puede quedar este pago: el total (sin descuento, si se pierde)
// menos lo demás que se ha pagado.
const maximoDelPago = computed(() => {
  if (!orden.value || !pagoCorrigiendo.value) return 0
  const otros = (orden.value.pagos ?? [])
    .filter(p => p.id !== pagoCorrigiendo.value.id)
    .reduce((s, p) => s + Number(p.monto || 0), 0)
  const total = Number(orden.value.valor_total || 0)
    + (correccionPierdeDescuento.value ? Number(orden.value.descuento_condicionado || 0) : 0)
  return Math.max(0, total - otros)
})

function abrirCorregirMedio(pago) {
  pagoCorrigiendo.value = pago
  montoNuevo.value      = Number(pago.monto)
  medioNuevo.value      = pago.metodo ?? 'efectivo'
  referenciaNueva.value = pago.referencia ?? ''
}

// ── Cambios de dinero que pide un vendedor ──────────────────────────────────
const panelSolicitudes = ref(null)
const solicitudPago    = ref(null)   // { cambios, pedido } para SolicitarCambioModal
const showPedirDinero  = ref(false)  // orden vencida para el vendedor
// El vendedor pide agregarle un producto (`puede_pedir_productos` lo dice el servidor).
const showPedirProductos = ref(false)
function cargarSolicitudes() { panelSolicitudes.value?.cargar() }

// El vendedor que subió la orden pide cancelarla (usuario, 2026-11-17): le
// quita la venta y la bonificación, así que la aprueba un supervisor, como un
// cambio de dinero. Solo vendedor o covendedor, no los compañeros de tienda.
const puedePedirCancelar = computed(() => {
  const o = orden.value
  if (!o || auth.isSupervisor) return false
  const yo = Number(auth.usuario?.id)
  if (Number(o.vendedor_id) !== yo && Number(o.covendedor_id) !== yo) return false
  if (!['borrador', 'pendiente_cotizacion', 'pendiente_anticipo', 'en_produccion', 'listo_entrega'].includes(o.estado)) return false
  if (o.estado === 'listo_entrega' && (despachoActivo.value || miEntregaDirectaPendiente.value)) return false
  return !panelSolicitudes.value?.hayPendiente
})
function pedirCancelar() {
  const algoEntregado = (orden.value?.items ?? []).some(i => Number(i.cantidad_entregada) > 0)
  solicitudPago.value = {
    cancelacion: true,
    cambios: [{ label: algoEntregado ? 'Cancelar lo que falta (ya se entregó una parte)' : 'Cancelar la orden', antes: 'Activa', despues: 'Cancelada' }],
    pedido: { cancelar: true },
  }
}

async function guardarMedio() {
  if (!pagoCorrigiendo.value) return
  const monto = puedeCorregirMonto.value ? Number(montoNuevo.value) : Number(pagoCorrigiendo.value.monto)
  if (!(monto > 0)) {
    toast.error('El monto tiene que ser mayor a $0.')
    return
  }
  // Solo si el monto cambia: corregir el medio no se frena por cómo esté el saldo.
  if (Math.abs(monto - Number(pagoCorrigiendo.value.monto)) > 0.009 && monto > maximoDelPago.value + 0.01) {
    toast.error(`Con los demás pagos se pasaría del total de la orden: este pago puede ser hasta $${Math.round(maximoDelPago.value).toLocaleString('es-CO')}.`)
    return
  }
  guardandoMedio.value = true
  const datos = {
    monto,
    metodo:     medioNuevo.value,
    referencia: referenciaNueva.value || null,
  }
  try {
    // Un vendedor no cambia el monto ni el medio de un pago solo: va a
    // aprobación. La referencia sola sí la corrige directo (el servidor no la cuenta).
    if (correccionVaAAprobacion.value) {
      const pedido = { pago: { id: pagoCorrigiendo.value.id, ...datos } }
      const { data: rev } = await revisarCambiosDePlata(orden.value.id, pedido)
      if (rev.cambios?.length) {
        solicitudPago.value = { cambios: rev.cambios, pedido }
        pagoCorrigiendo.value = null
        return
      }
    }
    let resp
    try {
      resp = await editarPago(pagoCorrigiendo.value.id, datos)
    } catch (e) {
      // Pasarlo a tarjeta quita el descuento por efectivo: el servidor avisa
      // primero, y solo se sigue si quien corrige lo acepta.
      const riesgo = e.response?.status === 409 ? e.response.data?.descuento_en_riesgo : null
      if (!riesgo) throw e
      const pesos = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')
      if (!await confirmar(`${e.response.data.message}\n\nTotal actual: ${pesos(riesgo.valor_actual)} → sin descuento: ${pesos(riesgo.valor_sin_descuento)}.\n\n¿Corregir el pago de todas formas?`, { titulo: '¿Corregir el pago de todas formas?', boton: 'Corregir el pago', tono: 'aviso' })) return
      resp = await editarPago(pagoCorrigiendo.value.id, { ...datos, aceptar_perdida_descuento: true })
    }
    toast.success(resp?.data?.descuento_revertido
      ? 'Pago corregido. Se quitó el descuento por efectivo: el total de la orden subió.'
      : resp?.data?.descuento_devuelto
      ? 'Pago corregido. Volvió el descuento por efectivo: el total de la orden bajó.'
      : 'Pago corregido. La caja y el saldo se ajustan solos.')
    pagoCorrigiendo.value = null
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo corregir el pago.')
  } finally {
    guardandoMedio.value = false
  }
}

// Los descuentos propios de cada producto, sumados (sin lo devuelto).
const descuentoEnProductos = computed(() =>
  (orden.value?.items ?? [])
    .filter(i => !i.devuelto_en)
    .reduce((s, i) => s + (descuentoDelItem(i)?.total ?? 0), 0)
)

// Subtotal antes de descuentos: se reconstruye sumándolos de vuelta, porque lo
// que se guarda es el monto rebajado.
const subtotalBruto = computed(() => {
  if (!orden.value) return 0
  // Sin el flete: va encima de los productos, no es parte de lo rebajado.
  return Number(orden.value.valor_total || 0)
    + Number(orden.value.descuento_total || 0)
    + Number(orden.value.descuento_condicionado || 0)
    - Number(orden.value.costo_envio || 0)
})

// ¿Puede dar la orden por lista para entregar? El supervisor siempre; el
// vendedor con permiso de entregar, si es suya y de su tienda. Es el paso
// previo a "Entregar ahora" cuando lo fabricado ya llegó del almacén y
// nadie en el taller lo marcó.
const puedeMarcarLista = computed(() => {
  if (!orden.value) return false
  if (!['pendiente_anticipo', 'en_produccion'].includes(orden.value.estado)) return false
  if (orden.value.entrega?.completa) return false
  if (auth.isSupervisor) return true
  const yo = auth.usuario?.id
  const esMia = orden.value.vendedor_id === yo || orden.value.covendedor_id === yo
  return auth.puedeEntregar && esMia && orden.value.tienda_id === auth.usuario?.tienda_default_id
})
const marcandoLista = ref(false)

async function marcarListaParaEntrega() {
  if (!await confirmar('¿Ya está toda la mercancía de esta orden en la tienda? Quedará lista para entregar.', { boton: 'Sí, está lista', tono: 'normal' })) return
  marcandoLista.value = true
  try {
    await updateEstado(orden.value.id, 'listo_entrega')
    toast.success('Orden lista para entregar')
    await cargarOrden()
    // Y la hoja de entrega sale de una: es lo que se imprime para quien la lleva.
    descargarHojaEntrega()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo marcar')
  } finally {
    marcandoLista.value = false
  }
}

// "Lo recoge en la tienda" (usuario, 2026-11-28): el cliente queda de ir por
// él después. La orden sale de la cola del camión y se entrega desde aquí con
// "Entregar ahora". Si se puede prender lo dice el servidor
// (`recoge_en_tienda_no_se_puede`: null = sí; si no, el motivo).
const ESTADOS_ENTREGABLES = ['pendiente_anticipo', 'en_produccion', 'listo_entrega']
const puedeOfrecerRecoger = computed(() =>
  orden.value?.puede_editar && !orden.value?.recoge_en_tienda
  && ESTADOS_ENTREGABLES.includes(orden.value?.estado)
  && !orden.value?.recoge_en_tienda_no_se_puede
)
const cambiandoRecoge = ref(false)
// Se deshace con el mismo botón: no hace falta confirmar (confirm() es solo
// para borrar o descartar).
async function cambiarRecogeEnTienda(recoge) {
  cambiandoRecoge.value = true
  try {
    await marcarRecogeEnTienda(orden.value.id, recoge)
    toast.success(recoge ? 'Lo recoge en la tienda' : 'Vuelve a la cola de despacho')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo cambiar')
  } finally {
    cambiandoRecoge.value = false
  }
}

// Lo contrario: desmarcarla. El cliente cambió de opinión con el mueble ya
// apartado y listo, y la orden hay que poder editarla otra vez. El servidor
// decide si vuelve a "en espera" o a "en producción" según lo que tenga en
// el taller; desde aquí solo se pide desmarcar.
const devolviendoAEspera = ref(false)

async function devolverAEspera() {
  // Devolver a espera solo cambia el estado: lo que ya se entregó sigue
  // entregado. Se avisa, porque es fácil creer que también lo deshace (pasó:
  // quedó "En espera" con "Entrega parcial 2/5").
  const yaEntregados = Number(orden.value?.entrega?.entregados) || 0
  const aviso = yaEntregados > 0
    ? `\n\nOjo: ya se entregaron ${yaEntregados} de ${orden.value.entrega.total} productos, y eso NO se deshace al volver a espera. `
      + 'Si esa entrega fue un error, usa "Deshacer esta entrega" en Entregas realizadas.'
    : ''
  if (!await confirmar(`¿Devolver esta orden a espera? Dejará de estar lista para entregar y se podrá editar de nuevo.${aviso}`, { boton: 'Devolver a espera', tono: 'aviso' })) return
  devolviendoAEspera.value = true
  try {
    await updateEstado(orden.value.id, 'pendiente_anticipo')
    toast.success('La orden volvió a espera. Ya puedes editarla.')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo devolver a espera')
  } finally {
    devolviendoAEspera.value = false
  }
}

const puedeCambiarEstado = computed(() => {
  if (!orden.value) return false
  if (!auth.isSupervisor) return false
  // Lista para entregar: solo se puede cancelar, y solo si nadie la está
  // despachando (usuario, 2026-11-17: se entregó una parte y lo que falta
  // está en la tienda; antes había que devolverla a espera primero).
  if (orden.value.estado === 'listo_entrega') return !despachoActivo.value && !miEntregaDirectaPendiente.value
  if (['entregado', 'cancelado', 'en_camino'].includes(orden.value.estado)) return false
  // Con ítems personalizados el avance lo lleva Producción, pero cancelar la
  // venta es decisión de la orden: antes se escondía todo el selector y no
  // había forma de anular una orden con algo en el taller.
  return true
})

// "Tiene algo en el taller": personalizados y el de stock que se manda a
// cambiar de tela. Manda sobre el estado (lo avanza Producción) y habilita
// la consulta de costo.
const tienePersonalizados = computed(() =>
  orden.value?.items?.some(i => i.es_personalizado || i.retapizar) ?? false
)

const esBorrador = computed(() => orden.value?.estado === 'borrador')

/** Borrador que se canceló: sin consecutivo, sin serie y sin un peso cobrado. */
const esBorradorCancelado = computed(() =>
  orden.value?.estado === 'cancelado'
  && !orden.value?.numero_orden
  && !orden.value?.serie
  && !orden.value?.cotizacion_numero
  && !(orden.value?.pagos ?? []).length
)

const puedeRegistrarPago = computed(() => {
  if (!orden.value) return false
  // 'entregado' se permite para cobrar el saldo residual de una venta directa.
  if (['cancelado', 'borrador'].includes(orden.value.estado)) return false
  if (orden.value.saldo_pendiente <= 0) return false
  if (!auth.isSupervisor && !esParteDeLaOrden('puede_cobrar')) return false
  return true
})

const opcionesNuevoEstado = computed(() => {
  if (!orden.value) return []
  const deLaTabla = Array.isArray(orden.value.estados_a_mano)
    ? orden.value.estados_a_mano
    : (transicionesValidas[orden.value.estado] ?? [])
  return deLaTabla
    .filter((e) => {
      // Desmarcar una orden lista va por su propio botón ("Devolver a espera").
      if (orden.value.estado === 'listo_entrega' && e !== 'cancelado') return false
      // Con algo en el taller, el avance lo marca Producción; desde aquí
      // solo se cancela la venta.
      if (tienePersonalizados.value && e !== 'cancelado') return false
      if (e === 'en_produccion' && !tienePersonalizados.value) return false
      // Entregar ya no es cambiar un estado: es una entrega —con quién, qué
      // y cuándo— y va por "Entregar ahora", que deja todo eso escrito.
      if (e === 'entregado') return false
      return true
    })
    .map((e) => ({ value: e, label: estadosLabel[e] ?? e }))
})

function fmtFechaCorta(f) {
  if (!f) return ''
  return new Date(String(f).substring(0, 10) + 'T00:00:00')
    .toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' })
}

// ── Fuera del pool ──────────────────────────────────────────────────────────
// Una orden que no suma a la meta ni al pool de su tienda y no paga comisión.
// Dueño, 2026-10-23: en Norte las ventas de Jessica ya se le pagaron aparte y
// las FV2 de Margarita no son del equipo. La pone un supervisor con acceso a
// comisiones, con el motivo; la orden sigue siendo venta para todo lo demás.
const puedeMarcarPool = computed(() =>
  auth.isSupervisor && auth.tieneAccesoComisiones && orden.value
  && !['borrador', 'cotizacion', 'pendiente_cotizacion'].includes(orden.value.estado))
const formPool = ref(false)
const motivoPool = ref('')
const guardandoPool = ref(false)

async function cambiarFueraDelPool(fuera) {
  if (fuera && !motivoPool.value.trim()) return toast.error('Escribe el motivo')
  guardandoPool.value = true
  try {
    await api.patch(`/comisiones/ordenes/${orden.value.id}/fuera-del-pool`, { fuera, motivo: fuera ? motivoPool.value.trim() : null })
    orden.value.fuera_del_pool = fuera
    orden.value.fuera_del_pool_motivo = fuera ? motivoPool.value.trim() : null
    orden.value.fuera_del_pool_at = fuera ? new Date().toISOString() : null
    formPool.value = false
    motivoPool.value = ''
    toast.success(fuera
      ? 'Listo: esta orden ya no suma al pool. Las bonificaciones se recalculan en unos minutos.'
      : 'Listo: la orden vuelve a sumar al pool. Las bonificaciones se recalculan en unos minutos.', 6000)
  } catch (e) {
    toast.error(e.response?.data?.message || 'No se pudo guardar')
  } finally {
    guardandoPool.value = false
  }
}

async function cargarOrden() {
  loading.value = true
  error.value = ''
  noExiste.value = null
  try {
    const { data } = await getOrden(route.params.id)
    orden.value = data
    nuevoEstado.value = ''
    estadoError.value = ''
    const edicion = {}
    for (const item of data.items ?? []) {
      edicion[item.id] = item.fecha_entrega_prom
        ? String(item.fecha_entrega_prom).substring(0, 10)
        : ''
    }
    fechasEdicion.value = edicion

    // Antes solo se pedía con la orden lista o entregada. Con entregas por
    // producto una orden en producción puede tener ya una entrega hecha (el
    // reloj) y otra abierta (el mueble): sin esto no se veía ni "Continuar
    // entrega" ni el rastro de lo que ya se llevó.
    if (!['borrador', 'pendiente_cotizacion', 'cancelado'].includes(data.estado)) {
      cargarDespachoEntrega(data.id)
      cargarEntregas(data.id)
    }

    // Una orden puede tener devoluciones ya resueltas aunque hoy figure
    // entregada o cancelada, así que se piden siempre.
    // Sin esperarlas: la orden ya se puede mostrar (era una vuelta más al
    // servidor con la pantalla en blanco).
    cargarDevoluciones(data.id)
    cargarGarantias(data.id)
  } catch (e) {
    if (e.response?.status === 404) {
      noExiste.value = {
        mensaje:   e.response?.data?.message ?? 'Esta orden ya no existe.',
        eliminada: !!e.response?.data?.eliminada,
      }
    } else if (e.response?.status === 403) {
      error.value = 'Esta orden no es de tu tienda ni la vendiste tú, así que no la puedes abrir.'
    } else {
      error.value = e.response?.data?.message ?? 'No se pudo cargar la orden. Revisa la conexión e inténtalo otra vez.'
    }
  } finally {
    loading.value = false
  }

  // Cargar consulta activa después de mostrar la orden (no bloquea el spinner)
  if (orden.value?.items?.some(i => i.es_personalizado || i.retapizar)) {
    cargandoConsulta.value = true
    try {
      const r = await getConsultas()
      consultaActiva.value = (r.data ?? []).find(c => c.orden_id === orden.value.id) ?? null
    } catch {
      consultaActiva.value = null
    } finally {
      cargandoConsulta.value = false
    }
  }
}

async function cargarDevoluciones(ordenId) {
  try {
    const { data } = await getDevoluciones({ orden_id: ordenId })
    devoluciones.value = data
  } catch {
    devoluciones.value = []
  }
}

async function cargarDespachoEntrega(ordenId) {
  try {
    cargandoDespacho.value = true
    const { data } = await despachoPorOrden(ordenId)
    despachoEntrega.value = data
  } catch {
    despachoEntrega.value = null
  } finally {
    cargandoDespacho.value = false
  }
}

// ── Historial de entregas ─────────────────────────────────────────────────────
// Una orden entregada por partes tiene varias entregas, cada una con su acta,
// sus fotos y lo que llevó. "Pruebas de entrega" muestra solo la última; esto
// cuenta todas, y es lo que se ve mientras la orden todavía no está completa.
const entregas = ref([])

async function cargarEntregas(ordenId) {
  try {
    const { data } = await entregasDeOrden(ordenId)
    entregas.value = Array.isArray(data) ? data : []
  } catch {
    entregas.value = []
  }
}

// Se muestra cuando "Pruebas de entrega" no alcanza a contar la historia: la
// orden sigue abierta con algo ya entregado, o hubo más de una entrega.
const historialEntregasVisible = computed(() =>
  entregas.value.length > 0 && (orden.value?.estado !== 'entregado' || entregas.value.length > 1
    // Y siempre que haya una que se pueda deshacer: ahí está el botón.
    || entregas.value.some(e => e.puede_deshacer))
)

/**
 * Deshacer una entrega hecha por error ("entregué la orden que no era"):
 * parcial o completa. Lo entregado vuelve al inventario y la orden queda por
 * entregar. El cobro que se haya registrado en esa entrega NO se borra: si
 * también fue un error, se corrige en Pagos (el servidor avisa cuánto fue).
 */
const deshaciendoEntrega = ref(null)
async function deshacerEntregaDe(e) {
  if (deshaciendoEntrega.value) return
  const que = e.llevo_todo ? 'la orden completa' : e.entregados.map(l => `${l.nombre} ×${l.cantidad}`).join(', ')
  const motivo = prompt(
    `¿Deshacer esta entrega (${que})?\n\nLo entregado vuelve al inventario y la orden queda por entregar.\n\nEscribe por qué:`,
  )
  if (motivo === null) return
  if (motivo.trim().length < 3) { toast.error('Escribe por qué se deshace la entrega.'); return }

  deshaciendoEntrega.value = e.id
  try {
    const { data } = await deshacerEntregaApi(e.id, motivo.trim())
    toast.success(data.message ?? 'Entrega deshecha.')
    if (data.aviso) toast.info(data.aviso, 9000)
    await cargarOrden()
  } catch (err) {
    toast.error(err.response?.data?.message ?? 'No se pudo deshacer la entrega.')
  } finally {
    deshaciendoEntrega.value = null
  }
}

const descargandoActaDe = ref(null)
async function descargarActaDe(entrega) {
  if (descargandoActaDe.value) return
  descargandoActaDe.value = entrega.id
  try {
    await abrirPdf(() => descargarActaEntrega(orden.value.id, entrega.id),
      'El navegador bloqueó la ventana del PDF. Permite las ventanas emergentes.')
  } catch {
    toast.error('No se pudo generar el acta.')
  } finally {
    descargandoActaDe.value = null
  }
}

// ── Revertir una entrega marcada por error ──────────────────────────────────
// Devuelve el producto al inventario. No aplica a las que entregó un conductor:
// esas tienen acta firmada y se corrigen desde Despacho.
const revirtiendo   = ref(false)
const motivoRevertir = ref('')
const showRevertir  = ref(false)

async function doRevertirEntrega() {
  if (motivoRevertir.value.trim().length < 3) {
    toast.error('Escribe por qué se revierte.')
    return
  }
  revirtiendo.value = true
  try {
    await revertirEntrega(orden.value.id, motivoRevertir.value.trim())
    showRevertir.value = false
    motivoRevertir.value = ''
    await cargarOrden()
    toast.success('Entrega revertida. El producto volvió al inventario.')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo revertir la entrega.')
  } finally {
    revirtiendo.value = false
  }
}

// ── Cambiar un producto ya entregado ─────────────────────────────────────────
// La señora recibio el sofa y despues dice que no le sirvio (no se daño: eso
// es garantia). Lo devuelve y en el mismo paso se escoge el reemplazo —del
// catalogo, para fabricar o un diseño especial—. Lo que ya pago queda a su
// favor; si lo nuevo vale mas, la venta sube. Todo en CambioProductoModal.
const showCambio = ref(false)

// Lo que sigue vivo en la orden (tambien es la lista de items de la pantalla).
const itemsCambiables = computed(() =>
  (orden.value?.items ?? []).filter(i => !i.devuelto_en)
)

// ¿Tiene algo en la casa que pueda devolver? En una orden entregada, todo; en
// una entregada en parte, lo que ya se le llevo. Con un camion andando o en
// estados que no son venta, no.
const ESTADOS_CAMBIO = ['entregado', 'listo_entrega', 'en_produccion', 'pendiente_anticipo']
// Recibir o reprogramar lo que falta traer de la casa del cliente: quien
// despacha, quien maneja el taller o un supervisor (lo valida el servidor).
const puedeRecoger = computed(() => auth.isSupervisor || auth.puedeDespacho || auth.gestionaProduccion)

const puedeCambiarProducto = computed(() => {
  const o = orden.value
  if (!o || !ESTADOS_CAMBIO.includes(o.estado)) return false
  return itemsCambiables.value.some(i =>
    o.estado === 'entregado' || (Number(i.cantidad_entregada) || 0) > 0)
})

async function onCambioHecho(r) {
  showCambio.value = false
  await cargarOrden()
  // El cambio quedó pero el pago no entró: de una a registrarlo.
  if (r?.pagoFallido) showPagoModal.value = true
}

// Lo que se le olvidó al vendedor en una orden ya entregada: entra ya
// entregado y la orden sube. Solo super admin (ver AgregarEntregadoModal).
const showAgregarEntregado = ref(false)
const puedeAgregarEntregado = computed(() =>
  !!auth.usuario?.es_super_admin && orden.value?.estado === 'entregado')

async function onAgregadoEntregado() {
  showAgregarEntregado.value = false
  await cargarOrden()
}

async function cambiarEstado() {
  if (!nuevoEstado.value) return

  // Marcar entregado descuenta inventario y cierra la orden. Si además queda
  // saldo, significa que se lo llevaron debiendo: vale confirmarlo.
  if (nuevoEstado.value === 'entregado') {
    const saldo = Number(orden.value?.saldo_pendiente) || 0
    const aviso = saldo > 0
      ? `Esta orden queda con un saldo de $${saldo.toLocaleString('es-CO')}.\n\n`
        + '¿El cliente ya se llevó el producto? Se descuenta del inventario y la orden se cierra.'
      : '¿El cliente ya se llevó el producto? Se descuenta del inventario y la orden se cierra.'
    if (!await confirmar(aviso, { titulo: '¿Marcar como entregada?', boton: 'Marcar entregada', tono: 'aviso' })) return
  }

  // Cancelar tiene su propia ventana: hay que decidir qué pasa con el número.
  if (nuevoEstado.value === 'cancelado') {
    await abrirCancelar()
    return
  }

  changingEstado.value = true
  try {
    await updateEstado(orden.value.id, nuevoEstado.value)
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al cambiar el estado.')
  } finally {
    changingEstado.value = false
  }
}

// ── Cancelar (anular) la orden ───────────────────────────────────────────────
// Dos formas: dejar el número quemado (queda el hueco, como una factura
// anulada en el talonario) o soltarlo y correr las siguientes para que no
// quede hueco —para cuando se subió la misma venta dos veces—.
const showCancelar     = ref(false)
const cancelarPreview  = ref(null)   // { referencia, tiene_numero, corridas, ya_entregadas }
const cancelarModo     = ref('hueco') // 'hueco' | 'correr'
const cargandoCancelar = ref(false)

async function abrirCancelar() {
  cancelarModo.value    = 'hueco'
  cancelarPreview.value = null
  showCancelar.value    = true
  cargandoCancelar.value = true
  try {
    const { data } = await previsualizarAnulacion(orden.value.id)
    cancelarPreview.value = data
  } catch (e) {
    // Sin vista previa igual se puede cancelar dejando el hueco.
    cancelarPreview.value = { referencia: orden.value.referencia, tiene_numero: false, corridas: [], ya_entregadas: 0 }
  } finally {
    cargandoCancelar.value = false
  }
}

async function confirmarCancelar() {
  changingEstado.value = true
  try {
    const correr = cancelarModo.value === 'correr' && cancelarPreview.value?.tiene_numero && !cancelarPreview.value?.lo_que_falta
    const { data } = await updateEstado(orden.value.id, 'cancelado', { correr_numeracion: correr })
    showCancelar.value = false
    nuevoEstado.value  = ''
    const n = data?.corridas?.length ?? 0
    toast.success(data?.cancelado_lo_que_faltaba
      ? (data.mensaje || 'Se canceló lo que faltaba. La orden queda entregada.')
      : correr
        ? (n ? `Orden anulada. Se corrieron ${n} orden(es) para cerrar el hueco.` : 'Orden anulada.')
        : 'Orden cancelada. Su número queda anulado.')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al cancelar la orden.')
  } finally {
    changingEstado.value = false
  }
}

// ── Devolver plata (solo supervisor) ───────────────────────────────────────
// Lo que el cliente tiene pagado de más (o todo, si la orden se canceló).
// Queda como pago negativo: en efectivo baja la caja de la tienda.
const showDevolverPlata = ref(false)
const dpMonto      = ref(0)
const dpMetodo     = ref('efectivo')
const dpReferencia = ref('')
const dpMotivo     = ref('')
const dpCaja       = ref(null)   // de qué caja sale el efectivo
const dpGuardando  = ref(false)

function abrirDevolverPlata() {
  dpMonto.value      = Number(orden.value?.saldo_a_favor) || 0
  dpMetodo.value     = 'efectivo'
  dpReferencia.value = ''
  dpCaja.value       = orden.value?.tienda_id ?? null
  dpMotivo.value     = orden.value?.estado === 'cancelado' ? 'Orden cancelada' : ''
  showDevolverPlata.value = true
}

async function confirmarDevolverPlata() {
  dpGuardando.value = true
  try {
    const { data } = await devolverPlataApi(orden.value.id, {
      monto: Number(dpMonto.value) || 0,
      metodo: dpMetodo.value,
      referencia: dpMetodo.value !== 'efectivo' ? (dpReferencia.value.trim() || null) : null,
      motivo: dpMotivo.value.trim(),
      caja_tienda_id: dpMetodo.value === 'efectivo' ? dpCaja.value : null,
    })
    showDevolverPlata.value = false
    toast.success(data?.message || 'Listo')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo registrar.')
  } finally {
    dpGuardando.value = false
  }
}

// ── Abonar el saldo a favor a otra orden (2026-12-22 y 2026-12-30) ─────────
// A otra orden que todavía deba: del mismo cliente (quien puede cobrar esta
// orden) o de otra persona, buscándola (supervisor: "si la esposa compró,
// podría abonar ese dinero a esa orden"). Son dos pagos enlazados sin medio de pago: no toca ninguna caja (antes se hacía con
// "Devolver plata" en efectivo y la caja bajaba sin que saliera plata).
const showPasarSaldo  = ref(false)
const psCargando      = ref(false)
const psGuardando     = ref(false)
const psOrdenes       = ref([])
const psDestino       = ref('')
const psMonto         = ref(0)
const psMotivo        = ref('')
const psElegida       = computed(() => psOrdenes.value.find(o => String(o.id) === String(psDestino.value)) || null)
const psTope          = computed(() => Math.min(Number(orden.value?.saldo_a_favor) || 0, Number(psElegida.value?.debe) || 0))
const psOpciones      = computed(() => psOrdenes.value.map(o => ({
  id: o.id,
  nombre: o.referencia,
  detalle: `${o.mismo_cliente === false && o.cliente ? o.cliente + ' · ' : ''}Debe ${pesos(o.debe)} de ${pesos(o.valor_total)}${o.fecha ? ' · ' + new Date(o.fecha).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' }) : ''}`,
  chip: estadosLabel[o.estado] ?? String(o.estado || '').replace(/_/g, ' '),
  buscar: o.referencia,
})))
const psDeOtros       = computed(() => auth.puede('saldo_a_favor.aplicar', auth.isSupervisor))
const puedePasarSaldo = computed(() => psDeOtros.value || esParteDeLaOrden('puede_cobrar'))
const psDeQuien       = ref('mismo')   // 'mismo' | 'otro'
const psTexto         = ref('')
const psBusco         = ref(false)
let psEspera, psPedido = 0
// Al cambiar de pestaña o al escribir se pide otra vez; una respuesta vieja no pisa la nueva.
watch([psDeQuien, psTexto], () => {
  if (!showPasarSaldo.value) return
  clearTimeout(psEspera)
  psPedido++
  psDestino.value = ''
  psOrdenes.value = []
  psBusco.value   = false
  psCargando.value = false
  if (psDeQuien.value === 'mismo') return cargarDestinos()
  const q = psTexto.value.trim()
  if (q.length < 2) return
  psCargando.value = true
  psEspera = setTimeout(() => cargarDestinos(q), 350)
})
const pesos = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')

watch(psDestino, () => { psMonto.value = psTope.value })

async function abrirPasarSaldo() {
  psDestino.value = ''
  psMonto.value   = 0
  psMotivo.value  = ''
  psOrdenes.value = []
  psDeQuien.value = 'mismo'
  psTexto.value   = ''
  showPasarSaldo.value = true
  await cargarDestinos()
}

async function cargarDestinos(q = '') {
  const n = ++psPedido
  psCargando.value = true
  try {
    const { data } = await destinosSaldoAFavor(orden.value.id, q)
    if (n !== psPedido) return
    psOrdenes.value = data?.ordenes ?? []
    psBusco.value   = true
    if (!q && psOrdenes.value.length === 1) psDestino.value = psOrdenes.value[0].id
  } catch (e) {
    if (n === psPedido) toast.error(e.response?.data?.message ?? 'No se pudieron traer las órdenes.')
  } finally {
    if (n === psPedido) psCargando.value = false
  }
}

// Al quitar un producto o cancelar queda plata a favor: se avisa ahí mismo, que
// es cuando hay que decidir qué se hace con ella (usuario, 2026-12-30).
let favorDeAntes = null
watch(() => [orden.value?.id, Number(orden.value?.saldo_a_favor) || 0], ([id, favor]) => {
  if (!id) return
  if (favorDeAntes?.id === id && favorDeAntes.favor <= 0 && favor > 0 && puedePasarSaldo.value) {
    toast.info(`Al cliente le quedaron ${pesos(favor)} a favor. Arriba escoges qué hacer con esa plata.`, 7000)
  }
  favorDeAntes = { id, favor }
})

async function confirmarPasarSaldo() {
  psGuardando.value = true
  try {
    const { data } = await aplicarSaldoAFavor(orden.value.id, {
      destino_id: psDestino.value,
      monto: Number(psMonto.value) || 0,
      motivo: psMotivo.value.trim() || null,
    })
    showPasarSaldo.value = false
    toast.success(data?.message || 'Listo')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo pasar el saldo.')
  } finally {
    psGuardando.value = false
  }
}

// ── Eliminar la orden (solo supervisor) ─────────────────────────────────────
// Para la venta que se subió dos veces, la de prueba, la del cliente
// equivocado. Hace lo mismo que cancelar y además la borra; con el número se
// escoge igual que al anular. Queda constancia con el motivo.
const showEliminar     = ref(false)
const eliminarPreview  = ref(null)   // { referencia, tiene_numero, corridas, ya_entregadas, bloqueos, avisos }
const eliminarModo     = ref('hueco') // 'hueco' | 'correr'
const eliminarMotivo   = ref('')
const eliminarDevolver = ref(true)   // lo ya entregado vuelve a la bodega
const cargandoEliminar = ref(false)
const eliminando       = ref(false)

const puedeEliminarOrden = computed(() =>
  auth.isSupervisor && orden.value && !['borrador', 'cotizacion'].includes(orden.value.estado)
)

async function abrirEliminar() {
  eliminarModo.value    = 'hueco'
  eliminarMotivo.value  = ''
  eliminarDevolver.value = true
  eliminarPreview.value = null
  showEliminar.value    = true
  cargandoEliminar.value = true
  try {
    const { data } = await previsualizarEliminacion(orden.value.id)
    eliminarPreview.value = data
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo revisar la orden.')
    showEliminar.value = false
  } finally {
    cargandoEliminar.value = false
  }
}

async function confirmarEliminar() {
  if (eliminarMotivo.value.trim().length < 5) {
    toast.error('Escribe por qué se elimina (mínimo 5 letras).')
    return
  }
  eliminando.value = true
  try {
    const correr = eliminarModo.value === 'correr' && eliminarPreview.value?.tiene_numero
    const { data } = await eliminarOrdenApi(orden.value.id, {
      motivo: eliminarMotivo.value.trim(),
      correr_numeracion: correr,
      devolver_entregado: eliminarDevolver.value,
    })
    showEliminar.value = false
    toast.success(data?.message ?? 'Orden eliminada.')
    router.push({ name: 'ordenes' })
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo eliminar la orden.')
  } finally {
    eliminando.value = false
  }
}

// Un borrador no se cancela: se descarta. Nunca fue una venta, así que dejarlo
// como "cancelado" en la lista solo ensucia. El backend libera lo reservado.
const descartandoBorrador = ref(false)
const showDescartarBorrador = ref(false)

async function descartarBorrador() {
  descartandoBorrador.value = true
  try {
    await eliminarBorradorApi(orden.value.id)
    showDescartarBorrador.value = false
    toast.success('Borrador descartado. Los productos volvieron al inventario.')
    router.push({ name: 'ordenes' })
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo descartar el borrador')
  } finally {
    descartandoBorrador.value = false
  }
}

function onPagoRegistrado() {
  cargarOrden()
}

function onOrdenEditada(ordenActualizada) {
  // Sin orden: se mandó un cambio de dinero a aprobación (lo demás ya se
  // guardó). Se recarga para ver lo guardado y la solicitud pendiente.
  if (!ordenActualizada) {
    cargarOrden()
    cargarSolicitudes()
    return
  }
  orden.value = ordenActualizada
}

// Etiquetas legibles para claves de specs_personalizacion que no vienen de un
// campo con `label` propio (ej. objetos guardados antes de tener template).
const ETIQUETAS_SPEC = {
  marca: 'Marca', tela: 'Tela', color: 'Color', medidas: 'Medidas',
  acabado: 'Acabado', descripcion: 'Descripción', notas: 'Notas',
  material: 'Material', material_base: 'Base', material_cubierta: 'Cubierta', color_material: 'Color/acabado',
  largo_cm: 'Largo', ancho_cm: 'Ancho', alto_cm: 'Alto',
  variante_marca: 'Marca', variante_color: 'Color', tela_original: 'Tela actual',
  trabajo: 'Trabajo en fábrica',
}

function formatCambioVal(val) {
  if (val === null || val === undefined || val === '') return '—'
  if (typeof val === 'object') {
    const parts = Object.entries(val)
      .filter(([, v]) => v !== null && v !== undefined && v !== '')
      .map(([k, v]) => {
        const label = ETIQUETAS_SPEC[k] ?? k
        return `${label}: ${v}`
      })
    return parts.length ? parts.join(' · ') : '—'
  }
  // El backend guarda el valor del cambio como texto decimal ("1580000.00"),
  // así que la rama de abajo era la que se ejecutaba de verdad y el historial
  // decía "1580000.00 → 1750000.00". Si lo que llega es un número —venga como
  // número o como texto— se puntúa y se redondea; lo que no lo sea (una nota,
  // una fecha) se deja tal cual.
  const n = typeof val === 'number' ? val
          : (/^-?\d+(\.\d+)?$/.test(String(val).trim()) ? Number(val) : null)

  if (n !== null) return new Intl.NumberFormat('es-CO', { maximumFractionDigits: 0 }).format(Math.round(n))

  return String(val)
}

/** ¿El cambio es entre dos objetos de especificaciones? */
function esCambioDeObjeto(cambio) {
  const esObj = v => v && typeof v === 'object' && !Array.isArray(v)
  return esObj(cambio.antes) || esObj(cambio.despues)
}

/**
 * De un cambio de especificaciones saca SOLO los campos que cambiaron.
 *
 * Antes se pintaba el objeto completo de los dos lados: corregir una palabra
 * en las notas mostraba el párrafo entero repetido, y no había forma de ver
 * qué se había tocado.
 */
function detalleCambio(cambio) {
  if (!esCambioDeObjeto(cambio)) return []

  const antes   = cambio.antes   ?? {}
  const despues = cambio.despues ?? {}
  const vacio   = v => v === null || v === undefined || v === ''
  const texto   = v => (vacio(v) ? '—' : String(v))

  return [...new Set([...Object.keys(antes), ...Object.keys(despues)])]
    .filter(k => texto(antes[k]) !== texto(despues[k]))
    .map(k => {
      const a = texto(antes[k])
      const d = texto(despues[k])
      return {
        label: ETIQUETAS_SPEC[k] ?? k,
        antes: a,
        despues: d,
        // Los textos largos (notas) van uno debajo del otro; en la misma línea
        // no se alcanza a leer dónde está la diferencia.
        largo: a.length > 45 || d.length > 45,
      }
    })
}

// Lista de specs a mostrar en la tarjeta del ítem, según el template de su
// categoría (mismo que usa NuevaOrdenView al crear) — no un esquema fijo.
function specsResumen(item) {
  const specs = item?.specs_personalizacion
  if (!specs) return []
  const nombre   = item.producto?.nombre || item.nombre_custom
  const cat      = item.producto?.categoria || item.categoria_custom
  const template = SPECS_TEMPLATES[resolverCategoria(nombre, cat)] ?? SPECS_TEMPLATES['generico']
  const vistos   = new Set()
  const partes   = []

  for (const campo of template.campos) {
    const val = specs[campo.key]
    if (val === null || val === undefined || val === '') continue
    vistos.add(campo.key)
    // Sin unidad: el valor guardado no siempre está en la unidad del template
    // (a veces se digita en metros aunque el campo se llame "_cm").
    partes.push({ label: campo.label, value: val })
  }
  // Campos guardados que no están en el template de esta categoría
  // (ej. specs de una variante distinta, o guardadas antes de tener template).
  for (const [key, val] of Object.entries(specs)) {
    if (vistos.has(key) || key === 'notas') continue
    if (val === null || val === undefined || val === '') continue
    partes.push({ label: ETIQUETAS_SPEC[key] ?? key, value: val })
  }
  if (specs.notas) partes.push({ label: 'Notas', value: specs.notas })
  return partes
}

// Nombre de la tienda de la que se descuenta el stock de un ítem de inventario.
// Se muestra como "Inventario {tienda}" (ej. "Inventario Decasa Vía Edén").
// Aplica a productos de catálogo y a personalizados que se llevan una unidad
// física de la tienda (usa_stock_tienda). Los personalizados a producción no.
function origenInventario(item) {
  if (item.es_personalizado && !item.usa_stock_tienda) return null
  return item.tienda_origen?.nombre ?? orden.value?.tienda?.nombre ?? null
}

// El PDF lo arma el servidor y puede tardar varios segundos. Sin aviso, el
// usuario vuelve a tocar y se generan dos.
const descargandoPdf  = ref(false)
const descargandoActa = ref(false)
const descargandoHojaEntrega = ref(false)

/** Abre en otra pestaña el PDF que devuelva `pedir()`. */
async function abrirPdf(pedir, errorMsg) {
  const response = await pedir()
  const blob = new Blob([response.data], { type: 'application/pdf' })
  const url  = window.URL.createObjectURL(blob)
  const win  = window.open(url, '_blank')
  if (!win) toast.error(errorMsg)
  setTimeout(() => window.URL.revokeObjectURL(url), 10000)
}

// La hoja que se lleva quien entrega (la de siempre, a mano): lo que va,
// total, abonos y lo que se cobra contra entrega.
//
// Se pasa el despacho que la tiene tomada —la ruta del conductor o la
// entrega directa abierta—: la hoja sale con lo que se CARGÓ en ese viaje,
// no con todo lo que falta. Sin despacho activo, lista lo pendiente.
//
// Primero se ve (OrdenEntregaVistaPrevia) y desde ahí se descarga: sin
// despacho activo la hoja lleva solo lo que ya está listo, y en una parcial
// conviene ver qué va antes de imprimir. Además el PDF ya no se abre en otra
// ventana después de esperar al servidor (el celular la bloqueaba).
const hojaEntregaAbierta = ref(false)
function descargarHojaEntrega() {
  hojaEntregaAbierta.value = true
}

async function descargarPdf() {
  if (descargandoPdf.value) return
  descargandoPdf.value = true
  try {
    const response = await descargarPdfOrden(orden.value.id)
    const blob = new Blob([response.data], { type: 'application/pdf' })
    const url = window.URL.createObjectURL(blob)
    window.open(url, '_blank')
    setTimeout(() => window.URL.revokeObjectURL(url), 5000)
  } catch (e) {
    error.value = 'Error al descargar el PDF.'
  } finally {
    descargandoPdf.value = false
  }
}

// La orden como imagen: a los grupos de comprobantes de WhatsApp se mandan
// fotos, no PDFs. Es la misma hoja del PDF, dibujada en el celular.
const generandoImagen = ref(false)
const imagenOrden     = ref(null) // { blob, url, nombre, compartible }

async function generarImagen() {
  if (generandoImagen.value) return
  generandoImagen.value = true
  try {
    const response = await descargarPdfOrden(orden.value.id)
    const blob = await pdfAImagen(new Blob([response.data], { type: 'application/pdf' }))
    const nombre = `orden-${orden.value.referencia ?? orden.value.id}.jpg`.replace(/[^\w.-]+/g, '-')
    cerrarImagen()
    imagenOrden.value = { blob, url: URL.createObjectURL(blob), nombre, compartible: sePuedeCompartir(blob, nombre) }
  } catch {
    toast.error('No se pudo generar la imagen de la orden.')
  } finally {
    generandoImagen.value = false
  }
}

async function compartirImagenOrden() {
  const img = imagenOrden.value
  if (!img) return
  try {
    if (await compartirImagen(img.blob, img.nombre)) cerrarImagen()
  } catch {
    // El navegador no dejó compartir: que se quede con la imagen igual.
    descargarImagen(img.blob, img.nombre)
    toast.info('Se descargó la imagen. Envíala desde la galería.')
  }
}

function descargarImagenOrden() {
  const img = imagenOrden.value
  if (!img) return
  descargarImagen(img.blob, img.nombre)
  toast.success('Imagen descargada.')
}

function cerrarImagen() {
  if (imagenOrden.value) URL.revokeObjectURL(imagenOrden.value.url)
  imagenOrden.value = null
}
onBeforeUnmount(cerrarImagen)

/**
 * El anexo firmado como imagen (pedido del dueño: "que se puedan descargar en
 * PDF o en imágenes"). Usa la misma vista previa que la imagen de la orden.
 */
const anexoImagenCargando = ref(false)
async function anexoComoImagen() {
  if (anexoImagenCargando.value) return
  anexoImagenCargando.value = true
  try {
    const res = await pdfAnexo(orden.value.anexo_garantia.id)
    const blob = await pdfAImagen(new Blob([res.data], { type: 'application/pdf' }))
    const nombre = `anexo-garantias-${orden.value.referencia ?? orden.value.id}.jpg`.replace(/[^\w.-]+/g, '-')
    cerrarImagen()
    imagenOrden.value = { blob, url: URL.createObjectURL(blob), nombre, compartible: sePuedeCompartir(blob, nombre), titulo: 'Anexo de garantías en imagen' }
  } catch {
    toast.error('No se pudo generar la imagen del anexo.')
  } finally {
    anexoImagenCargando.value = false
  }
}

/** El anexo de garantías firmado en el sistema, como PDF (con el n° de pedido). */
async function verAnexoGarantia() {
  try {
    const res = await pdfAnexo(orden.value.anexo_garantia.id)
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank')
  } catch {
    toast.error('No se pudo abrir el anexo.')
  }
}

async function descargarActa() {
  if (descargandoActa.value) return
  descargandoActa.value = true
  try {
    const response = await descargarActaEntrega(orden.value.id, despachoEntrega.value?.id)
    const blob = new Blob([response.data], { type: 'application/pdf' })
    const url = window.URL.createObjectURL(blob)
    window.open(url, '_blank')
    setTimeout(() => window.URL.revokeObjectURL(url), 5000)
  } catch (e) {
    toast.error('No se pudo descargar el acta de entrega.')
  } finally {
    descargandoActa.value = false
  }
}

function formatFecha(dateStr) {
  if (!dateStr) return '—'
  const d = new Date(String(dateStr).substring(0, 10) + 'T00:00:00')
  return d.toLocaleDateString('es-CO', { day: '2-digit', month: 'short', year: 'numeric' })
}

function formatDateTime(dateStr) {
  if (!dateStr) return '—'
  const d = new Date(dateStr)
  return d.toLocaleDateString('es-CO', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

const tipoPagoLabel = {
  anticipo: 'Anticipo',
  abono: 'Abono',
  saldo_final: 'Saldo final',
  // Pago negativo: la plata que se le devolvió por una garantía.
  reembolso: 'Reembolso (garantía)',
}
// Saldo a favor pasado entre dos órdenes: sale de una, entra a la otra.
const etiquetaPago = (p) => p.tipo === 'traslado_saldo'
  ? (Number(p.monto) < 0 ? 'Saldo pasado a otra orden' : 'Saldo a favor de otra orden')
  : (tipoPagoLabel[p.tipo] ?? p.tipo)

// ── Compartir ─────────────────────────────────────────────────────────────────

function whatsappLink() {
  const telefono = orden.value?.cliente?.telefono ?? ''
  // Limpiar dígitos y formatear para Colombia (+57)
  const digits = telefono.replace(/\D/g, '')
  const numero = digits.startsWith('57') ? digits : `57${digits}`

  const o = orden.value
  // Sin decimales: esto se le manda al cliente por WhatsApp y un
  // "$1.580.000,5" en el mensaje se ve como un error de la empresa.
  const enPesos   = (v) => new Intl.NumberFormat('es-CO', { maximumFractionDigits: 0 }).format(Math.round(Number(v) || 0))
  const total     = enPesos(o.valor_total)
  const anticipo  = enPesos(o.total_pagado)
  const saldo     = enPesos(o.saldo_pendiente)

  const productos = (o.items ?? [])
    .map(i => `  • ${i.producto?.nombre ?? i.nombre_custom ?? 'Producto personalizado'} x${i.cantidad}`)
    .join('\n')

  // El comienzo y el final se editan en Gestión → Documentos → Mensajes de
  // WhatsApp; lo del medio (productos y plata) lo arma siempre el sistema.
  const datos = {
    ...datosEmpresa(textosNegocio),
    cliente:    o.cliente?.nombre ?? '',
    asesor:     auth.usuario?.nombre ?? '',
    referencia: o.referencia ?? '#' + (o.numero_orden ?? o.id),
  }
  const despedida = rellenar(textosNegocio.mensajes.resumen_despedida, datos)

  // El anexo firmado va como enlace de descarga: un wa.me no lleva archivos
  // (usuario, 2026-12-04: "que por WhatsApp también se pueda mandar el anexo").
  const que = queMandar.value
  const enlaces = o.anexo_enlaces ?? {}
  const lineasAnexo = que === 'orden' || !enlaces.anexo ? [] : [
    `📄 *Anexo que firmaste:*`,
    enlaces.anexo,
    ...(enlaces.declaracion ? [``, `📐 *Declaración de diseños especiales:*`, enlaces.declaracion] : []),
  ]
  const lineasOrden = que === 'anexo' ? [] : [
    rellenar(textosNegocio.mensajes.resumen_productos ?? '', datos),
    productos,
    ``,
    `💰 *Total:* $${total} COP`,
    `✅ *Anticipo pagado:* $${anticipo} COP`,
    o.saldo_pendiente > 0 ? `💳 *Saldo pendiente:* $${saldo} COP` : `🎉 *¡Pedido totalmente pagado!*`,
  ]
  const mensaje = [
    rellenar(textosNegocio.mensajes.resumen_saludo, datos),
    ``,
    ...lineasOrden,
    ...(lineasOrden.length && lineasAnexo.length ? [``] : []),
    ...lineasAnexo,
    ...(despedida.trim() ? [``, despedida] : []),
  ].filter(l => l !== null).join('\n')

  return `https://wa.me/${numero}?text=${encodeURIComponent(mensaje)}`
}

async function abrirWhatsApp() {
  // El PDF de la orden se abre para que el vendedor lo adjunte; con "solo el
  // anexo" no hace falta (va el enlace en el mensaje).
  if (queMandar.value !== 'anexo') descargarPdf()
  // Abrir WhatsApp con mensaje pre-llenado
  window.open(whatsappLink(), '_blank')
}

async function enviarEmail(emailDestino = null) {
  enviandoEmail.value = true
  try {
    // Sin anexo firmado en el sistema no hay qué escoger: va la orden, como siempre.
    const documentos = puedeMandarAnexo.value ? queMandar.value : null
    const { data } = await reenviarCotizacion(orden.value.id, emailDestino, documentos)
    toast.success(data.message)
    mostrarEmailManual.value = false
    emailManual.value = ''
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al enviar el email.')
  } finally {
    enviandoEmail.value = false
  }
}

function descargarBoceto(url) {
  return descargarFoto(url, 'boceto')
}

async function guardarFechas() {
  guardandoFechas.value = true
  try {
    const items = Object.entries(fechasEdicion.value)
      .filter(([, fecha]) => fecha)
      .map(([id, fecha]) => ({ id: Number(id), fecha }))
    if (items.length === 0) {
      toast.error('Debes ingresar al menos una fecha.')
      guardandoFechas.value = false
      return
    }
    const { data } = await asignarFechasEntrega(orden.value.id, items)
    toast.success(data.message)
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al guardar las fechas.')
  } finally {
    guardandoFechas.value = false
  }
}

// Separado (usuario, 2026-12-11): el cliente pagó y todavía no dice para
// cuándo. Quita las fechas y la orden deja de salir atrasada.
async function marcarSeparado() {
  const ok = await confirmar(
    '¿Dejarla como separado? Se le quitan las fechas de entrega y no sale atrasada hasta que se le ponga una.',
    { boton: 'Dejar como separado', tono: 'normal' },
  )
  if (!ok) return
  guardandoFechas.value = true
  try {
    const { data } = await asignarFechasEntrega(orden.value.id, [], { separado: true })
    toast.success(data.message)
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo dejar como separado.')
  } finally {
    guardandoFechas.value = false
  }
}

// ── Facturación por pago ──────────────────────────────────────────────────────
const facturacionLoading = ref({}) // { [pagoId]: true/false }

async function doTomarFacturacion(pagoId) {
  facturacionLoading.value[pagoId] = true
  try {
    const { data } = await tomarFacturacion(pagoId)
    if (!data.tomado) {
      toast.error('Ya fue tomado por ' + (data.pago?.facturacion_tomada_por?.nombre ?? 'otro facturador'))
    }
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al tomar la facturación')
  } finally {
    facturacionLoading.value[pagoId] = false
  }
}

async function doMarcarFacturada(pagoId) {
  facturacionLoading.value[pagoId] = true
  try {
    await marcarFacturada(pagoId)
    toast.success('Factura marcada como hecha')
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al marcar la factura')
  } finally {
    facturacionLoading.value[pagoId] = false
  }
}

// ── Trazabilidad de producción ────────────────────────────────────────────────

const itemsConProduccion = computed(() =>
  (orden.value?.items ?? []).filter(i => (i.es_personalizado || i.retapizar) && i.produccion?.pasos?.length)
)

/**
 * Quiénes hicieron un paso, con sus horas y estrellas.
 *
 * Los pasos cerrados antes de que existieran los participantes sólo guardaron
 * una lista de nombres escritos a mano; se muestran igual, sin calificación,
 * para que una orden vieja no aparezca como si nadie la hubiera trabajado.
 */
function participantesDePaso(paso) {
  const reales = paso?.participantes ?? []
  if (reales.length) {
    return reales.map(p => ({
      nombre: p.usuario?.nombre ?? p.nombre ?? '—',
      calidad: p.calidad, horas: p.horas,
    }))
  }
  return (paso?.trabajadores ?? []).map(n => ({ nombre: n, calidad: null, horas: null }))
}

function horasDePaso(paso) {
  const con = (paso?.participantes ?? []).filter(p => p.horas != null)
  if (!con.length) return null
  return con.reduce((s, p) => s + Number(p.horas), 0)
}

/** Todo el que puso mano en la orden, sin repetir. */
const participantesDeLaOrden = computed(() => {
  const vistos = new Map()
  for (const item of itemsConProduccion.value) {
    for (const paso of item.produccion?.pasos ?? []) {
      for (const p of participantesDePaso(paso)) {
        const previo = vistos.get(p.nombre) ?? { nombre: p.nombre, pasos: 0, horas: 0 }
        previo.pasos += 1
        previo.horas += Number(p.horas ?? 0)
        vistos.set(p.nombre, previo)
      }
    }
  }
  return [...vistos.values()].sort((a, b) => b.pasos - a.pasos)
})

function labelProceso(tipo) {
  return nombreProceso(tipo)
}

function colorPaso(estado) {
  if (estado === 'completado') return 'bg-green-100 text-green-700'
  if (estado === 'en_proceso') return 'bg-blue-100 text-blue-700'
  return 'bg-gray-100 text-gray-400'
}

// ── Confirmar cotización (firma + anticipo cuando cliente acepta) ─────────────
const showModalConfirmar      = ref(false)
const firmaConfirmarBlob      = ref(null)
const firmaConfirmarUrl       = ref('')
const anexoConfirmarFile      = ref(null)
const anexoConfirmarUrl       = ref('')
const anexoConfirmarPreview   = ref('')
const anticipoPctConfirmar    = ref(50)
const anticipoConfirmar       = ref(0)
const metodoPagoConfirmar     = ref('efectivo')
const refPagoConfirmar        = ref('')
const confirmando             = ref(false)
const confirmarPagoSplit      = ref(false)
const confirmarMonto1Input    = ref(0)
const confirmarMetodo2        = ref('transferencia')
const confirmarRef2           = ref('')

function toggleConfirmarPagoSplit() {
  confirmarPagoSplit.value = !confirmarPagoSplit.value
  if (confirmarPagoSplit.value) {
    confirmarMonto1Input.value = Math.floor(anticipoConfirmar.value / 2)
    confirmarMetodo2.value     = metodoPagoConfirmar.value === 'efectivo' ? 'transferencia' : 'efectivo'
  }
}

watch(firmaConfirmarBlob, () => { firmaConfirmarUrl.value = '' })

watch(anexoConfirmarFile, (file) => {
  if (anexoConfirmarPreview.value) URL.revokeObjectURL(anexoConfirmarPreview.value)
  anexoConfirmarPreview.value = file ? URL.createObjectURL(file) : ''
})

async function onAnexoConfirmarChange(e) {
  const original = e.target.files[0]
  e.target.value = ''
  if (!original) return
  anexoConfirmarFile.value = await comprimirAlTomar(original)
  anexoConfirmarUrl.value = ''
}

function quitarAnexoConfirmar() {
  anexoConfirmarFile.value    = null
  anexoConfirmarUrl.value     = ''
  if (anexoConfirmarPreview.value) URL.revokeObjectURL(anexoConfirmarPreview.value)
  anexoConfirmarPreview.value = ''
}

const totalAcordado = computed(() => Number(orden.value?.valor_total ?? 0))

const minimoAnticipoc = computed(() =>
  Math.ceil(totalAcordado.value * anticipoPctConfirmar.value / 100)
)

function seleccionarPctAnticipo(pct) {
  anticipoPctConfirmar.value = pct
  anticipoConfirmar.value    = minimoAnticipoc.value
}

const metodosOpts = [
  { value: 'efectivo',      label: 'Efectivo' },
  { value: 'transferencia', label: 'Transferencia' },
  { value: 'tarjeta',       label: 'Tarjeta' },
  { value: 'addi',          label: 'Addi' },
  { value: 'otro',          label: 'Otro' },
]

// El cliente ya firmó la orden a distancia (por el enlace): no se le pide
// otra vez, y el anexo que firmó ahí reemplaza la foto del papel.
const firmoADistancia = computed(() => !!orden.value?.firma_url)
const anexoYaFirmado  = computed(() => !!orden.value?.anexo_garantia)
// El anexo de garantías es de lo que se vende: en una restauración (serie R o
// todo son muebles del cliente) es opcional. Misma regla que
// Orden::esSoloRestauracion en el backend.
const esSoloRestauracion = computed(() => {
  const o = orden.value
  if (!o) return false
  if (o.serie === 'R') return true
  return !!o.items?.length && o.items.every(i => !!i.es_restauracion)
})
// Venta presencial sin anexo firmado en el sistema: se pide la foto del papel.
const pideFotoAnexo = computed(() => orden.value?.canal === 'fisica' && !anexoYaFirmado.value)
const exigeFotoAnexo = computed(() => pideFotoAnexo.value && !esSoloRestauracion.value)

// La declaración de diseños especiales: en la tienda, si no la firmó en el
// sistema con las fichas como están, se pide la foto del papel (el servidor
// dice si falta: orden.declaracion.falta).
const exigeFotoDeclaracion = computed(() =>
  orden.value?.canal === 'fisica' && !esSoloRestauracion.value && !!orden.value?.declaracion?.falta && !orden.value?.declaracion_foto_url
)
const declaracionConfirmarFile    = ref(null)
const declaracionConfirmarUrl     = ref('')
const declaracionConfirmarPreview = ref('')
async function onDeclaracionConfirmarChange(e) {
  const original = e.target.files?.[0]
  e.target.value = ''
  if (!original) return
  declaracionConfirmarFile.value = await comprimirAlTomar(original)
  if (declaracionConfirmarPreview.value) URL.revokeObjectURL(declaracionConfirmarPreview.value)
  declaracionConfirmarPreview.value = URL.createObjectURL(declaracionConfirmarFile.value)
  declaracionConfirmarUrl.value = ''
}
function quitarDeclaracionConfirmar() {
  declaracionConfirmarFile.value = null
  declaracionConfirmarUrl.value  = ''
  if (declaracionConfirmarPreview.value) URL.revokeObjectURL(declaracionConfirmarPreview.value)
  declaracionConfirmarPreview.value = ''
}

async function doConfirmarCotizacion() {
  if (!firmoADistancia.value && !firmaConfirmarBlob.value && !firmaConfirmarUrl.value) return
  const esPresencial = pideFotoAnexo.value
  if (exigeFotoAnexo.value && !anexoConfirmarFile.value && !anexoConfirmarUrl.value) {
    toast.error('Adjunta la foto del anexo firmado antes de confirmar.')
    return
  }
  if (exigeFotoDeclaracion.value && !declaracionConfirmarFile.value && !declaracionConfirmarUrl.value) {
    toast.error('Falta la declaración de diseños especiales: mándasela a firmar o adjunta la foto del papel firmado.')
    return
  }
  confirmando.value = true
  try {
    const api = (await import('@/api')).default

    // Subir firma
    if (firmaConfirmarBlob.value && !firmaConfirmarUrl.value) {
      const fd = new FormData()
      fd.append('foto', firmaConfirmarBlob.value, 'firma.png')
      fd.append('folder', 'firmas')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      firmaConfirmarUrl.value = up.url
    }

    // Subir foto del anexo (solo si canal es física)
    if (esPresencial && anexoConfirmarFile.value && !anexoConfirmarUrl.value) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(anexoConfirmarFile.value), 'anexo.jpg')
      fd.append('folder', 'anexos')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      anexoConfirmarUrl.value = up.url
    }
    if (declaracionConfirmarFile.value && !declaracionConfirmarUrl.value) {
      const fd = new FormData()
      fd.append('foto', await comprimirImagen(declaracionConfirmarFile.value), 'declaracion.jpg')
      fd.append('folder', 'anexos')
      const { data: up } = await api.post('/upload/foto', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      declaracionConfirmarUrl.value = up.url
    }

    await confirmarCotizacion(orden.value.id, {
      firma_url:           firmaConfirmarUrl.value || undefined,
      anexo_foto_url:      anexoConfirmarUrl.value || undefined,
      declaracion_foto_url: declaracionConfirmarUrl.value || undefined,
      anticipo_monto:      anticipoConfirmar.value,
      anticipo_metodo:     metodoPagoConfirmar.value,
      anticipo_referencia: confirmarPagoSplit.value ? undefined : (refPagoConfirmar.value || undefined),
      ...(confirmarPagoSplit.value && anticipoConfirmar.value > 0 ? {
        anticipo_pagos: [
          { monto: confirmarMonto1Input.value,                                                                metodo: metodoPagoConfirmar.value, referencia: refPagoConfirmar.value || undefined },
          { monto: Math.max(0, anticipoConfirmar.value - confirmarMonto1Input.value), metodo: confirmarMetodo2.value,    referencia: confirmarRef2.value    || undefined },
        ].filter(p => p.monto > 0)
      } : {}),
    })

    toast.success('Cotización confirmada. Orden en pendiente de anticipo.')
    showModalConfirmar.value = false
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al confirmar.')
  } finally {
    confirmando.value = false
  }
}

// ── Consulta de costo ────────────────────────────────────────────────────────

const consultaActiva        = ref(null)
const cargandoConsulta      = ref(false)

// Ajuste de precio sobre cotización respondida
const descuentoCotizPct  = ref(null)   // null = sin selección, number = % seleccionado
const descuentoCustom    = ref('')     // campo manual si no usa preset
const aplicandoAjuste    = ref(false)
const modoAjustePorItem  = ref(false)  // false = % global, true = precio exacto por ítem
const preciosAjustados   = ref({})     // { [consulta_item_id]: number }

const PRESETS_DESCUENTO = [1, 2, 3, 5]

// Hasta dónde baja solo quien no es supervisor (Gestión → Ajustes). Más que eso el
// servidor no lo guarda: devuelve lo que hay que pedir y se abre la misma hoja de
// los demás cambios de dinero.
const topeRebaja = computed(() => Number(ajustesSistema.value.tope_rebaja_consulta ?? 5))
const rebajaConPermiso = computed(() => !auth.isSupervisor && (descuentoCotizPct.value ?? 0) > topeRebaja.value)

function pedirRebaja(e) {
  const r = e.response?.data
  if (!r?.requiere_aprobacion || !r.pedido) return false
  solicitudPago.value = { cambios: r.cambios, pedido: r.pedido }
  return true
}

function entrarModoAjustePorItem() {
  preciosAjustados.value = {}
  for (const item of consultaActiva.value?.items ?? []) {
    // El de hoy, no el que respondió fábrica: si ya se rebajó, guardar otro
    // producto no puede devolver este a su precio de antes.
    preciosAjustados.value[item.id] = item.orden_item?.precio_unitario ?? item.precio_final
  }
  modoAjustePorItem.value = true
}

function salirModoAjustePorItem() {
  modoAjustePorItem.value = false
  preciosAjustados.value = {}
}

async function aplicarAjustePorItem() {
  if (!consultaActiva.value) return
  aplicandoAjuste.value = true
  try {
    const items = consultaActiva.value.items.map(ci => ({
      consulta_item_id: ci.id,
      precio_ajustado:  Number(preciosAjustados.value[ci.id] ?? ci.orden_item?.precio_unitario ?? ci.precio_final),
    }))
    const { data } = await ajustarPrecioApi(consultaActiva.value.id, { items })
    consultaActiva.value = data.consulta
    if (orden.value) orden.value.valor_total = data.orden_valor_total
    toast.success('Precios actualizados correctamente.')
    modoAjustePorItem.value = false
    preciosAjustados.value = {}
  } catch (e) {
    if (!pedirRebaja(e)) toast.error(e.response?.data?.message ?? 'Error al ajustar precios.')
  } finally {
    aplicandoAjuste.value = false
  }
}

function precioAjustado(precioFinal) {
  const pct = descuentoCotizPct.value ?? 0
  return Math.round(precioFinal * (1 - pct / 100))
}

function seleccionarDescuento(pct) {
  descuentoCotizPct.value = descuentoCotizPct.value === pct ? null : pct
  descuentoCustom.value   = ''
}

function onCustomDescuento(e) {
  // Sin guardarlo, al repintar el campo volvía a quedar vacío y "12" se leía 2.
  descuentoCustom.value = e.target.value
  const v = parseFloat(e.target.value)
  descuentoCotizPct.value = (!isNaN(v) && v > 0) ? v : null
}

async function aplicarAjuste() {
  if (descuentoCotizPct.value === null || !consultaActiva.value) return
  aplicandoAjuste.value = true
  try {
    const { data } = await ajustarPrecioApi(consultaActiva.value.id, {
      descuento_pct: descuentoCotizPct.value,
    })
    consultaActiva.value = data.consulta
    if (orden.value) orden.value.valor_total = data.orden_valor_total
    toast.success(`Descuento del ${descuentoCotizPct.value}% aplicado.`)
    descuentoCotizPct.value = null
    descuentoCustom.value   = ''
  } catch (e) {
    if (!pedirRebaja(e)) toast.error(e.response?.data?.message ?? 'Error al aplicar el ajuste.')
  } finally {
    aplicandoAjuste.value = false
  }
}

const showModalCotizar   = ref(false)
const receptores         = ref([])
const cotizarReceptorId  = ref(null)
const cotizarNotas       = ref('')
const enviandoCotizacion = ref(false)

const puedesolicitarCotizacion = computed(() => {
  if (!orden.value) return false
  if (!tienePersonalizados.value) return false
  if (consultaActiva.value?.estado === 'pendiente') return false
  if (!['vendedor', 'supervisor'].includes(auth.usuario?.rol)) return false
  return true
})

async function abrirModalCotizar() {
  if (!receptores.value.length) {
    try {
      const { data } = await getReceptores()
      receptores.value = data
    } catch { receptores.value = [] }
  }
  cotizarReceptorId.value = null
  cotizarNotas.value      = ''
  showModalCotizar.value  = true
}

async function enviarSolicitudCotizacion() {
  if (!cotizarReceptorId.value) return
  enviandoCotizacion.value = true
  try {
    await crearConsulta({
      orden_id:          orden.value.id,
      asignado_a_id:     cotizarReceptorId.value,
      notas_adicionales: cotizarNotas.value.trim() || null,
    })
    toast.success('Consulta enviada.')
    showModalCotizar.value = false
    await cargarOrden()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'Error al enviar la consulta.')
  } finally {
    enviandoCotizacion.value = false
  }
}

onMounted(() => { cargarTipos(); cargarOrden() })
</script>

<template>
  <div class="p-4 pantalla space-y-4 pb-8">
    <!-- Header -->
    <div class="flex flex-wrap items-center gap-3">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800 flex-1 whitespace-nowrap">
        Orden {{ orden?.referencia ?? '...' }}
      </h2>
      <!-- Pasados los días de la garantía el vendedor ya no la modifica: solo
           puede pedir un cambio de dinero, que aprueba un supervisor. -->
      <button
        v-if="orden && puedeEditar && orden.edicion_vencida"
        @click="showPedirDinero = true"
        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-amber-800 bg-amber-50 rounded-lg hover:bg-amber-100 transition-colors"
        :title="`Pasaron ${orden.dias_para_editar ?? 5} días: la orden ya no se modifica. Puedes pedir un cambio de dinero.`"
      >
        <LockClosedIcon class="w-4 h-4" />
        Pedir cambio de dinero
      </button>
      <button
        v-else-if="orden && puedeEditar"
        @click="showEditarModal = true"
        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-amber-700 bg-amber-50 rounded-lg hover:bg-amber-100 transition-colors"
        title="Editar orden"
      >
        <PencilSquareIcon class="w-4 h-4" />
        Editar
      </button>
      <button
        v-if="orden"
        @click="descargarPdf"
        :disabled="descargandoPdf"
        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-blue-600 bg-blue-50 rounded-lg hover:bg-blue-100 disabled:opacity-60 transition-colors"
        title="Descargar PDF"
      >
        <IconoS v-if="descargandoPdf" class="w-4 h-4" />
        <DocumentIcon v-else class="w-4 h-4" />
        {{ descargandoPdf ? 'Generando...' : 'PDF' }}
      </button>
      <button
        v-if="orden"
        @click="generarImagen"
        :disabled="generandoImagen"
        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-blue-600 bg-blue-50 rounded-lg hover:bg-blue-100 disabled:opacity-60 transition-colors"
        title="La orden como imagen, para mandar por WhatsApp"
      >
        <IconoS v-if="generandoImagen" class="w-4 h-4" />
        <PhotoIcon v-else class="w-4 h-4" />
        {{ generandoImagen ? 'Generando...' : 'Imagen' }}
      </button>
      <BadgeEstado v-if="orden" :estado="orden.estado" :entrega="orden.entrega" />
      <span
        v-if="orden?.atrasado"
        class="text-xs font-semibold px-2 py-0.5 rounded-full bg-red-100 text-red-700"
      >⚠︎ Atrasado</span>
      <span
        v-if="orden?.es_separado && !['entregado', 'cancelado'].includes(orden.estado)"
        class="text-xs font-semibold px-2 py-0.5 rounded-full bg-violet-100 text-violet-700"
        title="Pagó pero todavía no dice para cuándo"
      >Separado</span>
      <span
        v-if="restauracionCompartidaCon(orden)"
        class="text-xs font-semibold px-2 py-0.5 rounded-full bg-indigo-50 border border-indigo-100 text-indigo-700"
      >Compartida con {{ restauracionCompartidaCon(orden) }}</span>
    </div>

    <!-- Loading -->
    <AppSpinner v-if="loading" />

    <!-- La orden no existe: se eliminó, o el enlace/aviso era viejo -->
    <div v-else-if="noExiste" class="bg-white rounded-2xl shadow-sm px-6 py-10 text-center max-w-md mx-auto">
      <p class="text-lg font-semibold text-gray-800">Esta orden ya no existe</p>
      <p class="text-sm text-gray-600 mt-2 leading-relaxed">{{ noExiste.mensaje }}</p>
      <div class="mt-6 flex flex-col gap-2">
        <button
          @click="router.push({ name: 'ordenes' })"
          class="w-full min-h-11 rounded-xl bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700"
        >Ir a la lista de órdenes</button>
        <button
          v-if="noExiste.eliminada && auth.isSupervisor"
          @click="router.push({ name: 'ordenes-eliminadas' })"
          class="w-full min-h-11 rounded-xl border border-gray-300 text-gray-700 text-sm font-medium hover:bg-gray-50"
        >Ver órdenes eliminadas</button>
      </div>
    </div>

    <!-- Error -->
    <div v-else-if="error" class="bg-red-50 rounded-xl px-4 py-3 text-sm text-red-600">
      {{ error }}
    </div>

    <template v-else-if="orden">
      <!-- Cambios de dinero pedidos: el pendiente arriba de todo, que es lo
           que viene a ver el supervisor al tocar la notificación. -->
      <SolicitudesCambioPanel ref="panelSolicitudes" :orden-id="orden.id" @aplicada="cargarOrden" />

      <!-- Lo que se viene a mirar (usuario, 2026-12-24): de quién es, cuánto vale,
           cuánto falta por pagar y para cuándo. Lo demás va debajo. -->
      <div class="bg-white rounded-xl shadow-sm p-4 grid gap-4 lg:grid-cols-2 lg:gap-8">
      <div class="space-y-3 min-w-0">
        <div>
          <p class="text-base font-bold text-gray-800">{{ orden.cliente?.nombre || orden.contacto_nombre || 'Sin cliente' }}</p>
          <p class="text-sm text-gray-600">{{ [orden.tienda?.nombre, orden.vendedor?.nombre].filter(Boolean).join(' · ') }}</p>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div class="min-w-0">
            <p class="text-xs text-gray-500">Precio total</p>
            <p class="text-xl font-bold text-gray-800 tabular-nums"><MoneyDisplay :amount="orden.valor_total" bold /></p>
          </div>
          <!-- Tras devolver algo para cambiarlo, el cliente puede quedar con
               plata a favor. "Saldo: -$800.000" se lee como una deuda al revés;
               lo que pasa es que ya tiene pagado de más.
               En una cancelada no hay saldo que cobrar: "Saldo $2.000.000" se
               leía como una deuda del cliente (#4441). Lo que hay es lo pagado,
               que se le devuelve (cuadro de abajo). -->
          <div v-if="orden.estado !== 'cancelado'" class="min-w-0">
            <p class="text-xs text-gray-500">{{ saldoOrden < 0 ? 'A favor del cliente' : 'Falta por pagar' }}</p>
            <p :class="['text-xl font-bold tabular-nums', saldoOrden > 0 ? 'text-red-600' : 'text-blue-700']">
              <template v-if="saldoOrden === 0 && Number(orden.valor_total) > 0">Nada, está pagada</template>
              <MoneyDisplay v-else :amount="Math.abs(saldoOrden)" bold />
            </p>
          </div>
          <div v-else class="min-w-0">
            <p class="text-xs text-gray-500">Pagado</p>
            <p class="text-xl font-bold text-blue-700 tabular-nums"><MoneyDisplay :amount="orden.total_pagado" bold /></p>
          </div>
        </div>
        <!-- Barra progreso (en una cancelada no hay nada que completar) -->
        <div v-if="orden.estado !== 'cancelado'">
          <div class="w-full bg-gray-200 rounded-full h-2.5 overflow-hidden">
            <div
              class="h-full rounded-full transition-all duration-500"
              :class="porcentajePagado >= 100 ? 'bg-green-500' : 'bg-blue-500'"
              :style="{ width: porcentajePagado + '%' }"
            />
          </div>
          <p class="text-sm text-gray-600 mt-1 flex justify-between gap-3">
            <span>Pagado <span class="font-semibold text-gray-800"><MoneyDisplay :amount="orden.total_pagado" /></span></span>
            <span>{{ porcentajePagado }}%</span>
          </p>
        </div>
        <!-- Registrar pago -->
        <button
          v-if="puedeRegistrarPago"
          @click="showPagoModal = true"
          class="w-full bg-blue-600 text-white rounded-xl py-3 text-sm font-semibold hover:bg-blue-700 transition-colors"
        >
          Registrar pago
        </button>
        <!-- La plata que tiene a favor (en una cancelada, todo lo pagado) y qué
             se puede hacer con ella (usuario, 2026-12-30). -->
        <div v-if="Number(orden.saldo_a_favor) > 0" class="border border-blue-200 bg-blue-50 rounded-xl px-3 py-3 space-y-2.5">
          <p class="text-sm text-blue-900">
            {{ orden.estado === 'cancelado' ? 'La orden se canceló y el cliente tiene' : 'El cliente pagó de más: tiene' }}
            <strong><MoneyDisplay :amount="Number(orden.saldo_a_favor)" /></strong> a favor.
            <template v-if="puedePasarSaldo">¿Qué se hace con esa plata?</template>
          </p>
          <div v-if="puedePasarSaldo" class="flex flex-wrap gap-2">
            <button @click="abrirPasarSaldo"
              class="flex-1 min-w-[9rem] bg-blue-600 text-white rounded-lg px-3 py-2.5 text-xs font-semibold hover:bg-blue-700">
              Abonar a otra orden
            </button>
            <button v-if="auth.isSupervisor" @click="abrirDevolverPlata"
              class="flex-1 min-w-[9rem] bg-white border border-blue-200 text-blue-700 rounded-lg px-3 py-2.5 text-xs font-semibold hover:bg-blue-50">
              Devolver el dinero
            </button>
          </div>
          <p class="text-xs text-blue-700">
            Si va a comprar otra cosa, en Nueva orden sale este saldo al momento del pago para usarlo como anticipo.
          </p>
        </div>
      </div>

      <div class="space-y-3 min-w-0">
        <!-- Fecha de entrega arriba de todo: es lo que más se consulta, y
             antes tocaba bajar hasta los ítems para deducirla. -->
        <div class="rounded-lg px-3 py-2.5 mb-1" :class="todasFechasAsignadas ? 'bg-blue-50 border border-blue-100' : 'bg-amber-50 border border-amber-100'">
          <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 min-w-0">
              <CalendarIcon class="w-4 h-4 shrink-0" :class="todasFechasAsignadas ? 'text-blue-500' : 'text-amber-500'" />
              <span class="text-xs font-semibold uppercase" :class="todasFechasAsignadas ? 'text-blue-700' : 'text-amber-700'">Fecha de entrega</span>
            </div>
            <span class="font-bold text-base shrink-0" :class="todasFechasAsignadas ? 'text-blue-900' : 'text-amber-700'">
              {{ fechaEntregaOrden ? formatFecha(fechaEntregaOrden) : (todasFechasAsignadas ? 'Entregada' : 'Por definir') }}
            </span>
          </div>
          <p v-if="fechaEntregaOrden && variasFechasEntrega" class="text-[11px] text-blue-600 mt-1">
            Es la última de los ítems — cada uno tiene su fecha más abajo.
          </p>
          <p v-else-if="!todasFechasAsignadas" class="text-[11px] text-amber-700 mt-1">
            Falta asignarle fecha a algún ítem.
          </p>
          <p v-if="orden.fecha_sugerida_vendedor" class="text-[11px] mt-1" :class="todasFechasAsignadas ? 'text-blue-600' : 'text-amber-700'">
            Prometida al cliente: <span class="font-semibold">{{ formatFecha(orden.fecha_sugerida_vendedor) }}</span>
          </p>
          <!-- Se prometió antes de lo que alcanzaba el taller y se confirmó (capacidad del taller, 2026-12-22) -->
          <p v-if="orden.fecha_taller_sugerida" class="text-xs mt-1 text-amber-700">
            Se prometió antes de lo que alcanzaba el taller ({{ formatFecha(orden.fecha_taller_sugerida) }}).
          </p>
        </div>
        <div v-if="orden.cliente?.telefono || orden.contacto_telefono" class="flex justify-between gap-3 text-sm">
          <span class="text-gray-500">Teléfono</span>
          <a :href="`tel:${orden.cliente?.telefono || orden.contacto_telefono}`" class="font-medium text-blue-600">{{ orden.cliente?.telefono || orden.contacto_telefono }}</a>
        </div>
        <div v-if="orden.direccion_envio || orden.ciudad_envio" class="flex justify-between gap-3 text-sm">
          <span class="text-gray-500 shrink-0">Se entrega en</span>
          <span class="font-medium text-gray-800 text-right">{{ [orden.direccion_envio, orden.ciudad_envio].filter(Boolean).join(', ') }}</span>
        </div>
        <!-- De qué está hecho el precio -->
        <!-- Lo que se rebajó producto por producto (ya está en el precio de
             cada uno; aquí se suma para verlo junto a los demás descuentos). -->
        <div v-if="descuentoEnProductos > 0" class="flex justify-between text-sm">
          <span class="text-gray-500">Descuento en productos</span>
          <span class="font-medium text-green-600">− <MoneyDisplay :amount="descuentoEnProductos" /></span>
        </div>
        <div v-if="Number(orden.descuento_total) > 0" class="flex justify-between text-sm">
          <span class="text-gray-500">
            Descuento al total
            <span class="text-gray-400">({{ formatPct(pctDeMonto(orden.descuento_total, subtotalBruto)) }}%)</span>
          </span>
          <span class="font-medium text-green-600">− <MoneyDisplay :amount="orden.descuento_total" /></span>
        </div>
        <div
          v-if="Number(orden.descuento_condicionado) > 0 && !orden.descuento_condicionado_revertido_at"
          class="flex justify-between text-sm"
        >
          <span class="text-gray-500">
            Descuento por efectivo/transferencia
            <span class="text-gray-400">({{ formatPct(pctDeMonto(orden.descuento_condicionado, subtotalBruto)) }}%)</span>
          </span>
          <span class="font-medium text-green-600">− <MoneyDisplay :amount="orden.descuento_condicionado" /></span>
        </div>
        <!-- El flete (usuario, 2026-12-04): se cobra entero, sin descuentos. -->
        <div v-if="Number(orden.costo_envio) > 0" class="flex justify-between text-sm">
          <span class="text-gray-500">Flete (costo de envío)</span>
          <span class="font-medium text-gray-700">+ <MoneyDisplay :amount="orden.costo_envio" /></span>
        </div>

        <!-- Descuento que depende del medio de pago -->
        <div
          v-if="Number(orden.descuento_condicionado) > 0 && !orden.descuento_condicionado_revertido_at"
          class="bg-amber-50 border border-amber-200 rounded-lg px-3 py-2"
        >
          <p class="text-xs font-semibold text-amber-900">
            Incluye {{ formatPct(orden.descuento_condicionado_pct) }}% de descuento por pago en efectivo o transferencia
          </p>
          <p class="text-xs text-amber-700 mt-0.5">
            Si el cliente paga cualquier parte con tarjeta se pierden
            <strong><MoneyDisplay :amount="orden.descuento_condicionado" /></strong>
            y el total sube. El sistema avisa al momento de cobrar.
          </p>
        </div>

        <div
          v-else-if="orden.descuento_condicionado_revertido_at"
          class="bg-gray-100 border border-gray-200 rounded-lg px-3 py-2"
        >
          <p class="text-xs text-gray-600">
            El descuento por pago en efectivo se perdió al cobrar con otro medio de pago.
            El total ya está actualizado.
          </p>
        </div>
      </div>
      </div>

      <!-- Banner y acciones: orden en borrador -->
      <template v-if="esBorrador">
        <div class="bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 flex items-start gap-3">
          <ClockIcon class="w-5 h-5 mt-0.5 text-amber-600 flex-shrink-0" />
          <div>
            <p class="text-sm font-semibold text-amber-800">Orden en borrador</p>
            <p class="text-xs text-amber-700 mt-0.5">Todavía no aparta productos ni tiene número. Cuando el cliente regrese, síguela donde quedó: se abre como una orden nueva con todo lo que se guardó.</p>
          </div>
        </div>

        <div class="space-y-2">
          <!-- Se sigue en la misma pantalla de "Nueva orden", con todo lo que
               se guardó: cambiar productos, descuentos, pago, firma… lo que
               haga falta, y se confirma por la misma puerta que una orden
               nueva. -->
          <button
            v-if="auth.isSupervisor || Number(orden.vendedor_id) === Number(auth.usuario?.id) || Number(orden.covendedor_id) === Number(auth.usuario?.id)"
            @click="router.push({ name: 'nueva-orden', query: { borrador: orden.id } })"
            class="w-full bg-green-600 text-white rounded-xl py-3 text-sm font-semibold hover:bg-green-700 transition-colors flex items-center justify-center gap-2"
          >
            <CheckCircleIcon class="w-4 h-4" />
            Seguir y completar orden
          </button>
          <button
            v-if="auth.isSupervisor || Number(orden.vendedor_id) === Number(auth.usuario?.id)"
            @click="showDescartarBorrador = true"
            :disabled="descartandoBorrador"
            class="w-full border border-red-300 text-red-600 rounded-xl py-2.5 text-sm font-medium hover:bg-red-50 disabled:opacity-50 transition-colors"
          >
            Descartar borrador
          </button>
        </div>
      </template>

      <!-- Borrador que quedó cancelado: tampoco fue una venta, se puede descartar -->
      <div
        v-if="esBorradorCancelado && (auth.isSupervisor || Number(orden.vendedor_id) === Number(auth.usuario?.id))"
        class="bg-gray-50 border border-gray-200 rounded-xl px-4 py-3 space-y-2"
      >
        <p class="text-xs text-gray-600">
          Este borrador se canceló sin llegar a ser una venta: no tiene número de orden ni pagos.
        </p>
        <button
          @click="showDescartarBorrador = true"
          :disabled="descartandoBorrador"
          class="w-full border border-red-300 text-red-600 rounded-lg py-2 text-sm font-medium hover:bg-red-50 disabled:opacity-50 transition-colors"
        >
          Descartar de la lista
        </button>
      </div>

      <div class="dos-columnas">
      <div class="columna">
      <!-- Ítems -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Ítems ({{ itemsCambiables.length }})</p>
        <div
          v-for="(item, idx) in orden.items"
          :key="idx"
          :class="['border-b border-gray-100 last:border-0 pb-3 last:pb-0',
                   item.devuelto_en ? 'opacity-60' : '']"
        >
          <!-- Devuelto para cambio: se queda a la vista porque es parte de lo
               que paso con esta orden, pero ya no se cobra ni se entrega. -->
          <div v-if="item.devuelto_en" class="mb-1.5 flex items-start gap-1.5 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5">
            <span class="text-xs">{{ item.cantidad_cancelada > 0 ? '✕' : '🔁' }}</span>
            <p class="text-[11px] text-amber-900 leading-snug">
              <!-- Cancelado en Producción porque el cliente ya no lo quiere
                   (2026-11-17): se descancela desde Producción. -->
              <span class="font-semibold">{{ item.cantidad_cancelada > 0 ? 'Cancelado' : 'Devuelto' }} el {{ formatFecha(item.devuelto_en) }}</span>
              — ya no se cobra.
              <span v-if="item.cantidad_cancelada > 0" class="block text-amber-700">El cliente ya no lo quiere. Si cambia de opinión, se descancela en Producción.</span>
              <span v-else-if="item.motivo_devolucion" class="block text-amber-700">{{ item.motivo_devolucion }}</span>
            </p>
          </div>
          <div class="flex justify-between items-start gap-3">
            <!-- Foto del producto -->
            <img
              v-if="item.producto?.foto_url"
              :src="cloudinaryOpt(item.producto.foto_url, 200)"
              :alt="item.producto?.nombre ?? 'Producto'"
              class="w-16 h-16 rounded-lg object-cover flex-shrink-0 border border-gray-100 cursor-pointer"
              @click="abrirFoto([item.producto.foto_url, item.producto.foto_url_2], { nombre: item.producto.nombre })"
            />
            <div class="flex-1 min-w-0">
              <p class="font-medium text-sm text-gray-800">{{ item.producto?.nombre ?? item.nombre_custom ?? 'Producto personalizado' }}</p>
              <!-- La variante, pegada al nombre y en rojo: del mismo mueble hay
                   varias telas y el nombre solo no alcanza para saber cuál sacar. -->
              <p v-if="item.variante_texto" class="text-sm font-bold text-red-600 leading-tight">
                {{ textoVariante(item) }}
              </p>
              <!-- Se vendió la medida sin tela: no se despacha hasta escogerla
                   (si "tela por definir" está prendido en Gestión → Ajustes). -->
              <div v-if="item.tela_por_definir && pideTela" class="flex flex-wrap items-center gap-1.5 mt-1">
                <span class="bg-amber-100 text-amber-800 text-[11px] font-semibold px-2 py-0.5 rounded-full">
                  Tela por definir · no se despacha sin ella
                </span>
                <button
                  v-if="puedeEditar"
                  type="button"
                  @click="abrirDefinirTela(item)"
                  class="inline-flex items-center gap-1 bg-blue-600 text-white text-[11px] font-semibold px-2.5 py-1 rounded-lg hover:bg-blue-700"
                >
                  <SwatchIcon class="w-3.5 h-3.5" />
                  Definir tela
                </button>
              </div>
              <p class="text-xs text-gray-400">{{ item.producto?.categoria ?? item.categoria_custom ?? 'personalizado' }}</p>
              <p class="text-xs text-gray-500 mt-0.5">Cantidad: {{ item.cantidad }}</p>
              <!-- Se vendió con una promoción de la tienda: el precio ya la trae. -->
              <span
                v-if="item.promocion"
                class="inline-block mt-1 mr-1 bg-rose-100 text-rose-700 text-[11px] font-semibold px-2 py-0.5 rounded-full"
              >🏷️ {{ item.promocion.nombre || 'Promoción' }} {{ textoRebaja(item.promocion) }}</span>
              <span
                v-if="entregaDeItem(item)"
                :class="['inline-block mt-1 text-[11px] font-semibold px-2 py-0.5 rounded-full border', entregaDeItem(item).cls]"
              >{{ entregaDeItem(item).texto }}</span>
              <!-- Es una acción (reportar), no un estado: si dijera "dañado" a
                   secas parecería que el mueble ya está roto. -->
              <!-- Atajo: cambiar o quitar este producto sin abrir toda la
                   edición. Al vendedor se le pide aprobación. -->
              <div v-if="puedeCambiarItem(item)" class="flex flex-wrap gap-1.5 mt-1.5">
                <button
                  type="button"
                  @click="atajoProducto = { itemId: item.id, accion: 'cambiar' }"
                  class="inline-flex items-center gap-1 text-[11px] font-semibold text-blue-700 bg-blue-50 border border-blue-200 rounded-full px-2.5 py-0.5 hover:bg-blue-100 transition-colors"
                >
                  <ArrowsRightLeftIcon class="w-3 h-3" />
                  Cambiar
                </button>
                <button
                  v-if="puedeQuitarItem(item)"
                  type="button"
                  @click="atajoProducto = { itemId: item.id, accion: 'quitar' }"
                  class="inline-flex items-center gap-1 text-[11px] font-semibold text-red-700 bg-red-50 border border-red-200 rounded-full px-2.5 py-0.5 hover:bg-red-100 transition-colors"
                >
                  <TrashIconOutline class="w-3 h-3" />
                  Quitar
                </button>
              </div>
              <button
                v-if="puedeDanarse(item)"
                @click="abrirDano(item)"
                type="button"
                class="inline-flex items-center gap-1 mt-1.5 text-[11px] font-medium text-gray-500 border border-dashed border-gray-300 rounded-full px-2 py-0.5 hover:text-orange-700 hover:border-orange-400 hover:bg-orange-50 transition-colors"
              >
                <ExclamationTriangleIcon class="w-3 h-3" />
                ¿Se dañó? Reportarlo
              </button>
              <span
                v-if="garantiaDeItem(item)"
                :class="['inline-block mt-1 ml-1 text-[11px] font-semibold px-2 py-0.5 rounded-full border', garantiaDeItem(item).cls]"
              >{{ garantiaDeItem(item).texto }}</span>
              <!-- Ya lo tiene el cliente y se dañó después: eso es garantía,
                   no un daño antes de entregar. -->
              <button
                v-if="puedeGarantia(item)"
                @click="garantiaItem = item"
                type="button"
                class="inline-flex items-center gap-1 mt-1.5 ml-1 text-[11px] font-medium text-gray-500 border border-dashed border-gray-300 rounded-full px-2 py-0.5 hover:text-blue-700 hover:border-blue-400 transition-colors"
              >
                <ShieldCheckIcon class="w-3 h-3" />
                Garantía
              </button>
              <p v-if="origenInventario(item)" class="text-xs text-emerald-600 mt-1 flex items-center gap-1">
                <BuildingOffice2Icon class="w-3.5 h-3.5" /> Inventario {{ origenInventario(item) }}
              </p>
              <p v-if="item.tipo_item === 'personalizado'" class="text-xs text-purple-600 mt-1 flex items-center gap-1">
                <SparklesIcon class="w-3.5 h-3.5" /> Personalizado
              </p>
              <p v-else-if="item.tipo_item === 'producto_unico'" class="text-xs text-emerald-600 mt-1 flex items-center gap-1">
                <!-- Que no vaya al taller es lo que hay que ver de un vistazo:
                     si no, se pregunta por él en producción y no está. -->
                <SparklesIcon class="w-3.5 h-3.5" /> Mueble único — ya hecho, no pasa por el taller
              </p>
              <p v-else-if="item.tipo_item === 'diseno_especial'" class="text-xs text-indigo-600 mt-1 flex items-center gap-1">
                <SwatchIcon class="w-3.5 h-3.5" /> Diseño especial
              </p>
              <p v-else-if="item.tipo_item === 'fabricar'" class="text-xs text-amber-600 mt-1 flex items-center gap-1">
                <WrenchScrewdriverIcon class="w-3.5 h-3.5" /> Para fabricar
              </p>
              <!-- Es de inventario Y está en el taller: las dos cosas hay que
                   verlas, o alguien lo busca en la tienda y no está. -->
              <p v-else-if="item.tipo_item === 'retapizar'" class="text-xs text-orange-600 mt-1 flex items-center gap-1">
                <WrenchScrewdriverIcon class="w-3.5 h-3.5" /> {{ item.trabajo_fabrica_label || 'Cambio de tela' }} — mueble de la tienda, en la fábrica
              </p>
              <div
                v-if="specsResumen(item).length"
                :class="['mt-1 rounded-lg px-2 py-1.5 text-xs text-gray-600 space-y-0.5', item.es_personalizado ? 'bg-purple-50' : 'bg-gray-50']"
              >
                <p v-for="(s, si) in specsResumen(item)" :key="si" class="whitespace-pre-wrap">
                  <span class="text-gray-400">{{ s.label }}:</span> {{ s.value }}
                </p>
              </div>
              <div v-if="item.boceto_url || item.boceto_fotos?.length" class="mt-2 space-y-1.5">
                <p class="text-xs text-gray-400">Boceto / Fotos</p>
                <div class="grid grid-cols-3 gap-1.5">
                  <div
                    v-for="(url, fi) in (item.boceto_fotos?.length ? item.boceto_fotos : [item.boceto_url])"
                    :key="fi"
                    class="relative aspect-square"
                  >
                    <img
                      :src="miniatura(url)"
                      :alt="`Boceto ${fi + 1}`"
                      class="w-full h-full rounded-lg border border-purple-200 object-cover bg-white cursor-pointer"
                      @click="abrirFoto(item.boceto_fotos?.length ? item.boceto_fotos : [item.boceto_url], { indice: fi, nombre: 'Boceto' })"
                    />
                    <button
                      @click.stop="descargarBoceto(url)"
                      class="absolute bottom-1 right-1 bg-white rounded-md p-0.5 shadow text-blue-500 hover:text-blue-700"
                      title="Descargar"
                    ><ArrowDownTrayIcon class="w-3.5 h-3.5" /></button>
                  </div>
                </div>
              </div>
              <p v-if="item.fecha_entrega_prom" class="text-xs text-gray-500 mt-0.5">
                Entrega estimada: {{ formatFecha(item.fecha_entrega_prom) }}
                <span
                  v-if="orden.fecha_sugerida_vendedor && String(item.fecha_entrega_prom).substring(0,10) !== String(orden.fecha_sugerida_vendedor).substring(0,10)"
                  class="text-amber-600"
                >· se le prometió el {{ formatFecha(orden.fecha_sugerida_vendedor) }}</span>
              </p>
            </div>
            <div class="text-right ml-3">
              <!-- Con descuento propio: el precio de antes tachado y cuánto se
                   le rebajó (antes solo se veía el descuento al total). -->
              <p v-if="descuentoDelItem(item)" class="text-xs text-gray-400 line-through">
                <MoneyDisplay :amount="descuentoDelItem(item).antes" />
              </p>
              <p class="text-xs text-gray-500"><MoneyDisplay :amount="item.precio_unitario" /></p>
              <p class="text-sm font-semibold text-gray-700"><MoneyDisplay :amount="item.cantidad * item.precio_unitario" /></p>
              <p v-if="descuentoDelItem(item)" class="text-xs text-green-600 mt-0.5">
                Desc. − <MoneyDisplay :amount="descuentoDelItem(item).total" />
                <span class="text-gray-400">({{ formatPct(descuentoDelItem(item).pct) }}%)</span>
              </p>
            </div>
          </div>
        </div>

        <!-- "El cliente quiere una silla más" (usuario, 2026-12-28): se arma como
             en Nueva orden y sale como solicitud, sin límite de días. -->
        <div v-if="orden.puede_pedir_productos" class="space-y-1.5">
          <button
            type="button"
            @click="showPedirProductos = true"
            :disabled="panelSolicitudes?.hayPendiente"
            class="w-full flex items-center justify-center gap-1.5 text-sm font-semibold text-blue-700 bg-white border border-blue-200 rounded-xl py-2.5 hover:bg-gray-100 disabled:opacity-50 transition-colors"
          >
            <PlusCircleIcon class="w-4 h-4" />
            Agregar producto
          </button>
          <p class="text-xs text-gray-500">
            {{ panelSolicitudes?.hayPendiente
              ? 'Ya hay un cambio esperando aprobación en esta orden. Cuando lo respondan, puedes pedir otro.'
              : 'Lo aprueba el supervisor que escojas; entra a la orden cuando lo apruebe.' }}
          </p>
        </div>
      </div>

      <!-- Info general -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-2 text-sm">
        <p class="text-xs font-semibold text-gray-500 uppercase mb-2">Información general</p>

        <div class="flex justify-between items-center">
          <span class="text-gray-500">Número</span>
          <span class="flex items-center gap-2">
            <span class="font-semibold text-gray-800">{{ orden.referencia }}</span>
            <button
              v-if="auth.isSupervisor && !['borrador','cotizacion','pendiente_cotizacion'].includes(orden.estado)"
              @click="abrirNumeracion"
              class="text-xs text-blue-600 font-medium hover:text-blue-700 underline decoration-dotted"
            >Corregir</button>
          </span>
        </div>
        <div class="pt-1">
          <div class="flex items-center justify-between mb-1.5">
            <p class="text-xs font-semibold text-gray-500 uppercase">Datos del cliente</p>
            <span
              v-if="clienteTipo"
              class="text-[10px] font-semibold uppercase px-1.5 py-0.5 rounded"
              :class="clienteTipo.clase"
            >{{ clienteTipo.label }}</span>
            <span
              v-else-if="!orden.cliente"
              class="text-[10px] font-semibold uppercase px-1.5 py-0.5 rounded bg-gray-100 text-gray-500"
            >Sin registrar</span>
          </div>
          <div class="bg-gray-50 border border-gray-100 rounded-lg px-3 py-2 space-y-1">
            <div class="flex justify-between gap-3">
              <span class="text-gray-500">Nombre</span>
              <span class="font-medium text-gray-800 text-right">{{ orden.cliente?.nombre || orden.contacto_nombre || '—' }}</span>
            </div>
            <div class="flex justify-between gap-3">
              <span class="text-gray-500">Cédula / NIT</span>
              <span class="font-medium text-gray-800 text-right">{{ orden.cliente?.cedula || '—' }}</span>
            </div>
            <div class="flex justify-between gap-3">
              <span class="text-gray-500">Teléfono</span>
              <a
                v-if="orden.cliente?.telefono || orden.contacto_telefono"
                :href="`tel:${orden.cliente?.telefono || orden.contacto_telefono}`"
                class="font-medium text-blue-600 text-right"
              >{{ orden.cliente?.telefono || orden.contacto_telefono }}</a>
              <span v-else class="font-medium text-gray-800">—</span>
            </div>
            <div class="flex justify-between gap-3">
              <span class="text-gray-500 shrink-0">Email</span>
              <a
                v-if="orden.cliente?.email || orden.contacto_email"
                :href="`mailto:${orden.cliente?.email || orden.contacto_email}`"
                class="font-medium text-blue-600 text-right break-all"
              >{{ orden.cliente?.email || orden.contacto_email }}</a>
              <span v-else class="font-medium text-gray-800">—</span>
            </div>
            <div class="flex justify-between gap-3">
              <span class="text-gray-500 shrink-0">Dirección</span>
              <span class="font-medium text-gray-800 text-right">{{ orden.cliente?.direccion || '—' }}</span>
            </div>
          </div>
        </div>
        <div class="flex justify-between">
          <span class="text-gray-500">Tienda</span>
          <span class="font-medium text-gray-800">{{ orden.tienda?.nombre }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-gray-500">Vendedor</span>
          <span class="font-medium text-gray-800">{{ orden.vendedor?.nombre }}</span>
        </div>
        <div v-if="orden.es_compartida && orden.covendedor" class="flex justify-between">
          <span class="text-gray-500">Co-vendedor</span>
          <span class="font-medium text-indigo-700 flex items-center gap-1">
            <span class="inline-block w-2 h-2 rounded-full bg-indigo-400"></span>
            {{ orden.covendedor.nombre }} <span class="text-xs font-normal text-gray-400">(compartida)</span>
          </span>
        </div>
        <!-- El almacén con el que se compartió: pasó el contacto y cobra su parte. -->
        <div v-if="orden.tienda_abonada" class="flex justify-between">
          <span class="text-gray-500">Compartida con</span>
          <span class="font-medium text-indigo-700 flex items-center gap-1">
            <span class="inline-block w-2 h-2 rounded-full bg-indigo-400"></span>
            {{ orden.tienda_abonada.nombre }} <span class="text-xs font-normal text-gray-400">(tienda, 50/50)</span>
          </span>
        </div>
        <div class="flex justify-between">
          <span class="text-gray-500">Canal</span>
          <span class="font-medium text-gray-800 capitalize">{{ orden.canal }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-gray-500">Fecha</span>
          <span class="flex items-center gap-2">
            <span class="font-medium text-gray-800">{{ formatDateTime(orden.created_at) }}</span>
            <button
              v-if="auth.usuario?.es_super_admin && !['borrador','cotizacion'].includes(orden.estado)"
              @click="mostrarFechaVenta = true"
              class="text-xs text-blue-600 font-medium hover:text-blue-700 underline decoration-dotted"
            >Cambiar</button>
          </span>
        </div>
        <div v-if="orden.notas" class="flex justify-between">
          <span class="text-gray-500">Notas</span>
          <span class="font-medium text-gray-800 text-right max-w-[60%]">{{ orden.notas }}</span>
        </div>
        <div v-if="orden.ciudad_envio || orden.departamento_envio" class="pt-1">
          <p class="text-xs font-semibold text-gray-500 uppercase mb-1.5">Dirección de envío</p>
          <div class="flex items-start gap-2 bg-blue-50 border border-blue-100 rounded-lg px-3 py-2">
            <svg class="w-4 h-4 text-blue-500 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
              <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
            </svg>
            <div class="text-xs text-blue-700 space-y-0.5">
              <p class="font-medium">
                {{ orden.ciudad_envio }}{{ orden.departamento_envio ? ', ' + orden.departamento_envio : '' }}
              </p>
              <p v-if="orden.direccion_envio" class="text-blue-600">{{ orden.direccion_envio }}</p>
            </div>
          </div>
        </div>
      </div>

      <!-- Consulta de costo -->
      <div v-if="tienePersonalizados" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase flex items-center gap-1.5">
          <CurrencyDollarIcon class="w-3.5 h-3.5" />
          Consulta de costo
        </p>

        <!-- Cargando consulta -->
        <div v-if="cargandoConsulta" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>

        <!-- Estado de la consulta activa -->
        <div v-else-if="consultaActiva" class="flex items-start gap-3">
          <div
            :class="[
              'flex-shrink-0 w-8 h-8 rounded-full flex items-center justify-center',
              consultaActiva.estado === 'pendiente' ? 'bg-amber-100' : 'bg-green-100'
            ]"
          >
            <ClockIcon v-if="consultaActiva.estado === 'pendiente'" class="w-4 h-4 text-amber-600" />
            <CheckCircleIcon v-else class="w-4 h-4 text-green-600" />
          </div>
          <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-gray-800">
              {{ consultaActiva.estado === 'pendiente' ? 'Consulta pendiente' : 'Precio recibido' }}
            </p>
            <p class="text-xs text-gray-400">
              Asignada a {{ consultaActiva.asignado_a?.nombre ?? '—' }}
            </p>
            <div v-if="consultaActiva.estado === 'respondida'" class="space-y-3 mt-1.5">

              <!-- Precios por ítem -->
              <div class="flex flex-wrap gap-1.5">
                <span
                  v-for="item in consultaActiva.items"
                  :key="item.id"
                  class="text-xs bg-green-50 text-green-700 px-2 py-0.5 rounded-full font-medium"
                >
                  {{ item.orden_item?.nombre_custom ?? item.orden_item?.producto?.nombre ?? 'Ítem' }}:
                  {{ new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(item.precio_final) }}
                </span>
              </div>

              <!-- Panel de ajuste de precio -->
              <div
                v-if="orden && orden.estado === 'pendiente_cotizacion'"
                class="border border-amber-200 bg-amber-50 rounded-xl p-3 space-y-2.5"
              >
                <!-- Cabecera con toggle de modo -->
                <div class="flex items-center justify-between">
                  <p class="text-xs font-semibold text-amber-800">Ajustar precio al cliente</p>
                  <button
                    @click="modoAjustePorItem ? salirModoAjustePorItem() : entrarModoAjustePorItem()"
                    class="text-[11px] font-medium underline underline-offset-2 text-amber-700 hover:text-amber-900"
                  >
                    {{ modoAjustePorItem ? '← Volver a % descuento' : 'Ingresar precio exacto' }}
                  </button>
                </div>

                <p v-if="!auth.isSupervisor" class="text-xs text-gray-500">
                  {{ topeRebaja > 0
                    ? `Puedes bajar hasta el ${String(topeRebaja).replace('.', ',')} % de lo que respondió fábrica. Más que eso lo aprueba un supervisor.`
                    : 'Bajar el precio que respondió fábrica lo aprueba un supervisor.' }}
                </p>

                <!-- MODO % descuento global -->
                <template v-if="!modoAjustePorItem">
                  <!-- Botones de descuento rápido -->
                  <div class="flex gap-1.5 flex-wrap">
                    <button
                      v-for="pct in PRESETS_DESCUENTO"
                      :key="pct"
                      @click="seleccionarDescuento(pct)"
                      :class="['px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors',
                        descuentoCotizPct === pct
                          ? 'bg-amber-600 text-white border-amber-600'
                          : 'bg-white text-amber-700 border-amber-300 hover:border-amber-500']"
                    >
                      {{ pct }}%
                    </button>
                    <div class="flex items-center gap-1 bg-white border border-amber-300 rounded-lg px-2 py-1">
                      <input
                        v-numero="'decimal'"
                        :value="descuentoCustom"
                        @input="onCustomDescuento"
                        type="number" min="0.1" max="99" step="0.5" placeholder="Otro"
                        class="w-14 text-xs text-center focus:outline-none bg-transparent"
                      />
                      <span class="text-xs text-amber-600 font-bold">%</span>
                    </div>
                  </div>

                  <!-- Preview -->
                  <div v-if="descuentoCotizPct !== null && descuentoCotizPct > 0" class="space-y-1">
                    <p class="text-[11px] text-amber-700 font-medium">Con {{ descuentoCotizPct }}% de descuento:</p>
                    <div class="flex flex-wrap gap-1.5">
                      <span
                        v-for="item in consultaActiva.items"
                        :key="item.id"
                        class="text-xs bg-white border border-amber-300 text-amber-900 px-2 py-0.5 rounded-full font-medium"
                      >
                        {{ item.orden_item?.nombre_custom ?? item.orden_item?.producto?.nombre ?? 'Ítem' }}:
                        {{ new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(precioAjustado(item.precio_final)) }}
                      </span>
                    </div>
                  </div>

                  <button
                    @click="aplicarAjuste"
                    :disabled="aplicandoAjuste || descuentoCotizPct === null || descuentoCotizPct <= 0"
                    class="w-full bg-amber-600 text-white rounded-lg py-2 text-xs font-bold hover:bg-amber-700 disabled:opacity-40 transition-colors"
                  >
                    {{ aplicandoAjuste ? 'Aplicando...' : descuentoCotizPct ? (rebajaConPermiso ? `Pedir aprobación para bajar ${descuentoCotizPct}%` : `Aplicar descuento del ${descuentoCotizPct}%`) : 'Selecciona un descuento' }}
                  </button>
                </template>

                <!-- MODO precio exacto por ítem -->
                <template v-else>
                  <p class="text-[11px] text-amber-700">Ingresa el precio acordado con el cotizador para cada ítem:</p>
                  <div class="space-y-2">
                    <div
                      v-for="item in consultaActiva.items"
                      :key="item.id"
                      class="flex items-center gap-2 bg-white rounded-lg border border-amber-200 px-3 py-2"
                    >
                      <span class="flex-1 text-xs text-gray-700 font-medium truncate">
                        {{ item.orden_item?.nombre_custom ?? item.orden_item?.producto?.nombre ?? 'Ítem' }}
                      </span>
                      <span class="text-[11px] text-gray-400 line-through flex-shrink-0">
                        {{ new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(item.precio_final) }}
                      </span>
                      <div class="flex items-center gap-0.5 bg-amber-50 border border-amber-300 rounded-lg px-2 py-1 flex-shrink-0">
                        <span class="text-xs text-amber-700 font-bold">$</span>
                        <InputPesos
                          v-model="preciosAjustados[item.id]"
                          class="w-24 text-xs text-right focus:outline-none bg-transparent font-semibold text-amber-900"
              />
                      </div>
                    </div>
                  </div>
                  <button
                    @click="aplicarAjustePorItem"
                    :disabled="aplicandoAjuste"
                    class="w-full bg-amber-600 text-white rounded-lg py-2 text-xs font-bold hover:bg-amber-700 disabled:opacity-40 transition-colors"
                  >
                    {{ aplicandoAjuste ? 'Guardando...' : 'Guardar precios acordados' }}
                  </button>
                </template>
              </div>

              <!-- Confirmar venta -->
              <button
                v-if="orden.estado === 'pendiente_cotizacion'"
                @click="anticipoPctConfirmar = 50; anticipoConfirmar = Math.ceil(totalAcordado * 0.5); showModalConfirmar = true"
                class="w-full bg-green-600 text-white rounded-xl py-2.5 text-sm font-bold hover:bg-green-700 transition-colors flex items-center justify-center gap-2"
              >
                <CheckCircleIcon class="w-4 h-4" />
                El cliente aceptó el precio — confirmar
              </button>
            </div>
          </div>
          <button
            @click="router.push({ name: 'consulta-detalle', params: { id: consultaActiva.id } })"
            class="text-xs text-blue-600 font-medium hover:underline flex-shrink-0"
          >
            Ver →
          </button>
        </div>

        <!-- Sin consulta -->
        <div v-else-if="!cargandoConsulta">
          <p class="text-xs text-gray-400">No se solicitó consulta de costo para esta orden.</p>
        </div>
      </div>

      <!-- Trazabilidad de producción (solo supervisor) -->
      <div v-if="auth.isSupervisor && itemsConProduccion.length > 0" class="bg-white rounded-xl shadow-sm p-4 space-y-4">
        <p class="text-xs font-semibold text-gray-500 uppercase flex items-center gap-1.5">
          <WrenchScrewdriverIcon class="w-3.5 h-3.5" />
          Trazabilidad de producción
        </p>

        <div
          v-for="item in itemsConProduccion"
          :key="item.id"
          class="space-y-2"
          :class="itemsConProduccion.length > 1 ? 'border-b border-gray-100 last:border-0 pb-3 last:pb-0' : ''"
        >
          <p class="text-sm font-semibold text-gray-700">
            {{ item.producto?.nombre ?? item.nombre_custom ?? 'Ítem personalizado' }}
            <span v-if="item.variante_texto" class="text-red-600 font-bold">— {{ textoVariante(item) }}</span>
          </p>

          <!-- Pasos -->
          <div class="space-y-2 ml-1">
            <div
              v-for="paso in item.produccion.pasos"
              :key="paso.id"
              class="flex items-start gap-2.5"
            >
              <!-- Indicador de estado -->
              <div :class="['w-6 h-6 rounded-full flex-shrink-0 flex items-center justify-center', colorPaso(paso.estado)]">
                <CheckCircleIcon v-if="paso.estado === 'completado'" class="w-4 h-4" />
                <span v-else class="text-[10px] font-bold">{{ paso.orden }}</span>
              </div>

              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2">
                  <p class="text-sm font-medium text-gray-700">{{ labelProceso(paso.tipo_proceso) }}</p>
                  <span v-if="paso.estado === 'en_proceso'" class="text-[10px] bg-blue-100 text-blue-700 font-semibold px-1.5 py-0.5 rounded-full">En proceso</span>
                  <span v-else-if="paso.estado === 'pendiente'" class="text-[10px] bg-gray-100 text-gray-500 font-semibold px-1.5 py-0.5 rounded-full">Pendiente</span>
                </div>

                <!-- Mientras se está haciendo: por las manos de quién va -->
                <div v-if="paso.estado === 'en_proceso' && participantesDePaso(paso).length"
                  class="flex items-center gap-1 mt-1 text-xs text-blue-700">
                  <UserGroupIcon class="w-3.5 h-3.5 text-blue-400 flex-shrink-0" />
                  <span class="font-medium truncate">{{ participantesDePaso(paso).map(p => p.nombre).join(', ') }}</span>
                </div>

                <template v-if="paso.estado === 'completado'">
                  <p class="text-xs text-gray-400 mt-0.5">
                    {{ formatDateTime(paso.completado_at) }}
                    <span v-if="horasDePaso(paso) != null">· {{ formatoDuracion(horasDePaso(paso)) }}</span>
                  </p>

                  <!-- Quiénes lo hicieron, con su calificación -->
                  <div v-if="participantesDePaso(paso).length" class="flex flex-wrap items-center gap-1 mt-1">
                    <UserGroupIcon class="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                    <span
                      v-for="(p, i) in participantesDePaso(paso)" :key="i"
                      class="inline-flex items-center gap-1 text-xs bg-gray-100 text-gray-700 rounded-full px-2 py-0.5"
                    >
                      {{ p.nombre }}
                      <span v-if="p.calidad" class="text-amber-500 font-bold">{{ p.calidad }}★</span>
                      <span v-if="p.horas != null" class="text-gray-400">{{ formatoDuracion(p.horas) }}</span>
                    </span>
                  </div>

                  <!-- Quién dio el visto bueno para seguir al siguiente paso -->
                  <p v-if="paso.completado_por" class="text-[11px] text-gray-400 mt-0.5">
                    Autorizó: <span class="font-medium text-gray-500">{{ paso.completado_por.nombre }}</span>
                  </p>
                </template>
              </div>
            </div>

            <!-- Despacho de producción -->
            <div v-if="item.produccion.despachador" class="flex items-start gap-2.5">
              <div class="w-6 h-6 rounded-full flex-shrink-0 bg-purple-100 text-purple-700 flex items-center justify-center">
                <TruckIcon class="w-3.5 h-3.5" />
              </div>
              <div>
                <p class="text-sm font-medium text-gray-700">Despacho de producción</p>
                <p class="text-xs text-gray-600 mt-0.5">
                  {{ item.produccion.despachador.nombre }}
                  <span v-if="item.produccion.fecha_real" class="text-gray-400 ml-1">· {{ formatFecha(item.produccion.fecha_real) }}</span>
                </p>
              </div>
            </div>
          </div>
        </div>

        <!-- Por las manos de quién pasó la orden entera -->
        <div v-if="participantesDeLaOrden.length" class="border-t border-gray-100 pt-3 mt-1">
          <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-2">
            Quiénes trabajaron esta orden
          </p>
          <div class="flex flex-wrap gap-1.5">
            <span
              v-for="p in participantesDeLaOrden" :key="p.nombre"
              class="inline-flex items-center gap-1.5 text-xs bg-gray-50 border border-gray-200 rounded-full px-2.5 py-1"
            >
              <span class="font-medium text-gray-700">{{ p.nombre }}</span>
              <span class="text-gray-400">{{ p.pasos }} paso{{ p.pasos === 1 ? '' : 's' }}</span>
              <span v-if="p.horas > 0" class="text-gray-400">· {{ formatoDuracion(p.horas) }}</span>
            </span>
          </div>
        </div>
      </div>

      <!-- Compartir cotización -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Compartir cotización</p>

        <!-- Aviso informativo: fechas pendientes (ya no bloquea el envío) -->
        <div
          v-if="!todasFechasAsignadas && orden.estado !== 'pendiente_cotizacion'"
          class="flex items-start gap-2 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2.5"
        >
          <CalendarIcon class="w-4 h-4 mt-0.5 text-amber-500 flex-shrink-0" />
          <p class="text-xs text-amber-700 leading-snug">
            {{ orden.es_separado ? 'Esta orden es un separado: todavía no tiene fecha de entrega.' : 'Esta orden quedó sin fecha de entrega — se creó sin fecha prometida al cliente.' }}
            Puedes enviar la cotización igual; el PDF mostrará las fechas pendientes.
          </p>
        </div>

        <template v-if="!['pendiente_cotizacion', 'borrador'].includes(orden.estado)">
          <!-- Con el anexo firmado en el sistema: qué se manda (correo y WhatsApp). -->
          <div v-if="puedeMandarAnexo" class="space-y-1.5">
            <p class="text-xs text-gray-500">Qué mandarle al cliente</p>
            <div class="flex bg-gray-100 rounded-xl p-1" role="tablist">
              <button
                v-for="op in OPCIONES_CORREO"
                :key="op.valor"
                type="button"
                role="tab"
                :aria-selected="documentosCorreo === op.valor"
                @click="documentosCorreo = op.valor"
                :class="[
                  'flex-1 rounded-lg py-1.5 text-xs font-semibold transition-colors',
                  documentosCorreo === op.valor ? 'bg-white shadow-sm text-gray-900' : 'text-gray-500 hover:text-gray-700',
                ]"
              >
                {{ op.texto }}
              </button>
            </div>
            <p class="text-xs text-gray-400">
              {{ documentosCorreo === 'orden'
                ? 'Solo el PDF de la orden.'
                : documentosCorreo === 'anexo'
                  ? 'Solo el anexo firmado' + (orden.anexo_garantia.especiales?.length ? ' y la declaración de diseños especiales.' : '.')
                  : 'La orden y el anexo firmado juntos' + (orden.anexo_garantia.especiales?.length ? ' (y la declaración).' : '.') }}
              <template v-if="documentosCorreo !== 'orden'">Por WhatsApp el anexo va como enlace para descargarlo.</template>
            </p>
          </div>

          <div class="flex gap-2">
            <!-- WhatsApp -->
            <button
              v-if="orden.cliente?.telefono"
              @click="abrirWhatsApp"
              class="flex-1 flex items-center justify-center gap-2 bg-green-500 hover:bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold transition-colors"
            >
              <ChatBubbleLeftEllipsisIcon class="w-4 h-4" />
              WhatsApp
            </button>

            <!-- Email -->
            <button
              v-if="orden.cliente?.email"
              @click="enviarEmail()"
              :disabled="enviandoEmail"
              class="flex-1 flex items-center justify-center gap-2 bg-blue-600 hover:bg-blue-700 disabled:opacity-50 text-white rounded-lg py-2.5 text-sm font-semibold transition-colors"
            >
              <EnvelopeIcon class="w-4 h-4" />
              {{ enviandoEmail ? 'Enviando...' : 'Enviar email' }}
            </button>

            <!-- Si no hay email registrado: opción de ingresar uno -->
            <button
              v-else
              @click="mostrarEmailManual = !mostrarEmailManual"
              class="flex-1 flex items-center justify-center gap-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg py-2.5 text-sm font-semibold transition-colors"
            >
              <EnvelopeIcon class="w-4 h-4" />
              Email manual
            </button>
          </div>

          <!-- Email manual (si el cliente no tiene email guardado) -->
          <div v-if="mostrarEmailManual" class="flex gap-2">
            <input
              v-model="emailManual"
              type="email"
              placeholder="correo@ejemplo.com"
              class="flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
            <button
              @click="enviarEmail(emailManual)"
              :disabled="enviandoEmail || !emailManual"
              class="bg-blue-600 text-white px-4 rounded-lg text-sm font-semibold disabled:opacity-50 hover:bg-blue-700 transition-colors"
            >
              {{ enviandoEmail ? '...' : 'Enviar' }}
            </button>
          </div>

          <!-- Sin teléfono ni email -->
          <p
            v-if="!orden.cliente?.telefono && !orden.cliente?.email"
            class="text-xs text-gray-400 text-center py-1"
          >
            El cliente no tiene teléfono ni email registrado.
          </p>
        </template>
      </div>
      </div>

      <div class="columna">
      <!-- "Lo recoge en la tienda": el camión no la lleva; se entrega desde aquí. -->
      <div v-if="orden.recoge_en_tienda && ESTADOS_ENTREGABLES.includes(orden.estado)"
        class="bg-white border border-blue-200 rounded-xl px-4 py-3 space-y-2">
        <div class="flex items-start gap-3">
          <span class="text-lg leading-none mt-0.5">🏬</span>
          <div class="min-w-0">
            <p class="text-sm font-semibold text-blue-800">El cliente lo recoge en la tienda</p>
            <p class="text-xs text-gray-500 mt-0.5">
              No va en el camión. Cuando llegue, entrégalo con "Entregar ahora": foto, acta y, en la última entrega, el saldo.
            </p>
          </div>
        </div>
        <button
          v-if="orden.puede_editar"
          @click="cambiarRecogeEnTienda(false)"
          :disabled="cambiandoRecoge"
          class="text-xs font-semibold text-gray-600 border border-gray-300 rounded-lg px-3 py-1.5 hover:bg-gray-50 disabled:opacity-50"
        >{{ cambiandoRecoge ? '…' : 'Ya no: que lo lleve el camión' }}</button>
      </div>

      <div v-else-if="puedeOfrecerRecoger"
        class="bg-white border border-gray-200 rounded-xl px-4 py-3 flex items-center justify-between gap-3">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-gray-800">¿El cliente lo recoge en la tienda?</p>
          <p class="text-[11px] text-gray-500">Sale de la cola del camión y lo entregas aquí cuando llegue.</p>
        </div>
        <button
          @click="cambiarRecogeEnTienda(true)"
          :disabled="cambiandoRecoge"
          class="shrink-0 text-xs font-semibold text-blue-700 bg-white border border-blue-300 rounded-lg px-3 py-2 hover:bg-blue-50 disabled:opacity-50"
        >{{ cambiandoRecoge ? '…' : 'Lo recoge' }}</button>
      </div>

      <!-- Entrega: directa (vendedor/supervisor) o en cola para el conductor -->
      <div v-if="orden.estado === 'listo_entrega' || miEntregaDirectaPendiente || puedeEntregarDirecto || puedeMarcarLista || despachoActivo" class="space-y-2">
        <!-- La hoja de entrega para imprimir: la que se lleva el conductor o el
             asesor, con lo que va y lo que se cobra. -->
        <button
          v-if="orden.estado === 'listo_entrega' || puedeEntregarDirecto || miEntregaDirectaPendiente || despachoActivo"
          @click="descargarHojaEntrega"
          :disabled="descargandoHojaEntrega"
          class="w-full flex items-center justify-center gap-2 border border-gray-300 bg-white text-gray-700 rounded-xl py-2.5 text-sm font-semibold hover:bg-gray-50 disabled:opacity-50 transition-colors"
        >
          <IconoS v-if="descargandoHojaEntrega" class="w-4 h-4" />
          <DocumentIcon v-else class="w-4 h-4" />
          {{ descargandoHojaEntrega ? 'Generando...' : 'Imprimir orden de entrega' }}
        </button>
        <!-- Entrega directa: continuar la que ya empecé -->
        <div v-if="miEntregaDirectaPendiente" class="bg-blue-50 border border-blue-200 rounded-xl px-4 py-3 space-y-2">
          <div class="flex items-start gap-3">
            <TruckIcon class="w-5 h-5 mt-0.5 text-blue-600 flex-shrink-0" />
            <div>
              <p class="text-sm font-semibold text-blue-800">Entrega en curso</p>
              <p class="text-xs text-blue-600 mt-0.5">Empezaste una entrega directa de esta orden. Continúa para registrar el pago, las fotos y el acta.</p>
            </div>
          </div>
          <div class="flex gap-2">
            <button
              @click="continuarEntregaDirecta"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2 text-sm font-semibold hover:bg-blue-700 transition-colors"
            >Continuar entrega</button>
            <button
              @click="cancelarMiEntregaDirecta"
              class="rounded-lg border border-gray-300 text-gray-600 px-3 py-2 text-sm font-medium hover:bg-gray-50 transition-colors"
            >Cancelar</button>
          </div>
        </div>

        <!-- Ya llegó todo del almacén: darla por lista para que se pueda
             entregar completa (lo fabricado sin marcar en el taller incluido). -->
        <div v-if="puedeMarcarLista && orden.estado !== 'listo_entrega'" class="bg-white border border-gray-200 rounded-xl px-4 py-3 flex items-center justify-between gap-3">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800">¿Ya llegó todo a la tienda?</p>
            <p class="text-[11px] text-gray-500">Márcala lista para entregar y podrás entregarla completa.</p>
          </div>
          <button
            @click="marcarListaParaEntrega"
            :disabled="marcandoLista"
            class="shrink-0 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-2 hover:bg-emerald-100 disabled:opacity-50"
          >{{ marcandoLista ? '…' : 'Lista para entregar' }}</button>
        </div>

        <!-- Entrega directa: empezarla -->
        <div v-if="!miEntregaDirectaPendiente && puedeEntregarDirecto" class="bg-green-50 border border-green-200 rounded-xl px-4 py-3 space-y-2">
          <div class="flex items-start gap-3">
            <TruckIcon class="w-5 h-5 mt-0.5 text-green-600 flex-shrink-0" />
            <div>
              <p class="text-sm font-semibold text-green-800">
                {{ orden.entrega?.parcial ? 'Falta por entregar' : (orden.estado === 'listo_entrega' ? 'Lista para entregar' : 'Hay productos para entregar') }}
              </p>
              <p class="text-xs text-green-700 mt-0.5">
                <template v-if="orden.estado !== 'listo_entrega'">
                  Lo de catálogo ya se puede entregar aunque el resto siga en el taller.
                </template>
                Puedes entregarla tú mismo: eliges qué va hoy, se pide la foto del producto, el acta de quien recibe y — solo en la última entrega — el saldo.
              </p>
            </div>
          </div>
          <button
            @click="abrirEntregaDirecta"
            :disabled="abriendoEntrega"
            class="w-full bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-50 transition-colors"
          >{{ abriendoEntrega ? 'Abriendo...' : 'Entregar ahora' }}</button>
        </div>

        <!-- Sin entrega directa: espera al conductor -->
        <div v-if="!miEntregaDirectaPendiente && !puedeEntregarDirecto && orden.estado === 'listo_entrega' && (!orden.recoge_en_tienda || avisoDespacho)" class="bg-purple-50 border border-purple-200 rounded-xl px-4 py-3 flex items-start gap-3">
          <TruckIcon class="w-5 h-5 mt-0.5 text-purple-600 flex-shrink-0" />
          <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-purple-800">
              {{ avisoDespacho ? avisoDespacho.titulo : 'Orden en cola de despacho' }}
            </p>
            <p class="text-xs text-purple-600 mt-0.5">
              {{ avisoDespacho
                ? avisoDespacho.texto
                : 'Esta orden está lista para entregar. El supervisor debe asignarla a un conductor desde el módulo de Despacho.' }}
            </p>
            <button
              v-if="avisoDespacho?.puedeCancelar"
              @click="cancelarMiEntregaDirecta"
              class="mt-2 text-xs font-semibold text-purple-700 bg-white border border-purple-300 rounded-lg px-3 py-1.5 hover:bg-purple-100"
            >Cancelar esa entrega</button>
          </div>
        </div>

        <!-- Desmarcarla: el cliente cambió de opinión con el mueble ya
             apartado y listo, y la orden hay que poder editarla otra vez.
             Solo mientras nadie la esté despachando. -->
        <div
          v-if="orden.estado === 'listo_entrega' && auth.isSupervisor && !despachoActivo && !miEntregaDirectaPendiente"
          class="bg-white border border-gray-200 rounded-xl px-4 py-3 flex items-center justify-between gap-3"
        >
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800">¿Ya no va a salir así?</p>
            <p class="text-[11px] text-gray-500">Devuélvela a espera para poder cambiarle productos. Lo apartado se suelta al quitarlo de la orden.</p>
          </div>
          <button
            @click="devolverAEspera"
            :disabled="devolviendoAEspera"
            class="shrink-0 text-xs font-semibold text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 hover:bg-amber-100 disabled:opacity-50"
          >{{ devolviendoAEspera ? '…' : 'Devolver a espera' }}</button>
        </div>
      </div>

      <div
        v-if="orden.estado === 'en_camino'"
        class="bg-purple-50 border border-purple-200 rounded-xl px-4 py-3 flex items-start gap-3"
      >
        <TruckIcon class="w-5 h-5 mt-0.5 text-purple-600 flex-shrink-0" />
        <div>
          <p class="text-sm font-semibold text-purple-800">Orden en ruta de despacho</p>
          <p class="text-xs text-purple-600 mt-0.5">Esta orden fue asignada a un conductor para entrega. El estado se actualizará cuando el conductor la marque como entregada.</p>
        </div>
      </div>

      <!-- Acciones -->
      <div v-if="puedeCambiarEstado || puedePedirCancelar || (tienePersonalizados && !['entregado','cancelado'].includes(orden.estado))" class="space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Acciones</p>


        <!-- Aviso: estado controlado por Producción -->
        <div
          v-if="tienePersonalizados && !['entregado','cancelado'].includes(orden.estado)"
          class="bg-purple-50 border border-purple-200 rounded-xl px-4 py-3 flex items-start gap-3"
        >
          <BuildingOffice2Icon class="w-5 h-5 mt-0.5 text-purple-600 flex-shrink-0" />
          <div>
            <p class="text-sm font-semibold text-purple-800">Avance gestionado desde Producción</p>
            <p class="text-xs text-purple-600 mt-0.5">Esta orden tiene ítems personalizados: el estado se actualiza solo con el avance del taller. Desde aquí solo se puede <strong>cancelar</strong> la orden (se cancela también lo que tenga en producción).</p>
          </div>
        </div>


        <!-- Cambiar estado -->
        <div v-if="puedeCambiarEstado" class="space-y-2">
          <div class="flex gap-2">
            <select
              v-model="nuevoEstado"
              class="flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            >
              <option value="">Cambiar estado...</option>
              <option v-for="opt in opcionesNuevoEstado" :key="opt.value" :value="opt.value">
                {{ opt.label }}
              </option>
            </select>
            <button
              @click="cambiarEstado"
              :disabled="!nuevoEstado || changingEstado"
              class="bg-gray-800 text-white rounded-lg px-4 py-2 text-sm font-semibold hover:bg-gray-900 disabled:opacity-50 transition-colors"
            >Aplicar</button>
          </div>
        </div>

        <!-- El vendedor que la subió: pide que se cancele -->
        <div
          v-if="puedePedirCancelar"
          class="bg-white border border-gray-200 rounded-xl px-4 py-3 flex items-center justify-between gap-3"
        >
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800">¿El cliente ya no la quiere?</p>
            <p class="text-[11px] text-gray-500">Pide que se cancele. Un supervisor lo aprueba y te avisamos.</p>
          </div>
          <button
            @click="pedirCancelar"
            class="shrink-0 text-xs font-semibold text-red-700 bg-white border border-red-300 rounded-lg px-3 py-2 hover:bg-red-50"
          >Pedir cancelar</button>
        </div>
      </div>

      <!-- La orden quedó sin firma del cliente (venta virtual, o creada
           esperando precio): se le manda para que la revise y la firme. -->
      <!-- También si ya tiene firma pero le falta la declaración de diseños
           especiales (se firmó antes de llenar la ficha, o la ficha cambió). -->
      <FirmaRemotaOrden
        v-if="!['cancelado', 'borrador', 'cotizacion'].includes(orden.estado)
          && (!orden.firma_url || (orden.declaracion?.falta && !orden.declaracion_foto_url && orden.estado !== 'entregado'))"
        :orden="orden"
        :puede-editar="puedeEditar"
        @firmada="cargarOrden"
      />

      <!-- ── Lo que se devolvió ─────────────────────────────────────────────
           Queda acá, en la orden, y no en el PDF: esa hoja se la lleva el
           cliente y es el comprobante de lo que compró, no el expediente de lo
           que salió mal. -->
      <div v-if="devoluciones.length" class="bg-white rounded-xl shadow-sm p-4 space-y-3 border border-orange-200">
        <p class="text-xs font-semibold text-orange-700 uppercase flex items-center gap-1.5">
          <ArrowUturnLeftIcon class="w-4 h-4" />
          Devoluciones ({{ devoluciones.length }})
        </p>
        <div v-for="d in devoluciones" :key="d.id" class="border-t border-gray-50 pt-3 first:border-0 first:pt-0">
          <div class="flex items-start gap-3">
            <a v-if="d.foto_url" :href="d.foto_url" target="_blank" rel="noopener" class="shrink-0">
              <img :src="d.foto_url" class="w-14 h-14 rounded-lg object-cover border border-gray-100" />
            </a>
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-gray-800">
                <span v-if="d.cantidad > 1" class="text-orange-700">{{ d.cantidad }}× </span>{{ d.producto }}
              </p>
              <p class="text-xs text-gray-600 mt-0.5">{{ d.motivo }}</p>
              <p class="text-[11px] text-gray-400 mt-0.5">
                Devuelto el {{ fmtFechaCorta(d.fecha) }}<span v-if="d.reportado_por"> · lo trajo {{ d.reportado_por }}</span>
                <span v-if="d.preferencia_cliente"> · el cliente prefiere {{ ({ arreglar: 'que lo arreglen', cambiar_mismo: 'otro igual', cambiar_otro: 'otro producto' })[d.preferencia_cliente] }}</span>
              </p>
              <p
                class="text-[11px] font-medium mt-1"
                :class="{
                  'text-orange-700': d.estado === 'pendiente',
                  'text-blue-700':   d.estado === 'a_produccion',
                  'text-teal-700':   d.estado === 'cambio_mismo' || d.estado === 'cambio',
                  'text-red-700':    d.estado === 'reembolsada',
                }"
              >
                <template v-if="d.estado === 'pendiente'">
                  Esperando que producción decida. Mientras tanto la orden no se puede cerrar ni cambiar.
                  <!-- Antes no llevaba a ningún lado y la orden parecía sin salida (#1231). -->
                  <button v-if="auth.gestionaProduccion" type="button" @click="router.push({ name: 'produccion' })"
                    class="block mt-1 text-blue-600 font-semibold">Resolver en Producción →</button>
                  <span v-else class="block mt-0.5 text-gray-500 font-normal">La resuelve quien gestiona Producción.</span>
                </template>
                <template v-else-if="d.estado === 'reentrega'">
                  Se le vuelve a llevar<span v-if="d.decidido_por"> — {{ d.decidido_por }}</span>
                </template>
                <template v-else-if="d.estado === 'quitada'">
                  Se quitó de la orden: el cliente se queda sin eso<span v-if="d.decidido_por"> — {{ d.decidido_por }}</span>
                </template>
                <template v-else-if="d.estado === 'a_produccion'">
                  Volvió al taller para arreglo<span v-if="d.decidido_por"> — {{ d.decidido_por }}</span>
                </template>
                <template v-else-if="d.estado === 'cambio_mismo'">
                  Se cambió por otra unidad igual<span v-if="d.decidido_por"> — {{ d.decidido_por }}</span>
                </template>
                <template v-else-if="d.estado === 'cambio'">
                  Se cambia por otro producto<span v-if="d.decidido_por"> — {{ d.decidido_por }}</span>
                </template>
                <template v-else>
                  Se canceló y se devolvieron ${{ Math.round(d.monto_devuelto ?? 0).toLocaleString('es-CO') }}<span v-if="d.decidido_por"> — {{ d.decidido_por }}</span>
                </template>
              </p>
              <p v-if="d.notas_decision" class="text-[11px] text-gray-500 italic mt-0.5">{{ d.notas_decision }}</p>
              <!-- Cambio de producto: el mueble que falta traer de la casa, o
                   a dónde llegó. La orden ya cambió; esto es solo el mueble. -->
              <div v-if="d.por_recoger" class="mt-2">
                <RecogidaAcciones v-if="puedeRecoger" :devolucion="d" @cambio="cargarOrden" />
                <p v-else class="text-[11px] font-semibold text-amber-700">
                  Falta recogerlo{{ d.recoger_el ? ` el ${fmtFechaCorta(d.recoger_el)}` : ' con la entrega del nuevo' }}
                  · {{ d.destino === 'merma' ? 'sale como merma' : `va a ${d.tienda_destino}` }}
                </p>
              </div>
              <p v-else-if="d.destino && d.recibido_at" class="text-[11px] text-gray-500 mt-0.5">
                {{ d.destino === 'merma' ? 'Salió como merma' : `Llegó a ${d.tienda_destino}` }}
                el {{ new Date(d.recibido_at).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' }) }}<span v-if="d.recibido_por"> — lo recibió {{ d.recibido_por }}</span>
              </p>
            </div>
          </div>
        </div>
      </div>

      <!-- ── Garantías ───────────────────────────────────────────────────────
           Lo que se dañó después de entregado, con su historia: qué se
           reportó, qué se decidió y cómo terminó. -->
      <div v-if="garantias.length" class="bg-white rounded-xl shadow-sm p-4 space-y-2">
        <p class="text-xs font-semibold text-gray-500 uppercase flex items-center gap-1.5">
          <ShieldCheckIcon class="w-4 h-4" />
          Garantías ({{ garantias.length }})
        </p>
        <GarantiaTarjeta v-for="g in garantias" :key="g.id" :garantia="g" @cambio="cargarOrden" />
      </div>

      <!-- Historial de pagos -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Historial de pagos ({{ orden.pagos?.length ?? 0 }})</p>
        <div v-if="orden.pagos?.length === 0" class="text-sm text-gray-400 text-center py-4">
          No hay pagos registrados.
        </div>
        <div
          v-for="pago in orden.pagos"
          :key="pago.id"
          class="border-b border-gray-100 last:border-0 pb-3 last:pb-0"
        >
          <div class="flex justify-between items-start">
            <div>
              <p class="text-sm font-medium text-gray-800">
                {{ etiquetaPago(pago) }}
              </p>
              <p class="text-xs text-gray-400 capitalize">
                {{ pago.metodo }}
                <span v-if="pago.referencia">{{ pago.metodo ? '· ' : '' }}{{ pago.referencia }}</span>
                <!-- El reembolso de una garantía no se corrige como un abono -->
                <button
                  v-if="puedeCorregirMedio && !['reembolso', 'traslado_saldo'].includes(pago.tipo)"
                  @click="abrirCorregirMedio(pago)"
                  class="ml-1.5 text-blue-600 normal-case hover:underline"
                >corregir</button>
              </p>

              <!-- Sello del cambio: va pegado al pago, no escondido al final -->
              <p
                v-for="c in correccionesDe(pago)"
                :key="c.que"
                class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded px-1.5 py-0.5 mt-1 block w-fit"
              >
                {{ c.que === 'monto' ? 'Monto corregido' : 'Corregido' }} de <strong>{{ valorCorregido(c, c.antes) }}</strong> a
                <strong>{{ valorCorregido(c, c.despues) }}</strong>
                por {{ c.usuario }} · {{ formatDateTime(c.fecha) }}
              </p>
              <p v-if="pago.notas" class="text-xs text-gray-400">{{ pago.notas }}</p>
              <!-- Miniatura de cada comprobante (pedido del usuario, 2026-11-13:
                   "solo aparece Ver comprobante y no la fotico"). Toca y abre el
                   visor con todos; un PDF abre en otra pestaña. -->
              <div v-if="fotosDePago(pago).length" class="flex flex-wrap gap-1.5 mt-1.5">
                <template v-for="(url, i) in fotosDePago(pago)" :key="url">
                  <a
                    v-if="esUrlDePdf(url)"
                    :href="url" target="_blank" rel="noopener" data-sin-visor
                    class="w-14 h-14 rounded-lg border border-gray-200 bg-white flex flex-col items-center justify-center gap-0.5 hover:border-gray-300"
                    :title="`Comprobante ${i + 1} (PDF)`"
                  >
                    <DocumentTextIcon class="w-5 h-5 text-red-600" />
                    <span class="text-[10px] font-semibold text-red-600">PDF</span>
                  </a>
                  <button
                    v-else type="button"
                    @click="verComprobantesPago(pago, url)"
                    class="w-14 h-14 rounded-lg overflow-hidden bg-gray-100 border border-gray-200 hover:opacity-90 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                    :aria-label="fotosDePago(pago).length > 1 ? `Ver comprobante ${i + 1}` : 'Ver comprobante'"
                  >
                    <img :src="cloudinaryOpt(url, 160)" class="w-full h-full object-cover" alt="" loading="lazy" />
                  </button>
                </template>
              </div>
            </div>
            <div class="text-right">
              <!-- Lo que sale (reembolso, saldo pasado a otra orden) no va en verde. -->
              <p :class="['text-sm font-semibold', Number(pago.monto) < 0 ? 'text-red-600' : 'text-green-600']"><MoneyDisplay :amount="pago.monto" /></p>
              <p class="text-xs text-gray-400">{{ formatDateTime(pago.created_at) }}</p>
            </div>
          </div>

          <!-- Indicador de facturación: visible para todos -->
          <div v-if="pago.facturacion_hecha_at" class="mt-2 flex items-center gap-1.5 text-xs text-green-700 bg-green-50 rounded-lg px-2.5 py-1.5 w-fit">
            <CheckBadgeIcon class="w-3.5 h-3.5" />
            Facturado · {{ formatDateTime(pago.facturacion_hecha_at) }}
          </div>

          <!-- Acciones de facturación: solo para el facturador -->
          <div v-else-if="auth.isFacturador" class="mt-2">
            <!-- Tomado por mí → marcar hecha -->
            <button
              v-if="pago.facturacion_tomada_por?.id === auth.usuario?.id"
              @click="doMarcarFacturada(pago.id)"
              :disabled="facturacionLoading[pago.id]"
              class="flex items-center gap-1.5 text-xs font-semibold text-white bg-green-600 hover:bg-green-700 disabled:opacity-50 rounded-lg px-3 py-1.5 transition-colors"
            >
              <CheckBadgeIcon class="w-3.5 h-3.5" />
              {{ facturacionLoading[pago.id] ? 'Guardando...' : 'Marcar factura hecha' }}
            </button>
            <!-- Tomado por otro -->
            <div v-else-if="pago.facturacion_tomada_por" class="flex items-center gap-1.5 text-xs text-amber-700 bg-amber-50 rounded-lg px-2.5 py-1.5 w-fit">
              <LockClosedIcon class="w-3.5 h-3.5" />
              Tomado por {{ pago.facturacion_tomada_por.nombre }}
            </div>
            <!-- Sin tomar → tomar -->
            <button
              v-else
              @click="doTomarFacturacion(pago.id)"
              :disabled="facturacionLoading[pago.id]"
              class="flex items-center gap-1.5 text-xs font-semibold text-blue-700 bg-blue-50 hover:bg-blue-100 disabled:opacity-50 rounded-lg px-3 py-1.5 transition-colors"
            >
              {{ facturacionLoading[pago.id] ? 'Procesando...' : 'Tomar facturación' }}
            </button>
          </div>
        </div>
      </div>

      <!-- Fechas de entrega. Entran solas con lo que el vendedor le prometió al
           cliente; esto es para corregir la que quede mal, no para ponerlas una
           por una. -->
      <div v-if="auth.puedeAsignarFechas && orden.estado !== 'pendiente_cotizacion'" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">
          {{ todasFechasAsignadas ? 'Fechas de entrega' : (orden.es_separado ? 'Separado: sin fecha todavía' : 'Falta la fecha de entrega') }}
        </p>

        <!-- De dónde salió la fecha que está puesta -->
        <div v-if="orden.fecha_sugerida_vendedor" class="bg-blue-50 border border-blue-200 rounded-lg p-3 space-y-2">
          <p class="text-xs text-blue-900">
            <span class="font-semibold">{{ orden.vendedor?.nombre ?? 'El vendedor' }}</span>
            le prometió al cliente el
            <span class="font-semibold">{{ formatFecha(orden.fecha_sugerida_vendedor) }}</span>,
            y esa quedó como fecha de entrega. Cámbiala solo si no se puede cumplir.
          </p>
          <button
            v-if="!fechasIgualesALaPrometida"
            type="button"
            @click="usarFechaSugerida"
            class="w-full text-xs font-semibold py-1.5 rounded-lg bg-blue-600 text-white hover:bg-blue-700 transition-colors"
          >
            Volver a la fecha prometida
          </button>
        </div>

        <!-- Separado (usuario, 2026-12-11): pagó pero todavía no dice para
             cuándo. No sale atrasada; cuando el cliente avise, se le pone la
             fecha aquí y deja de ser separado. -->
        <div v-else-if="orden.es_separado" class="bg-violet-50 border border-violet-200 rounded-lg p-3">
          <p class="text-xs text-violet-900">
            <span class="font-semibold">Es un separado:</span> el cliente pagó pero todavía no dice para cuándo lo quiere.
            No sale atrasada. Cuando avise, ponle la fecha aquí abajo y deja de ser separado.
          </p>
        </div>

        <!-- Sin fecha del vendedor no hay de dónde sacarla: hay que ponerla. -->
        <div v-else-if="!todasFechasAsignadas" class="bg-amber-50 border border-amber-200 rounded-lg p-3">
          <p class="text-xs text-amber-900">
            Esta orden se creó sin fecha prometida al cliente, así que hay que ponerle una.
          </p>
        </div>

        <div
          v-for="item in itemsCambiables"
          :key="item.id"
          class="space-y-1"
        >
          <label class="text-xs font-medium text-gray-600">{{ item.producto?.nombre ?? item.nombre_custom ?? 'Producto personalizado' }}</label>
          <input
            v-model="fechasEdicion[item.id]"
            type="date"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
          />
          <AvisoDiaCerrado :fecha="fechasEdicion[item.id]" que="La entrega" @usar="f => fechasEdicion[item.id] = f" />
        </div>
        <button
          @click="guardarFechas"
          :disabled="guardandoFechas"
          class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
        >
          {{ guardandoFechas ? 'Guardando...' : (todasFechasAsignadas ? 'Guardar cambios' : 'Guardar fechas') }}
        </button>
        <!-- El cliente todavía no sabe para cuándo: quitarle la fecha sin que salga atrasada. -->
        <button
          v-if="!orden.es_separado && !['entregado', 'cancelado', 'borrador', 'cotizacion'].includes(orden.estado)"
          type="button"
          @click="marcarSeparado"
          :disabled="guardandoFechas"
          class="w-full text-xs font-semibold py-2 rounded-lg border border-violet-200 text-violet-700 hover:bg-violet-50 disabled:opacity-50 transition-colors"
        >
          Es un separado: dejarla sin fecha todavía
        </button>
      </div>

      <!-- Entregas realizadas: una por viaje. Se entregan productos, no
           órdenes, así que "el reloj el martes, el comedor el viernes" son dos
           entregas con su acta cada una. Aquí se ven todas, aun con la orden
           todavía abierta. -->
      <div v-if="historialEntregasVisible" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="flex items-center justify-between">
          <p class="text-xs font-semibold text-gray-500 uppercase">Entregas realizadas</p>
          <span v-if="orden.entrega" class="text-[11px] text-gray-500">{{ orden.entrega.entregados }} de {{ orden.entrega.total }} productos</span>
        </div>

        <div
          v-for="e in entregas" :key="e.id"
          class="border border-gray-200 rounded-xl p-3 space-y-1.5"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-gray-800">{{ e.entregado_at ? formatDateTime(e.entregado_at) : '—' }}</p>
              <p class="text-xs text-gray-500">
                {{ e.tipo === 'directa' ? 'Entregó' : 'Conductor' }}: {{ e.quien ?? '—' }}
                <span v-if="e.recibido_por"> · recibió {{ e.recibido_por }}</span>
              </p>
            </div>
            <button
              v-if="e.tiene_acta"
              @click="descargarActaDe(e)"
              :disabled="descargandoActaDe === e.id"
              class="text-xs text-blue-600 font-medium flex items-center gap-1 flex-shrink-0 disabled:opacity-60"
            >
              <IconoS v-if="descargandoActaDe === e.id" class="w-3.5 h-3.5" />
              <ArrowDownTrayIcon v-else class="w-3.5 h-3.5" />
              Acta
            </button>
          </div>

          <p v-if="e.llevo_todo" class="text-xs text-gray-600">Se entregó la orden completa.</p>
          <template v-else>
            <p v-if="e.entregados.length" class="text-xs text-emerald-700">
              ✓ {{ e.entregados.map(l => `${l.nombre} ×${l.cantidad}`).join(', ') }}
            </p>
            <p v-if="e.devueltos.length" class="text-xs text-red-700">
              ↩ Devuelto: {{ e.devueltos.map(l => `${l.nombre} ×${l.cantidad}`).join(', ') }}
            </p>
          </template>

          <p v-if="e.conforme === false" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1">
            Con novedad: {{ e.observaciones || 'sin detalle' }}
          </p>

          <!-- Se entregó por error: deshacerla devuelve todo como estaba -->
          <button
            v-if="e.puede_deshacer"
            @click="deshacerEntregaDe(e)"
            :disabled="deshaciendoEntrega === e.id"
            class="min-h-10 px-3 rounded-lg border border-red-200 text-red-700 text-xs font-semibold hover:bg-red-50 disabled:opacity-50"
          >{{ deshaciendoEntrega === e.id ? 'Deshaciendo…' : 'Deshacer esta entrega' }}</button>
          <p v-else-if="e.firma_omitida_motivo" class="text-xs text-gray-500">Sin firma: {{ e.firma_omitida_motivo }}</p>

          <div v-if="e.foto_producto || e.foto_pago" class="flex flex-wrap gap-2 pt-1">
            <!-- Todas las fotos de lo entregado (una o más por producto) -->
            <img
              v-for="url in urlsFotosProducto(e)" :key="url"
              :src="cloudinaryOpt(url, 200)"
              class="w-14 h-14 object-cover rounded-lg border border-gray-200 cursor-pointer"
              @click="abrirFoto(url)"
            />
            <img v-if="e.foto_pago" :src="cloudinaryOpt(e.foto_pago, 200)" class="w-14 h-14 object-cover rounded-lg border border-gray-200 cursor-pointer" @click="abrirFoto(e.foto_pago)" />
          </div>
        </div>
      </div>

      <!-- Pruebas de Entrega (despacho) -->
      <div v-if="pruebaEntregaVisible" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Pruebas de Entrega</p>

        <div v-if="cargandoDespacho" class="flex justify-center py-4"><IconoS class="w-6 h-6 text-blue-500" /></div>

        <template v-else-if="despachoEntrega">
          <div class="grid grid-cols-2 gap-3">
            <div v-for="(url, i) in urlsFotosProducto(despachoEntrega)" :key="url">
              <p class="text-xs text-gray-500 mb-1">Producto entregado{{ urlsFotosProducto(despachoEntrega).length > 1 ? ` ${i + 1}` : '' }}</p>
              <img
                :src="cloudinaryOpt(url, 600)"
                class="w-full h-32 object-cover rounded-lg border border-gray-200 cursor-pointer"
                @click="abrirFoto(url)"
              />
            </div>
            <div v-if="despachoEntrega.foto_pago">
              <p class="text-xs text-gray-500 mb-1">Comprobante de pago</p>
              <img
                :src="cloudinaryOpt(despachoEntrega.foto_pago, 600)"
                class="w-full h-32 object-cover rounded-lg border border-gray-200 cursor-pointer"
                @click="abrirFoto(despachoEntrega.foto_pago)"
              />
            </div>
          </div>

          <div class="flex items-center justify-between text-sm pt-2 border-t border-gray-100">
            <span class="text-gray-500">{{ despachoEntrega.despacho?.tipo === 'directa' ? 'Entregó' : 'Conductor' }}</span>
            <span class="font-medium text-gray-800">{{ despachoEntrega.despacho?.conductor?.nombre ?? despachoEntrega.despacho?.entregado_por?.nombre ?? '—' }}</span>
          </div>
          <div v-if="despachoEntrega.entregado_at" class="flex items-center justify-between text-sm">
            <span class="text-gray-500">Entregado el</span>
            <span class="font-medium text-gray-800">{{ formatDateTime(despachoEntrega.entregado_at) }}</span>
          </div>

          <!-- ═══════════ ACTA DE SATISFACCIÓN ═══════════ -->
          <div
            v-if="despachoEntrega.firma_recibido_url || despachoEntrega.firma_omitida_motivo"
            class="pt-3 border-t border-gray-100 space-y-2"
          >
            <div class="flex items-center justify-between">
              <p class="text-xs font-semibold text-gray-500 uppercase">Acta de satisfacción</p>
              <button
                v-if="despachoEntrega.firma_recibido_url"
                @click="descargarActa"
                :disabled="descargandoActa"
                class="text-xs text-blue-600 font-medium flex items-center gap-1 disabled:opacity-60"
              >
                <IconoS v-if="descargandoActa" class="w-3.5 h-3.5" />
                <ArrowDownTrayIcon v-else class="w-3.5 h-3.5" />
                {{ descargandoActa ? 'Generando...' : 'PDF' }}
              </button>
            </div>

            <!-- Cómo llegó -->
            <div
              v-if="despachoEntrega.conforme === false"
              class="bg-amber-50 border border-amber-300 rounded-lg p-3 space-y-1.5"
            >
              <p class="text-sm font-semibold text-amber-900 flex items-center gap-1.5">
                <ExclamationTriangleIcon class="w-4 h-4 flex-shrink-0" />
                Recibido con novedad
              </p>
              <p class="text-sm text-amber-800">{{ despachoEntrega.observaciones_entrega }}</p>
              <img
                v-if="despachoEntrega.foto_novedad_url"
                :src="cloudinaryOpt(despachoEntrega.foto_novedad_url, 600)"
                class="w-full h-32 object-cover rounded-lg border border-amber-200 cursor-pointer"
                @click="abrirFoto(despachoEntrega.foto_novedad_url)"
              />
            </div>
            <p v-else-if="despachoEntrega.conforme" class="text-sm text-green-700 flex items-center gap-1.5">
              <CheckCircleIcon class="w-4 h-4 flex-shrink-0" />
              El cliente recibió conforme
            </p>

            <!-- Quién firmó -->
            <div v-if="despachoEntrega.firma_recibido_url" class="flex items-start gap-3">
              <img
                :src="cloudinaryOpt(despachoEntrega.firma_recibido_url, 200)"
                class="h-16 w-32 object-contain bg-white rounded-lg border border-gray-200 cursor-pointer flex-shrink-0"
                @click="abrirFoto(despachoEntrega.firma_recibido_url)"
              />
              <div class="min-w-0 text-sm">
                <p class="font-medium text-gray-800 truncate">{{ despachoEntrega.recibido_por_nombre }}</p>
                <p v-if="despachoEntrega.recibido_por_cedula" class="text-xs text-gray-500">
                  C.C. {{ despachoEntrega.recibido_por_cedula }}
                </p>
                <p class="text-xs text-gray-400">Recibió y firmó</p>
              </div>
            </div>

            <!-- No hubo quien firmara -->
            <div v-else class="bg-gray-100 border border-gray-200 rounded-lg p-2.5">
              <p class="text-xs font-semibold text-gray-700">Se entregó sin firma</p>
              <p class="text-xs text-gray-600 mt-0.5">{{ despachoEntrega.firma_omitida_motivo }}</p>
            </div>
          </div>
        </template>
      </div>

      <!-- Acciones sobre una orden ya entregada (o entregada en parte).
           Van en su propio bloque a proposito: el de "Acciones" de arriba se
           oculta cuando la orden esta entregada y pagada —no hay estado que
           cambiar ni saldo que cobrar— y estos botones son justamente los
           que hacen falta en ese momento. -->
      <div v-if="(auth.isSupervisor && (orden.estado === 'entregado' || puedeCambiarProducto)) || puedeAgregarEntregado" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Después de entregada</p>

        <!-- Al vendedor se le olvidó poner algo que el cliente sí se llevó:
             entra ya entregado y la venta sube. Solo super admin. -->
        <div v-if="puedeAgregarEntregado" class="space-y-1.5">
          <button
            @click="showAgregarEntregado = true"
            class="w-full flex items-center justify-center gap-1.5 text-xs font-semibold text-blue-700 bg-white border border-blue-200 rounded-xl py-2.5 hover:bg-gray-100 transition-colors"
          >
            <PlusCircleIcon class="w-4 h-4" />
            Agregar lo que se olvidó en la orden
          </button>
          <p class="text-[11px] text-gray-400 leading-snug">
            Para lo que el cliente se llevó y no quedó en la orden. Entra ya entregado: la orden sube y sigue entregada.
          </p>
        </div>

        <!-- El cliente devuelve algo que ya recibió porque no le sirvió y lo
             cambia por otra cosa (no es garantía: no se dañó). Distinto de
             revertir: acá la entrega sí ocurrió, y lo que pagó se le abona al
             producto nuevo. -->
        <div v-if="puedeCambiarProducto" class="space-y-1.5">
          <button
            @click="showCambio = true"
            class="w-full flex items-center justify-center gap-1.5 text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-xl py-2.5 hover:bg-amber-100 transition-colors"
          >
            <ArrowUturnLeftIcon class="w-4 h-4" />
            Cambio de producto: el cliente devolvió algo
          </button>
          <p class="text-[11px] text-gray-400 leading-snug">
            Para lo que no le sirvió. Lo devuelto deja de cobrarse y el reemplazo (del catálogo, para fabricar
            o diseño especial) entra de una: si vale más, la venta sube. Si se dañó, usa Garantía.
          </p>
        </div>

        <!-- Deshacer una entrega marcada por error -->
        <div v-if="orden.estado === 'entregado'" class="space-y-2">
          <button
            v-if="!showRevertir"
            @click="showRevertir = true"
            class="text-xs text-gray-500 hover:text-red-600 hover:underline transition-colors"
          >¿Se marcó entregada por error? Revertir</button>

          <div v-else class="bg-red-50 border border-red-200 rounded-xl p-3 space-y-2">
            <p class="text-xs text-red-800 font-semibold">Revertir la entrega</p>
            <p class="text-[11px] text-red-700 leading-snug">
              El producto vuelve al inventario, reservado para esta orden, y la orden
              regresa a «en espera». Queda registrado con tu nombre.
            </p>
            <input
              v-model="motivoRevertir"
              type="text"
              placeholder="¿Por qué se revierte?"
              class="w-full rounded-lg border border-red-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-400"
            />
            <div class="flex gap-2">
              <button
                @click="showRevertir = false; motivoRevertir = ''"
                class="flex-1 py-2 rounded-lg border border-gray-300 text-xs font-semibold text-gray-600"
              >Cancelar</button>
              <button
                @click="doRevertirEntrega"
                :disabled="revirtiendo || motivoRevertir.trim().length < 3"
                class="flex-1 py-2 rounded-lg bg-red-600 text-white text-xs font-semibold hover:bg-red-700 disabled:opacity-40 flex items-center justify-center gap-1.5"
              >
                <IconoS v-if="revirtiendo" class="w-3.5 h-3.5" />
                Revertir entrega
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Chat de dudas de la orden. Quién participa lo decide el servidor
           (vendedores que pueden editarla —también los de la tienda—,
           supervisores y Producción); si no, el chat se esconde solo. -->
      <ChatOrden
        :orden-id="orden.id"
        :estado="orden.estado"
      />

      <!-- Anexo de garantías firmado en el sistema -->
      <div v-if="orden.anexo_garantia" class="bg-white rounded-xl shadow-sm p-4 flex items-center justify-between gap-3">
        <div class="min-w-0">
          <div class="flex items-center gap-1.5">
            <p class="text-xs font-semibold text-gray-500 uppercase">Anexo de garantías</p>
            <span class="text-xs bg-green-100 text-green-700 font-semibold px-2 py-0.5 rounded-full">✓ Firmado</span>
          </div>
          <p class="text-xs text-gray-500 mt-0.5 truncate">
            {{ orden.anexo_garantia.nombre_firmante }}
            · {{ orden.anexo_garantia.modo === 'remoto' ? 'desde su teléfono' : 'en la tienda' }}
            · {{ formatDateTime(orden.anexo_garantia.firmado_at) }}
          </p>
        </div>
        <div class="flex-shrink-0 flex flex-col items-end gap-1">
          <button
            type="button"
            @click="verAnexoGarantia"
            class="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-700 font-medium"
          >
            <ArrowDownTrayIcon class="w-3.5 h-3.5" />
            Ver PDF
          </button>
          <!-- Como imagen, para mandarla por WhatsApp o guardarla en el celular. -->
          <button
            type="button"
            @click="anexoComoImagen"
            :disabled="anexoImagenCargando"
            class="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-700 font-medium disabled:opacity-50"
          >
            <PhotoIcon class="w-3.5 h-3.5" />
            {{ anexoImagenCargando ? 'Preparando…' : 'Imagen' }}
          </button>
        </div>
      </div>

      <!-- Declaración de diseños especiales: la ficha de cada mueble fuera
           del catálogo y si el cliente ya la aprobó y firmó. -->
      <DeclaracionOrden :orden="orden" :puede-editar="puedeEditar" @cambio="cargarOrden" />

      <!-- Foto del anexo firmado -->
      <div v-if="orden.anexo_foto_url" class="bg-white rounded-xl shadow-sm p-4 space-y-2">
        <div class="flex items-center justify-between mb-2">
          <div class="flex items-center gap-1.5">
            <p class="text-xs font-semibold text-gray-500 uppercase">Anexo firmado</p>
            <span class="text-xs bg-green-100 text-green-700 font-semibold px-2 py-0.5 rounded-full">✓ Firmado</span>
          </div>
          <a
            :href="orden.anexo_foto_url"
            target="_blank"
            rel="noopener"
            class="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-700 font-medium"
          >
            <ArrowDownTrayIcon class="w-3.5 h-3.5" />
            Abrir
          </a>
        </div>
        <TarjetaPdf v-if="esUrlDePdf(orden.anexo_foto_url)" :href="orden.anexo_foto_url" nombre="Anexo firmado" />
        <img
          v-else
          :src="cloudinaryOpt(orden.anexo_foto_url, 800)"
          alt="Anexo firmado"
          class="w-full rounded-lg border border-gray-200 object-contain max-h-72 cursor-pointer"
          @click="abrirFoto(orden.anexo_foto_url)"
        />
      </div>

      <!-- Fotos del comprobante: una o varias -->
      <div v-if="fotosComprobante.length" class="bg-white rounded-xl shadow-sm p-4 space-y-2">
        <div class="flex items-center justify-between mb-2">
          <p class="text-xs font-semibold text-gray-500 uppercase">
            Comprobante{{ fotosComprobante.length > 1 ? `s (${fotosComprobante.length})` : '' }}
          </p>
          <a
            v-if="fotosComprobante.length === 1"
            :href="fotosComprobante[0]"
            target="_blank"
            rel="noopener"
            class="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-700 font-medium"
          >
            <ArrowDownTrayIcon class="w-3.5 h-3.5" />
            Abrir
          </a>
        </div>
        <!-- Un comprobante en PDF no se pinta: tarjeta que lo abre en otra pestaña. -->
        <template v-if="fotosComprobante.length === 1">
          <TarjetaPdf v-if="esUrlDePdf(fotosComprobante[0])" :href="fotosComprobante[0]" nombre="Comprobante" />
          <img
            v-else
            :src="cloudinaryOpt(fotosComprobante[0], 800)"
            alt="Comprobante"
            class="w-full rounded-lg border border-gray-200 object-contain max-h-72 cursor-pointer"
            @click="abrirFoto(fotosComprobante[0])"
          />
        </template>
        <div v-else class="grid grid-cols-2 gap-2">
          <template v-for="(url, i) in fotosComprobante" :key="url">
            <TarjetaPdf v-if="esUrlDePdf(url)" :href="url" :nombre="`Comprobante ${i + 1}`" compacta class="!h-40" />
            <img
              v-else
              :src="cloudinaryOpt(url, 600)"
              :alt="`Comprobante ${i + 1}`"
              class="w-full h-40 rounded-lg border border-gray-200 object-cover cursor-pointer"
              @click="abrirFoto(url)"
            />
          </template>
        </div>
      </div>

      <!-- Bonificación: dejar la orden por fuera del pool de la tienda (con motivo). -->
      <div v-if="puedeMarcarPool" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase">Bonificación</p>

        <template v-if="orden.fuera_del_pool">
          <div class="border border-amber-200 rounded-lg p-3 space-y-1">
            <p class="text-xs font-semibold text-amber-700">No suma a la bonificación de la tienda</p>
            <p class="text-xs text-gray-700">
              No cuenta para la meta ni para la bonificación de la tienda y no paga bonificación. Sigue siendo una venta para todo lo demás.
            </p>
            <p v-if="orden.fuera_del_pool_motivo" class="text-xs text-gray-600">
              Motivo: <span class="font-medium">{{ orden.fuera_del_pool_motivo }}</span>
              <template v-if="orden.fuera_del_pool_at"> · {{ formatFecha(orden.fuera_del_pool_at) }}</template>
            </p>
          </div>
          <button
            type="button"
            @click="cambiarFueraDelPool(false)"
            :disabled="guardandoPool"
            class="w-full text-xs font-semibold py-2 rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 disabled:opacity-50"
          >{{ guardandoPool ? 'Guardando…' : 'Volver a sumarla a la bonificación de la tienda' }}</button>
        </template>

        <template v-else>
          <p class="text-xs text-gray-500">
            Suma a la meta y a la bonificación de la tienda como cualquier venta. Si no debe contar (por ejemplo, la vendió alguien de
            fuera del equipo y ya se le pagó aparte), sácala del pool.
          </p>
          <div v-if="formPool" class="space-y-2">
            <textarea
              v-model="motivoPool"
              rows="2"
              maxlength="200"
              placeholder="Motivo (obligatorio). Ej: venta de Jessica, ya se le pagó la bonificación aparte"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
            <div class="flex gap-2">
              <button type="button" @click="formPool = false; motivoPool = ''" class="flex-1 text-xs font-semibold py-2 rounded-lg border border-gray-200 text-gray-600">Cancelar</button>
              <button
                type="button"
                @click="cambiarFueraDelPool(true)"
                :disabled="guardandoPool || !motivoPool.trim()"
                class="flex-1 text-xs font-semibold py-2 rounded-lg bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50"
              >{{ guardandoPool ? 'Guardando…' : 'No sumar a la bonificación de la tienda' }}</button>
            </div>
          </div>
          <button
            v-else
            type="button"
            @click="formPool = true"
            class="w-full text-xs font-semibold py-2 rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50"
          >No sumar a la bonificación de la tienda…</button>
        </template>
      </div>

      <!-- Historial de ediciones -->
      <div v-if="orden.ediciones?.length" class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <p class="text-xs font-semibold text-gray-500 uppercase flex items-center gap-1.5">
          <ClockIcon class="w-3.5 h-3.5" />
          Historial de ediciones ({{ orden.ediciones.length }})
        </p>
        <div class="max-h-72 overflow-y-auto space-y-3 pr-1 -mr-1">
          <div
            v-for="edicion in orden.ediciones"
            :key="edicion.id"
            class="border-b border-gray-100 last:border-0 pb-3 last:pb-0"
          >
            <div class="flex justify-between items-center mb-1.5">
              <span class="text-xs font-semibold text-gray-700">{{ edicion.usuario?.nombre }}</span>
              <span class="text-[11px] text-gray-400">{{ formatDateTime(edicion.created_at) }}</span>
            </div>
            <ul class="space-y-1.5">
              <li v-for="cambio in edicion.cambios" :key="cambio.campo" class="text-xs text-gray-600 leading-snug">
                <!-- Un cambio de dinero pedido por un vendedor y respondido por
                     un supervisor: quién, por qué, con qué soporte y qué cambió. -->
                <div v-if="cambio.tipo === 'aprobacion_dinero' || cambio.tipo === 'rechazo_dinero'"
                  :class="['rounded-lg border px-3 py-2.5 space-y-1.5',
                    cambio.tipo === 'aprobacion_dinero' ? 'bg-green-50 border-green-200' : 'bg-red-50 border-red-200']">
                  <p :class="['text-xs font-bold', cambio.tipo === 'aprobacion_dinero' ? 'text-green-800' : 'text-red-800']">
                    {{ cambio.label ?? (cambio.tipo === 'aprobacion_dinero' ? 'Cambio de dinero aprobado' : 'Cambio de dinero rechazado') }}
                    por {{ cambio.revisado_por }}
                  </p>
                  <p class="text-[11px] text-gray-600">
                    Lo pidió <span class="font-semibold">{{ cambio.solicitado_por }}</span>
                    <span v-if="cambio.solicitado_at"> · {{ formatDateTime(cambio.solicitado_at) }}</span>
                  </p>
                  <ul class="space-y-0.5">
                    <li v-for="(c, i) in cambio.cambios ?? []" :key="i">
                      <span class="font-medium text-gray-700">{{ c.label }}:</span>
                      <span class="text-red-500 line-through ml-1">{{ formatCambioVal(c.antes) }}</span>
                      <span class="mx-1 text-gray-400">→</span>
                      <span :class="cambio.tipo === 'aprobacion_dinero' ? 'text-green-700' : 'text-gray-500'">{{ formatCambioVal(c.despues) }}</span>
                      <PapelAntesDespues :cambio="c" chica class="my-1" />
                    </li>
                  </ul>
                  <p class="text-[11px] text-gray-700"><span class="font-semibold">Motivo:</span> {{ cambio.motivo }}</p>
                  <p v-if="cambio.respuesta" class="text-[11px] text-red-800"><span class="font-semibold">Por qué no:</span> {{ cambio.respuesta }}</p>
                  <div v-if="cambio.soportes?.length" class="flex flex-wrap gap-1.5 pt-0.5">
                    <a v-for="(url, i) in cambio.soportes" :key="url" :href="url" target="_blank" rel="noopener"
                      :aria-label="`Ver soporte ${i + 1}`"
                      class="w-12 h-12 rounded-md overflow-hidden border border-gray-200 bg-white">
                      <img :src="cloudinaryOpt(url, 96)" alt="" class="w-full h-full object-cover" />
                    </a>
                  </div>
                </div>

                <template v-else>
                <span class="font-medium">{{ cambio.label }}</span>

                <!-- Specs: solo los campos que de verdad cambiaron. Antes se
                     volcaba el objeto entero de los dos lados, así que por
                     corregir una palabra salía un párrafo repetido dos veces. -->
                <ul v-if="detalleCambio(cambio).length" class="mt-0.5 ml-2 space-y-1">
                  <li v-for="d in detalleCambio(cambio)" :key="d.label">
                    <span class="text-gray-500">{{ d.label }}:</span>
                    <template v-if="d.largo">
                      <p class="text-red-500 line-through break-words">{{ d.antes }}</p>
                      <p class="text-green-700 break-words">{{ d.despues }}</p>
                    </template>
                    <template v-else>
                      <span class="text-red-500 line-through ml-1">{{ d.antes }}</span>
                      <span class="mx-1 text-gray-400">→</span>
                      <span class="text-green-700">{{ d.despues }}</span>
                    </template>
                  </li>
                </ul>

                <!-- Valor suelto (precio, notas, fecha…) -->
                <template v-else-if="!esCambioDeObjeto(cambio)">
                  <span class="text-red-500 line-through ml-1">{{ formatCambioVal(cambio.antes) }}</span>
                  <span class="mx-1 text-gray-400">→</span>
                  <span class="text-green-700">{{ formatCambioVal(cambio.despues) }}</span>
                </template>

                <span v-else class="text-gray-400 ml-1">— sin cambios visibles</span>
                <PapelAntesDespues :cambio="cambio" chica class="mt-1" />
                </template>
              </li>
            </ul>
          </div>
        </div>
      </div>

      <!-- Eliminar la orden (solo supervisor). Abajo de todo y discreto: es
           para la venta repetida o de prueba, no para el día a día. -->
      <div v-if="puedeEliminarOrden" class="bg-white rounded-xl shadow-sm p-4 flex items-center justify-between gap-3 border border-red-100">
        <div class="min-w-0">
          <p class="text-xs font-semibold text-red-700 uppercase">Eliminar orden</p>
          <p class="text-[11px] text-gray-500 leading-snug">
            Si se subió dos veces o era de prueba. Se borra con sus pagos y bonificaciones, y queda constancia.
          </p>
        </div>
        <button
          @click="abrirEliminar"
          class="shrink-0 text-sm font-semibold text-red-600 border border-red-200 rounded-lg px-3 py-1.5 hover:bg-red-50"
        >Eliminar</button>
      </div>
      </div>
      </div>
    </template>

    <!-- Modal: agregar lo que se olvidó a una orden entregada (super admin) -->
    <AgregarEntregadoModal
      v-if="showAgregarEntregado && orden"
      :orden="orden"
      @cerrar="showAgregarEntregado = false"
      @hecho="onAgregadoEntregado"
    />

    <!-- Modal: garantía de algo ya entregado -->
    <CambioProductoModal
      v-if="showCambio && orden"
      :orden="orden"
      @cerrar="showCambio = false"
      @hecho="onCambioHecho"
    />

    <ReportarGarantiaModal
      v-if="garantiaItem"
      :item="garantiaItem"
      :orden="orden"
      @cerrar="garantiaItem = null"
      @guardada="garantiaGuardada"
    />

    <!-- Modal: reportar un producto dañado antes de entregarlo -->
    <!-- Definir la tela de lo que se vendió solo con la medida, y reportar un
         daño. Cada modal en su propio <Transition>: con dos hijos (o un
         comentario adentro) la pantalla no compila en desarrollo. -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="telaItem" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="telaItem = null">
          <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md shadow-xl max-h-[85vh] flex flex-col">
            <div class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
              <div class="min-w-0 flex-1">
                <p class="font-semibold text-gray-800 truncate">Definir tela</p>
                <p class="text-[11px] text-gray-400 truncate">{{ telaItem.producto?.nombre }} · {{ telaItem.variante_texto }}</p>
              </div>
              <button @click="telaItem = null" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>
            <div class="flex-1 min-h-0 overflow-y-auto px-5 py-3 space-y-2">
              <AppSpinner v-if="telaCargando" />
              <template v-else>
                <button
                  v-for="v in telaOpciones"
                  :key="v.id"
                  type="button"
                  :disabled="v.stock_libre <= 0"
                  @click="telaElegida = v.id"
                  :class="['w-full text-left px-3 py-2.5 rounded-xl border text-sm transition-colors',
                    telaElegida === v.id ? 'border-blue-500 bg-blue-50 text-blue-700 font-medium'
                      : v.stock_libre > 0 ? 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
                      : 'border-gray-100 bg-gray-50 text-gray-300 cursor-not-allowed']"
                >
                  <span v-if="v.marca" class="text-xs text-gray-400">{{ v.marca }} · </span>
                  <span class="font-medium">{{ v.marca_tela }}</span>
                  <span v-if="v.nombre_color"> · {{ v.nombre_color }}</span>
                  <span :class="['text-xs ml-2 font-semibold', v.stock_libre > 0 ? 'text-green-600' : 'text-red-400']">
                    {{ v.stock_libre > 0 ? `${v.stock_libre} disponible${v.stock_libre > 1 ? 's' : ''}` : 'Sin stock' }}
                  </span>
                </button>
                <p v-if="!telaOpciones.length" class="text-xs text-gray-400 text-center py-4">
                  Este producto no tiene telas registradas en esa tienda.
                </p>
              </template>
            </div>
            <div class="px-5 py-3 border-t border-gray-100">
              <button
                type="button"
                @click="guardarTela"
                :disabled="!telaElegida || telaGuardando"
                class="w-full bg-blue-600 text-white rounded-lg py-2.5 text-xs font-semibold hover:bg-blue-700 disabled:opacity-50"
              >{{ telaGuardando ? 'Guardando...' : 'Guardar tela' }}</button>
            </div>
          </div>
        </div>
      </Transition>

      <Transition
        enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="danoItem" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="danoItem = null">
          <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md shadow-2xl max-h-[92vh] flex flex-col">
            <!-- Encabezado -->
            <div class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
              <div class="w-10 h-10 rounded-xl bg-orange-100 flex items-center justify-center shrink-0">
                <ExclamationTriangleIcon class="w-5 h-5 text-orange-700" />
              </div>
              <div class="min-w-0 flex-1">
                <p class="font-semibold text-gray-800 truncate">Reportar producto dañado</p>
                <p class="text-[11px] text-gray-400 truncate">{{ danoItem.producto?.nombre ?? danoItem.nombre_custom }} · {{ orden.referencia }}</p>
              </div>
              <button @click="danoItem = null" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-4 overflow-y-auto">
              <p class="text-xs text-gray-500 bg-gray-50 border border-gray-200 rounded-xl px-3 py-2 leading-snug">
                Queda registrado en la orden y le llega a producción, que decide si se arregla, se cambia por otro igual o por otro producto. El producto no se entrega hasta que se decida.
              </p>

              <!-- Cuántas -->
              <div v-if="danoItem.cantidad > 1">
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuántas unidades se dañaron?</label>
                <div class="flex items-center gap-2">
                  <button type="button" @click="danoCantidad = Math.max(1, danoCantidad - 1)" class="w-9 h-9 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50">−</button>
                  <span class="w-10 text-center text-sm font-bold text-gray-800">{{ danoCantidad }}</span>
                  <button type="button" @click="danoCantidad = Math.min(danoItem.cantidad, danoCantidad + 1)" class="w-9 h-9 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50">+</button>
                  <span class="text-[11px] text-gray-400 ml-1">de {{ danoItem.cantidad }}</span>
                </div>
              </div>

              <!-- Qué pasó -->
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Qué le pasó? <span class="text-red-500">*</span></label>
                <textarea
                  v-model="danoMotivo"
                  rows="2"
                  placeholder="Ej. llegó del taller con la laca rayada en la tapa"
                  class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 resize-none focus:outline-none focus:ring-2 focus:ring-orange-400 focus:border-transparent"
                />
              </div>

              <!-- Foto -->
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">Foto del daño <span class="font-normal text-gray-400">— opcional, pero ayuda a decidir</span></label>
                <div v-if="danoFotoPreview" class="relative">
                  <img :src="danoFotoPreview" class="w-full h-40 object-cover rounded-xl border border-gray-200" />
                  <button type="button" @click="quitarDanoFoto" class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow">
                    <XMarkIcon class="w-3.5 h-3.5" />
                  </button>
                </div>
                <label v-else class="flex flex-col items-center gap-1.5 border-2 border-dashed border-orange-200 rounded-xl p-4 cursor-pointer hover:border-orange-400 hover:bg-orange-50/50 transition-colors">
                  <span class="text-2xl">📷</span>
                  <span class="text-xs text-gray-500">Toca para tomar o subir una foto</span>
                  <input type="file" accept="image/*" capture="environment" @change="onDanoFoto" class="hidden" />
                </label>
              </div>

              <!-- Qué prefiere el cliente -->
              <div>
                <label class="block text-xs font-semibold text-gray-500 mb-1.5">
                  ¿Qué prefiere el cliente? <span class="font-normal text-gray-400">— si ya se le preguntó</span>
                </label>
                <div class="grid grid-cols-1 gap-1.5">
                  <button
                    v-for="op in PREFERENCIAS_DANO" :key="op.v"
                    type="button"
                    @click="danoPreferencia = danoPreferencia === op.v ? '' : op.v"
                    :class="['text-left rounded-xl px-3 py-2.5 border-2 transition-colors',
                      danoPreferencia === op.v ? 'bg-orange-50 border-orange-400' : 'bg-white border-gray-200 hover:border-gray-300']"
                  >
                    <span class="flex items-center gap-2">
                      <span :class="['w-4 h-4 rounded-full border-2 shrink-0 flex items-center justify-center', danoPreferencia === op.v ? 'border-orange-500' : 'border-gray-300']">
                        <span v-if="danoPreferencia === op.v" class="w-2 h-2 rounded-full bg-orange-500" />
                      </span>
                      <span class="text-sm font-semibold text-gray-800">{{ op.t }}</span>
                    </span>
                    <span class="block text-[11px] text-gray-500 leading-snug mt-0.5 ml-6">{{ op.d }}</span>
                  </button>
                </div>
                <p class="text-[11px] text-gray-400 mt-1.5">Sin marcar nada, producción decide. Lo que escoja el cliente es una sugerencia: la decisión es del supervisor.</p>
              </div>
            </div>

            <div class="flex gap-2.5 p-5 pt-3 border-t border-gray-100">
              <button @click="danoItem = null" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
              <button
                @click="guardarDano" :disabled="danoGuardando || danoMotivo.trim().length < 3"
                class="flex-1 bg-orange-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-orange-700 transition-colors disabled:opacity-50"
              >
                {{ danoGuardando ? 'Guardando...' : 'Reportar daño' }}
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Modal: corregir un pago (monto y medio) -->
    <Teleport to="body">
      <Transition
        enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
      >
        <div v-if="pagoCorrigiendo" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="pagoCorrigiendo = null">
          <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-md shadow-2xl max-h-[92dvh] flex flex-col">
            <!-- Encabezado -->
            <div class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
              <div class="w-10 h-10 rounded-xl bg-blue-100 flex items-center justify-center shrink-0">
                <BanknotesIcon class="w-5 h-5 text-blue-700" />
              </div>
              <div class="min-w-0 flex-1">
                <p class="font-semibold text-gray-800 truncate">
                  Corregir {{ (tipoPagoLabel[pagoCorrigiendo.tipo] ?? pagoCorrigiendo.tipo ?? 'pago').toLowerCase() }}
                </p>
                <p class="text-[11px] text-gray-400 truncate">{{ orden.referencia }} · {{ formatDateTime(pagoCorrigiendo.created_at) }}</p>
              </div>
              <button @click="pagoCorrigiendo = null" aria-label="Cerrar" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition-colors shrink-0">
                <XMarkIcon class="w-5 h-5" />
              </button>
            </div>

            <div class="p-5 space-y-4 overflow-y-auto">
              <!-- Cómo está hoy -->
              <div class="flex items-center justify-between gap-3 bg-gray-50 border border-gray-200 rounded-xl px-4 py-3">
                <div class="min-w-0">
                  <p class="text-[11px] font-semibold text-gray-400 uppercase tracking-wide">Registrado</p>
                  <p class="text-sm text-gray-600 truncate">
                    {{ mediosPago.find(m => m.valor === pagoCorrigiendo.metodo)?.nombre ?? pagoCorrigiendo.metodo ?? '—' }}
                    <span v-if="pagoCorrigiendo.referencia" class="text-gray-400">· {{ pagoCorrigiendo.referencia }}</span>
                  </p>
                </div>
                <p class="text-lg font-bold text-gray-800 shrink-0"><MoneyDisplay :amount="pagoCorrigiendo.monto" /></p>
              </div>

              <!-- Monto -->
              <div>
                <label for="corregir-monto" class="block text-xs font-semibold text-gray-500 mb-1.5">Monto</label>
                <div class="relative">
                  <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-semibold text-gray-400 pointer-events-none">$</span>
                  <InputPesos
                    id="corregir-monto" v-model="montoNuevo" :disabled="!puedeCorregirMonto"
                    class="w-full border border-gray-200 rounded-xl pl-7 pr-3 py-2.5 text-base font-semibold text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent disabled:bg-gray-50 disabled:text-gray-400"
                  />
                </div>
                <p v-if="!puedeCorregirMonto" class="flex items-start gap-1.5 text-[11px] text-gray-400 mt-1.5 leading-snug">
                  <LockClosedIcon class="w-3.5 h-3.5 shrink-0 mt-px" />
                  La orden ya se entregó: el monto no se cambia, solo cómo se pagó.
                </p>
                <p v-else class="text-[11px] text-gray-400 mt-1.5">
                  Con los demás pagos, este puede ser hasta <span class="font-semibold text-gray-500"><MoneyDisplay :amount="maximoDelPago" /></span>.
                </p>
              </div>

              <!-- Medio -->
              <div>
                <p class="text-xs font-semibold text-gray-500 mb-1.5">Se pagó con</p>
                <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Se pagó con">
                  <button
                    v-for="m in mediosPago" :key="m.valor" type="button"
                    role="radio" :aria-checked="medioNuevo === m.valor"
                    @click="medioNuevo = m.valor"
                    :class="[
                      'rounded-xl border px-3 py-2.5 text-sm font-semibold text-left transition-colors',
                      m.valor === 'otro' ? 'col-span-2' : '',
                      medioNuevo === m.valor
                        ? 'border-blue-600 bg-blue-50 text-blue-700 ring-1 ring-blue-600'
                        : 'border-gray-200 text-gray-600 hover:bg-gray-50',
                    ]"
                  >
                    {{ m.nombre }}
                    <span v-if="m.valor === pagoCorrigiendo.metodo" class="ml-1 text-[10px] font-medium text-gray-400">(actual)</span>
                  </button>
                </div>
                <p v-if="correccionPierdeDescuento" class="text-xs text-red-700 bg-red-50 border border-red-200 rounded-xl px-3 py-2 mt-2 leading-snug">
                  Esta orden tiene <MoneyDisplay :amount="orden.descuento_condicionado" /> de descuento por pagar en
                  efectivo o transferencia. Con {{ medioNuevo === 'tarjeta' ? 'tarjeta' : medioNuevo === 'addi' ? 'Addi' : 'otro medio' }}
                  se pierde y el total sube a
                  <strong><MoneyDisplay :amount="Number(orden.valor_total) + Number(orden.descuento_condicionado)" /></strong>.
                </p>
                <p v-else-if="correccionRecuperaDescuento" class="text-xs text-green-800 bg-green-50 border border-green-200 rounded-xl px-3 py-2 mt-2 leading-snug">
                  Esta orden perdió el descuento por pagar con tarjeta. Si en realidad se pagó en
                  {{ medioNuevo === 'efectivo' ? 'efectivo' : 'transferencia' }}, el descuento vuelve y el total baja
                  (si el cliente ya pagó el precio completo, se corrige solo el medio).
                </p>
              </div>

              <!-- Referencia -->
              <div v-if="medioNuevo !== 'efectivo'">
                <label for="corregir-referencia" class="block text-xs font-semibold text-gray-500 mb-1.5">
                  Referencia <span class="font-normal text-gray-400">(opcional)</span>
                </label>
                <input
                  id="corregir-referencia" v-model="referenciaNueva" placeholder="Número de transacción"
                  class="w-full border border-gray-200 rounded-xl px-3 py-2.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                />
              </div>

              <!-- Qué pasa al guardar -->
              <div class="rounded-xl border border-gray-200 divide-y divide-gray-100 text-xs leading-snug">
                <p v-if="correccionVaAAprobacion" class="flex items-start gap-2 px-3 py-2.5 text-amber-700">
                  <ClockIcon class="w-4 h-4 shrink-0" />
                  <span>Cambiar el monto o el medio lo aprueba un supervisor: al continuar te pedimos
                  el motivo y una foto de soporte. Hasta que lo apruebe, el pago sigue como está.</span>
                </p>
                <p v-else class="flex items-start gap-2 px-3 py-2.5 text-gray-600">
                  <CheckCircleIcon class="w-4 h-4 shrink-0 text-green-600" />
                  <span>Al guardar, la caja de la tienda, el saldo y la bonificación se ajustan solos.
                  No necesitas registrar ningún egreso.</span>
                </p>
                <p class="flex items-start gap-2 px-3 py-2.5 text-gray-500">
                  <PencilSquareIcon class="w-4 h-4 shrink-0 text-gray-400" />
                  <span>El cambio queda firmado con tu nombre y la hora, visible en la orden. No se puede borrar.</span>
                </p>
              </div>
            </div>

            <div class="flex gap-2.5 p-5 pt-3 border-t border-gray-100">
              <button @click="pagoCorrigiendo = null" class="flex-1 bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200 transition-colors">Cancelar</button>
              <button
                @click="guardarMedio" :disabled="guardandoMedio"
                class="flex-1 bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 transition-colors disabled:opacity-50"
              >{{ guardandoMedio ? 'Guardando...' : (correccionVaAAprobacion ? 'Continuar' : 'Guardar') }}</button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>

    <!-- Modal de pago -->
    <!-- Entrega directa: la misma pantalla del conductor -->
    <EntregaDetalleModal
      v-if="entregaModalId"
      :despacho-item-id="entregaModalId"
      @cerrar="cerrarEntregaModal"
      @entregado="trasEntregaDirecta"
    />

    <!-- La orden de entrega: vista previa y descarga -->
    <OrdenEntregaVistaPrevia
      v-if="hojaEntregaAbierta && orden"
      :orden-id="orden.id"
      :entrega-id="despachoActivo?.id ?? null"
      @cerrar="hojaEntregaAbierta = false"
    />

    <RegistroPagoModal
      v-if="orden"
      :show="showPagoModal"
      :orden-id="orden.id"
      :valor-total="Number(orden.valor_total)"
      :saldo-pendiente="Number(orden.saldo_pendiente)"
      :tienda-orden-id="orden.tienda_id"
      :tienda-orden-nombre="orden.tienda?.nombre ?? ''"
      :cajas="orden.cajas_para_cobrar ?? null"
      @close="showPagoModal = false"
      @pago-registrado="onPagoRegistrado"
    />

    <!-- Modal de edición -->
    <EditarOrdenModal
      v-if="orden"
      :show="showEditarModal"
      :orden="orden"
      :solo-papeles="soloPapeles"
      @close="showEditarModal = false"
      @guardado="onOrdenEditada"
    />

    <!-- Atajo desde un producto: cambiarlo o quitarlo -->
    <EditarOrdenModal
      v-if="orden"
      :show="!!atajoProducto"
      :orden="orden"
      :atajo="atajoProducto"
      @close="atajoProducto = null"
      @pago-fallido="showPagoModal = true"
      @guardado="onOrdenEditada"
    />

    <!-- Orden vencida para el vendedor: solo pedir un cambio de dinero. -->
    <PedirCambioDineroModal
      v-if="orden"
      :show="showPedirDinero"
      :orden="orden"
      @close="showPedirDinero = false"
      @enviada="cargarSolicitudes()"
    />

    <PedirProductosModal
      v-if="showPedirProductos && orden"
      :orden="orden"
      @cerrar="showPedirProductos = false"
      @enviada="showPedirProductos = false; cargarSolicitudes()"
    />

    <!-- Fecha de la venta (solo super admin): vendida el 31, subida el 1. -->
    <CambiarFechaVentaModal
      :show="mostrarFechaVenta"
      :orden="orden"
      @close="mostrarFechaVenta = false"
      @guardada="cargarOrden()"
    />

    <!-- Corregir el medio de un pago, cuando lo hace un vendedor: a aprobación. -->
    <SolicitarCambioModal
      v-if="orden"
      :show="!!solicitudPago"
      :orden-id="orden.id"
      :cambios="solicitudPago?.cambios ?? []"
      :pedido="solicitudPago?.pedido ?? {}"
      :cancelacion="!!solicitudPago?.cancelacion"
      @close="solicitudPago = null"
      @enviada="solicitudPago = null; cargarSolicitudes()"
    />

    <!-- Modal confirmar cotización (firma + anticipo) -->
    <Transition name="fade">
      <div v-if="showModalConfirmar" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="showModalConfirmar = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4 max-h-[90vh] overflow-y-auto">
          <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
            <CheckCircleIcon class="w-5 h-5 text-green-600" />
            Confirmar precio aceptado
          </h3>

          <!-- Foto del anexo firmado (solo si canal físico) -->
          <div v-if="pideFotoAnexo" class="space-y-1">
            <label class="block text-xs font-semibold text-gray-600 uppercase">
              Foto del anexo firmado
              <span v-if="exigeFotoAnexo" class="text-red-500">*</span>
              <span v-else class="normal-case font-normal text-gray-400">(opcional en restauración)</span>
            </label>
            <div v-if="anexoConfirmarFile" class="space-y-1.5">
              <div class="relative">
                <img
                  :src="anexoConfirmarPreview"
                  class="w-full rounded-xl border-2 border-gray-200 object-contain bg-gray-50 max-h-40"
                />
                <button
                  @click="quitarAnexoConfirmar"
                  class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow"
                >
                  <XMarkIcon class="w-3.5 h-3.5" />
                </button>
              </div>
              <p class="text-xs text-gray-400 truncate">{{ anexoConfirmarFile.name }}</p>
            </div>
            <label v-else class="flex flex-col items-center gap-2 border-2 border-dashed border-gray-300 rounded-xl p-4 cursor-pointer hover:border-green-400 hover:bg-green-50 transition-colors">
              <DocumentIcon class="w-7 h-7 text-gray-300" />
              <span class="text-sm text-gray-500">Toca para adjuntar el anexo</span>
              <input type="file" accept="image/*" @change="onAnexoConfirmarChange" class="hidden" />
            </label>
          </div>

          <!-- Declaración de diseños especiales en papel (si no la firmó en el sistema) -->
          <div v-if="exigeFotoDeclaracion" class="space-y-1">
            <label class="block text-xs font-semibold text-gray-600 uppercase">
              Foto de la declaración de diseños especiales <span class="text-red-500">*</span>
            </label>
            <p class="text-[11px] text-gray-500">O mándasela a firmar desde la orden (con la ficha y los bocetos) y confirma cuando firme.</p>
            <div v-if="declaracionConfirmarFile" class="relative">
              <img :src="declaracionConfirmarPreview" class="w-full rounded-xl border-2 border-gray-200 object-contain bg-gray-50 max-h-40" />
              <button @click="quitarDeclaracionConfirmar" class="absolute top-2 right-2 bg-red-500 text-white rounded-full p-1.5 shadow" aria-label="Quitar la foto">
                <XMarkIcon class="w-3.5 h-3.5" />
              </button>
            </div>
            <label v-else class="flex flex-col items-center gap-2 border-2 border-dashed border-gray-300 rounded-xl p-4 cursor-pointer hover:border-green-400 hover:bg-green-50 transition-colors">
              <DocumentIcon class="w-7 h-7 text-gray-300" />
              <span class="text-sm text-gray-500">Toca para adjuntar la declaración</span>
              <input type="file" accept="image/*" @change="onDeclaracionConfirmarChange" class="hidden" />
            </label>
          </div>
          <p v-else class="text-xs text-gray-400 bg-gray-50 rounded-lg px-3 py-2">
            El comprobante de pago será subido por el conductor al momento de la entrega.
          </p>

          <!-- Firma -->
          <div class="space-y-1">
            <label class="block text-xs font-semibold text-gray-600 uppercase">
              Firma del cliente <span class="text-red-500">*</span>
            </label>
            <p v-if="firmoADistancia" class="text-xs text-green-700 bg-green-50 border border-green-200 rounded-lg px-3 py-2">
              El cliente ya revisó y firmó esta orden a distancia. No hace falta firmar otra vez.
            </p>
            <template v-else>
              <FirmaCanvas v-model="firmaConfirmarBlob" />
              <p v-if="!firmaConfirmarBlob" class="text-xs text-amber-600">Se requiere la firma para confirmar.</p>
            </template>
          </div>

          <!-- Anticipo -->
          <div class="space-y-2">
            <label class="block text-xs font-semibold text-gray-600 uppercase">Anticipo</label>

            <!-- Total acordado -->
            <div class="flex justify-between text-sm bg-gray-50 rounded-lg px-3 py-2">
              <span class="text-gray-500">Total acordado</span>
              <span class="font-bold text-gray-800">
                {{ new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(totalAcordado) }}
              </span>
            </div>

            <!-- Porcentaje -->
            <div>
              <label class="block text-xs text-gray-500 mb-1">Porcentaje mínimo anticipo</label>
              <div class="flex gap-2">
                <button
                  v-for="pct in [30, 50, 70, 100]"
                  :key="pct"
                  @click="seleccionarPctAnticipo(pct)"
                  :class="['flex-1 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                    anticipoPctConfirmar === pct ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-700 border-gray-300']"
                >{{ pct }}%</button>
              </div>
            </div>

            <!-- Monto -->
            <div>
              <label class="block text-xs text-gray-500 mb-1">
                Monto anticipo
                <span class="text-gray-400">(mínimo {{ new Intl.NumberFormat('es-CO').format(minimoAnticipoc) }})</span>
              </label>
              <InputPesos
                v-model="anticipoConfirmar"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400"
              />
            </div>

            <!-- Método -->
            <div class="flex gap-2 flex-wrap">
              <button
                v-for="m in metodosOpts"
                :key="m.value"
                @click="metodoPagoConfirmar = m.value"
                :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                  metodoPagoConfirmar === m.value ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-700 border-gray-300']"
              >{{ m.label }}</button>
            </div>
            <input
              v-if="metodoPagoConfirmar !== 'efectivo' && !confirmarPagoSplit"
              v-model="refPagoConfirmar"
              type="text"
              placeholder="Referencia / número transacción"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400"
            />
            <!-- Toggle pago en dos métodos -->
            <div v-if="anticipoConfirmar > 0 || confirmarPagoSplit" class="flex items-center justify-between mt-1">
              <span class="text-xs text-gray-500">Pago en dos métodos</span>
              <button type="button" @click="toggleConfirmarPagoSplit"
                :class="['relative inline-flex h-6 w-11 items-center rounded-full transition-colors', confirmarPagoSplit ? 'bg-green-600' : 'bg-gray-200']">
                <span :class="['inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform', confirmarPagoSplit ? 'translate-x-6' : 'translate-x-1']" />
              </button>
            </div>
            <template v-if="confirmarPagoSplit">
              <!-- Total a dividir -->
              <div class="bg-gray-50 rounded-xl px-3 py-2 flex items-center justify-between">
                <span class="text-xs text-gray-500">Total anticipo a dividir</span>
                <span class="text-sm font-bold text-gray-800">${{ anticipoConfirmar.toLocaleString('es-CO') }}</span>
              </div>
              <!-- Primer pago: monto editable -->
              <div class="border border-green-200 rounded-xl p-3 space-y-2 bg-green-50/40">
                <p class="text-xs font-semibold text-green-700">Primer pago</p>
                <InputPesos v-model="confirmarMonto1Input"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400" placeholder="0"
              />
                <div class="flex gap-2 flex-wrap">
                  <button v-for="m in metodosOpts" :key="m.value" @click="metodoPagoConfirmar = m.value"
                    :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                      metodoPagoConfirmar === m.value ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-700 border-gray-300']">
                    {{ m.label }}
                  </button>
                </div>
                <input v-if="metodoPagoConfirmar !== 'efectivo'" v-model="refPagoConfirmar" type="text" placeholder="Referencia (opcional)"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400" />
              </div>
              <!-- Segundo pago: monto calculado -->
              <div class="border border-gray-200 rounded-xl p-3 space-y-2">
                <div class="flex items-center justify-between">
                  <p class="text-xs font-semibold text-gray-600">Segundo pago</p>
                  <span class="text-sm font-bold text-gray-700">${{ Math.max(0, anticipoConfirmar - confirmarMonto1Input).toLocaleString('es-CO') }}</span>
                </div>
                <div class="flex gap-2 flex-wrap">
                  <button v-for="m in metodosOpts" :key="m.value" @click="confirmarMetodo2 = m.value"
                    :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
                      confirmarMetodo2 === m.value ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-700 border-gray-300']">
                    {{ m.label }}
                  </button>
                </div>
                <input v-if="confirmarMetodo2 !== 'efectivo'" v-model="confirmarRef2" type="text" placeholder="Referencia (opcional)"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-green-400" />
              </div>
            </template>
          </div>

          <div class="flex gap-3">
            <button @click="showModalConfirmar = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              Cancelar
            </button>
            <button
              @click="doConfirmarCotizacion"
              :disabled="(!firmoADistancia && !firmaConfirmarBlob) || (exigeFotoAnexo && !anexoConfirmarFile && !anexoConfirmarUrl) || confirmando"
              class="flex-1 bg-green-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-green-700 disabled:opacity-40 transition-colors"
            >
              {{ confirmando ? 'Confirmando...' : 'Confirmar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- La orden como imagen, lista para mandar. El botón de compartir va
         aparte porque el navegador solo abre "Compartir" justo después de un
         toque, y generar la imagen tarda unos segundos. -->
    <Transition name="fade">
      <div v-if="imagenOrden" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="cerrarImagen">
        <div class="absolute inset-0 bg-black/40" @click="cerrarImagen" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-3 max-h-[92dvh] flex flex-col">
          <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
            <PhotoIcon class="w-5 h-5 text-blue-600" />
            {{ imagenOrden.titulo ?? `Orden ${orden?.referencia} en imagen` }}
          </h3>
          <div class="min-h-0 overflow-y-auto rounded-lg border border-gray-200">
            <img :src="imagenOrden.url" alt="Imagen de la orden" class="w-full block bg-white" />
          </div>
          <div class="flex gap-2">
            <button
              v-if="imagenOrden.compartible"
              @click="compartirImagenOrden"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700"
            >Compartir</button>
            <button
              @click="descargarImagenOrden"
              :class="imagenOrden.compartible
                ? 'flex-1 border border-gray-300 text-gray-700 rounded-lg py-2.5 text-sm font-semibold hover:bg-gray-50'
                : 'flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700'"
            >Descargar</button>
          </div>
          <button @click="cerrarImagen" class="w-full text-sm text-gray-500 py-1">Cerrar</button>
        </div>
      </div>
    </Transition>

    <!-- Modal solicitar cotización -->
    <Transition name="fade">
      <div v-if="showModalCotizar" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="showModalCotizar = false">
        <div class="absolute inset-0 bg-black/40" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-sm p-5 space-y-4">
          <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
            <CurrencyDollarIcon class="w-5 h-5 text-violet-600" />
            Solicitar consulta de costo
          </h3>
          <p class="text-sm text-gray-600">
            Selecciona a quién le envías la consulta de costo para los ítems personalizados de esta orden.
          </p>

          <div class="space-y-2">
            <label class="block text-xs font-semibold text-gray-600 uppercase">Enviar a</label>
            <div class="space-y-2">
              <label
                v-for="r in receptores"
                :key="r.id"
                :class="[
                  'flex items-center gap-3 rounded-xl border p-3 cursor-pointer transition-colors',
                  cotizarReceptorId === r.id ? 'border-violet-400 bg-violet-50' : 'border-gray-200 hover:border-gray-300'
                ]"
              >
                <input type="radio" :value="r.id" v-model="cotizarReceptorId" class="accent-violet-600" />
                <div>
                  <p class="text-sm font-semibold text-gray-800">{{ r.nombre }}</p>
                  <p :class="['text-xs text-gray-400', r.rol_nombre ? '' : 'capitalize']">{{ r.rol_nombre ?? r.rol }}</p>
                </div>
              </label>
              <p v-if="!receptores.length" class="text-xs text-gray-400 text-center py-2">
                No hay supervisores ni ebanistas activos.
              </p>
            </div>
          </div>

          <div class="space-y-1">
            <label class="block text-xs font-semibold text-gray-600 uppercase">Notas adicionales (opcional)</label>
            <textarea
              v-model="cotizarNotas"
              rows="3"
              placeholder="Instrucciones especiales, materiales sugeridos, urgencia..."
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-violet-400 resize-none"
            />
          </div>

          <div class="flex gap-3">
            <button @click="showModalCotizar = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              Cancelar
            </button>
            <button
              @click="enviarSolicitudCotizacion"
              :disabled="!cotizarReceptorId || enviandoCotizacion"
              class="flex-1 bg-violet-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-violet-700 disabled:opacity-40 transition-colors"
            >
              {{ enviandoCotizacion ? 'Enviando...' : 'Enviar consulta' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>



    <!-- Confirmación: descartar borrador -->
    <Transition name="fade">
      <div v-if="showDescartarBorrador" class="fixed inset-0 z-[70] flex items-center justify-center p-6">
        <div class="absolute inset-0 bg-black/50" @click="showDescartarBorrador = false" />
        <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-sm p-5 space-y-4">
          <div class="flex items-start gap-3">
            <ExclamationTriangleIcon class="w-6 h-6 text-red-500 shrink-0" />
            <div>
              <p class="text-sm font-bold text-gray-900">¿Descartar este borrador?</p>
              <p class="text-xs text-gray-600 mt-1">
                Se borra por completo y los productos apartados vuelven al inventario. No se puede recuperar.
              </p>
            </div>
          </div>
          <div class="flex gap-3">
            <button @click="showDescartarBorrador = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              No, dejarlo
            </button>
            <button
              @click="descartarBorrador"
              :disabled="descartandoBorrador"
              class="flex-1 bg-red-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-red-700 disabled:opacity-50 transition-colors"
            >
              {{ descartandoBorrador ? 'Descartando...' : 'Sí, descartar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Devolver plata: lo que el cliente tiene a favor -->
    <Transition name="fade">
      <div v-if="showDevolverPlata" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
        <div class="absolute inset-0 bg-black/40" @click="showDevolverPlata = false" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
          <div>
            <p class="text-sm font-bold text-gray-900">Devolver el dinero — {{ orden?.referencia }}</p>
            <p class="text-xs text-gray-500 mt-1">
              Tiene a favor <MoneyDisplay :amount="Number(orden?.saldo_a_favor)" />. Queda como un reembolso en los pagos de la orden.
            </p>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuánto se le devuelve? *</label>
            <InputPesos v-model="dpMonto" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cómo se le devolvió? *</label>
            <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
              <button v-for="m in [['efectivo','Efectivo'],['transferencia','Transferencia'],['otro','Otro']]" :key="m[0]"
                type="button" @click="dpMetodo = m[0]"
                :class="['flex-1 text-xs font-semibold rounded-lg py-2', dpMetodo === m[0] ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                {{ m[1] }}
              </button>
            </div>
          </div>
          <CajaDeSalida v-if="dpMetodo === 'efectivo'" v-model="dpCaja" :tienda-orden-id="orden?.tienda_id" />
          <div v-if="dpMetodo !== 'efectivo'">
            <label class="block text-xs font-semibold text-gray-500 mb-1.5">Referencia</label>
            <input v-model="dpReferencia" maxlength="100" placeholder="N.º de la transferencia (opcional)"
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-500 mb-1.5">Motivo *</label>
            <input v-model="dpMotivo" maxlength="500" placeholder="Por qué se le devuelve"
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
          </div>
          <p class="text-xs text-gray-500">
            {{ dpMetodo === 'efectivo' ? 'Sale de esa caja y queda ahí como "Devolución".' : 'No toca la caja de la tienda.' }}
            Se avisa a facturación.
          </p>
          <div class="flex gap-3">
            <button @click="showDevolverPlata = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button @click="confirmarDevolverPlata"
              :disabled="dpGuardando || !(Number(dpMonto) > 0) || dpMotivo.trim().length < 3"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
              {{ dpGuardando ? 'Guardando...' : 'Devolver' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Abonar el saldo a favor a otra orden -->
    <Transition name="fade">
      <div v-if="showPasarSaldo" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
        <div class="absolute inset-0 bg-black/40" @click="showPasarSaldo = false" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
          <div>
            <p class="text-sm font-bold text-gray-900">Abonar a otra orden — {{ orden?.referencia }}</p>
            <p class="text-xs text-gray-500 mt-1">
              Tiene a favor <MoneyDisplay :amount="Number(orden?.saldo_a_favor)" />. Entra como abono en la otra orden
              y no toca ninguna caja.
            </p>
          </div>
          <template v-if="psDeOtros">
            <div class="flex bg-gray-100 rounded-xl p-1 gap-1">
              <button v-for="t in [['mismo', 'De este cliente'], ['otro', 'De otra persona']]" :key="t[0]"
                type="button" @click="psDeQuien = t[0]"
                :class="['flex-1 text-xs font-semibold rounded-lg py-2', psDeQuien === t[0] ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
                {{ t[1] }}
              </button>
            </div>
            <input v-if="psDeQuien === 'otro'" v-model="psTexto" type="search" placeholder="Nombre del cliente o número de la orden"
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
          </template>
          <div v-if="psCargando" class="flex justify-center py-6"><AppSpinner /></div>
          <template v-else-if="psOrdenes.length">
            <fieldset class="min-w-0 space-y-1.5">
              <legend class="block text-xs font-semibold text-gray-500 mb-1.5">¿A qué orden? *</legend>
              <ListaEscoger v-model="psDestino" :opciones="psOpciones" :buscar-desde="psDeQuien === 'otro' ? 99 : 5" placeholder="Buscar por número…" etiqueta="Orden que recibe la plata" />
            </fieldset>
            <div v-if="psElegida">
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">¿Cuánto se abona? *</label>
              <InputPesos v-model="psMonto" class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
              <p class="text-xs mt-1" :class="Number(psMonto) > psTope + 0.5 ? 'text-red-600' : 'text-gray-500'">
                Máximo <MoneyDisplay :amount="psTope" />
                {{ psTope < Number(orden?.saldo_a_favor) ? '(lo que debe esa orden)' : '(lo que tiene a favor)' }}.
              </p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Motivo</label>
              <input v-model="psMotivo" maxlength="500" placeholder="Opcional"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>
            <p class="text-xs text-gray-500">Queda escrito en las dos órdenes y se avisa a los vendedores.</p>
          </template>
          <p v-else-if="psDeQuien === 'mismo' && psBusco" class="text-sm text-gray-600 bg-gray-50 rounded-lg px-3 py-3">
            Este cliente no tiene otra orden que deba plata.
            {{ psDeOtros ? 'Si es para la orden de otra persona, búscala en "De otra persona".' : 'Si es para la orden de otra persona, pídeselo a un supervisor.' }}
          </p>
          <p v-else-if="psDeQuien === 'otro'" class="text-sm text-gray-600 bg-gray-50 rounded-lg px-3 py-3">
            {{ psBusco ? 'No hay una orden que deba plata con ese nombre o número.' : 'Escribe a nombre de quién está la orden, o su número.' }}
          </p>
          <div class="flex gap-3">
            <button @click="showPasarSaldo = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
            <button v-if="psOrdenes.length" @click="confirmarPasarSaldo"
              :disabled="psGuardando || !psElegida || !(Number(psMonto) > 0) || Number(psMonto) > psTope + 0.5"
              class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
              {{ psGuardando ? 'Guardando...' : 'Abonar' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Cancelar (anular) la orden: qué pasa con el número -->
    <Transition name="fade">
      <div v-if="showCancelar" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
        <div class="absolute inset-0 bg-black/50" @click="showCancelar = false" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
          <div class="flex items-start gap-3">
            <ExclamationTriangleIcon class="w-6 h-6 text-red-500 shrink-0" />
            <div>
              <p class="text-sm font-bold text-gray-900">Cancelar la orden {{ orden?.referencia }}</p>
              <p class="text-xs text-gray-600 mt-1">
                Se liberan los productos apartados y se cancela lo que tenga en el taller. No se puede deshacer.
              </p>
            </div>
          </div>

          <div v-if="cargandoCancelar" class="text-xs text-gray-400 text-center py-2">Revisando la numeración...</div>

          <!-- Ya se le entregó algo: se cancela solo lo que falta y la orden
               queda entregada con lo que tiene (no se anula la venta). -->
          <div v-else-if="cancelarPreview?.lo_que_falta" class="space-y-2 text-xs">
            <p class="text-gray-700">
              El cliente ya recibió parte de esta orden, así que no se anula la venta: se cancela
              <strong>lo que falta</strong> y la orden queda entregada con lo que ya tiene.
            </p>
            <div v-if="cancelarPreview.lo_que_falta.sale.length" class="rounded-lg border border-gray-200 px-3 py-2">
              <p class="font-semibold text-gray-500 mb-1">Sale de la orden (deja de cobrarse)</p>
              <p v-for="(x, i) in cancelarPreview.lo_que_falta.sale" :key="'s' + i" class="text-gray-800">{{ x.cantidad }} × {{ x.nombre }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 px-3 py-2">
              <p class="font-semibold text-gray-500 mb-1">Se queda (ya lo tiene)</p>
              <p v-for="(x, i) in cancelarPreview.lo_que_falta.se_queda" :key="'q' + i" class="text-gray-800">{{ x.cantidad }} × {{ x.nombre }}</p>
            </div>
            <p class="text-gray-500">Si pagó de más, le queda a favor: en la orden escoges si se le devuelve o se abona a otra.</p>
          </div>

          <template v-else-if="cancelarPreview">
            <div class="space-y-2">
              <p class="text-xs font-semibold text-gray-500 uppercase">¿Qué pasa con el número?</p>

              <button
                type="button" @click="cancelarModo = 'hueco'"
                :class="['w-full text-left rounded-xl border-2 px-3 py-3 transition-colors',
                  cancelarModo === 'hueco' ? 'border-gray-800 bg-gray-50' : 'border-gray-200 hover:border-gray-300']"
              >
                <p class="text-sm font-bold text-gray-800">Dejar el hueco</p>
                <p class="text-xs text-gray-500 leading-snug">
                  La orden se queda con el {{ cancelarPreview.referencia }} anulado, como una factura anulada en el talonario. Las demás no se tocan.
                </p>
              </button>

              <button
                type="button" @click="cancelarModo = 'correr'"
                :disabled="!cancelarPreview.tiene_numero"
                :class="['w-full text-left rounded-xl border-2 px-3 py-3 transition-colors disabled:opacity-50',
                  cancelarModo === 'correr' ? 'border-blue-600 bg-blue-50' : 'border-gray-200 hover:border-gray-300']"
              >
                <p class="text-sm font-bold text-gray-800">Correr las siguientes</p>
                <p class="text-xs text-gray-500 leading-snug">
                  <template v-if="!cancelarPreview.tiene_numero">Esta orden no tiene consecutivo que soltar.</template>
                  <template v-else-if="!cancelarPreview.corridas.length">Es la última numerada: suelta el {{ cancelarPreview.referencia }} y la próxima venta lo toma.</template>
                  <template v-else>
                    Suelta el {{ cancelarPreview.referencia }} y las {{ cancelarPreview.corridas.length }} orden(es) posteriores bajan un número, para que no quede hueco.
                  </template>
                </p>
              </button>
            </div>

            <div v-if="cancelarModo === 'correr' && cancelarPreview.corridas.length" class="space-y-1.5">
              <p v-if="cancelarPreview.ya_entregadas" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                ⚠︎ {{ cancelarPreview.ya_entregadas }} de esas ya se entregaron: su papel impreso quedará con el número viejo.
              </p>
              <div class="max-h-40 overflow-y-auto rounded-lg border border-gray-200 divide-y text-xs">
                <div v-for="c in cancelarPreview.corridas" :key="c.id" class="flex items-center justify-between px-3 py-1.5">
                  <span class="truncate text-gray-700">{{ c.cliente || 'Sin cliente' }}</span>
                  <span class="shrink-0 ml-2 font-mono text-gray-500">{{ c.de }} → <strong class="text-gray-800">{{ c.a }}</strong></span>
                </div>
              </div>
            </div>
          </template>

          <div class="flex gap-3">
            <button @click="showCancelar = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              No, dejarla
            </button>
            <button
              @click="confirmarCancelar"
              :disabled="changingEstado || cargandoCancelar"
              class="flex-1 bg-red-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-red-700 disabled:opacity-50 transition-colors"
            >
              {{ changingEstado ? 'Cancelando...' : (cancelarPreview?.lo_que_falta ? 'Cancelar lo que falta' : (cancelarModo === 'correr' ? 'Anular y correr' : 'Sí, cancelar')) }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Eliminar la orden: qué se lleva, qué pasa con el número y por qué -->
    <Transition name="fade">
      <div v-if="showEliminar" class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center sm:p-6">
        <div class="absolute inset-0 bg-black/50" @click="showEliminar = false" />
        <div class="relative bg-white rounded-t-2xl sm:rounded-2xl shadow-2xl w-full sm:max-w-md p-5 space-y-4 max-h-[92vh] overflow-y-auto">
          <div class="flex items-start gap-3">
            <ExclamationTriangleIcon class="w-6 h-6 text-red-500 shrink-0" />
            <div>
              <p class="text-sm font-bold text-gray-900">Eliminar la orden {{ orden?.referencia }}</p>
              <p class="text-xs text-gray-600 mt-1">
                Desaparece de órdenes, reportes y bonificaciones. No se puede deshacer.
              </p>
            </div>
          </div>

          <div v-if="cargandoEliminar" class="text-xs text-gray-400 text-center py-2">Revisando la orden...</div>

          <template v-else-if="eliminarPreview">
            <!-- Lo que no deja borrarla -->
            <div v-if="eliminarPreview.bloqueos?.length" class="space-y-1.5">
              <p v-for="(b, i) in eliminarPreview.bloqueos" :key="i"
                 class="text-xs text-red-700 bg-red-50 border border-red-200 rounded-lg px-3 py-2">
                ⛔ {{ b }}
              </p>
            </div>

            <template v-else>
              <!-- Lo que se lleva -->
              <div v-if="eliminarPreview.avisos?.length" class="space-y-1">
                <p class="text-xs font-semibold text-gray-500 uppercase">Al eliminarla</p>
                <p v-for="(a, i) in eliminarPreview.avisos" :key="i"
                   class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-1.5">
                  {{ a }}
                </p>
              </div>

              <!-- Lo ya entregado -->
              <label v-if="eliminarPreview.entregados > 0"
                     class="flex items-start gap-2 rounded-xl border-2 border-gray-200 px-3 py-3 cursor-pointer">
                <input type="checkbox" v-model="eliminarDevolver" class="mt-0.5 rounded border-gray-300 text-red-600 focus:ring-red-500" />
                <span>
                  <span class="block text-sm font-bold text-gray-800">
                    Devolver al inventario lo entregado ({{ eliminarPreview.entregados }} {{ eliminarPreview.entregados === 1 ? 'unidad' : 'unidades' }})
                  </span>
                  <span class="block text-xs text-gray-500 leading-snug">
                    {{ eliminarDevolver
                      ? 'Déjalo marcado si la venta estaba repetida o era de prueba: esas unidades nunca salieron de verdad.'
                      : 'Sin marcar, el inventario no se toca: la mercancía sí se fue con el cliente.' }}
                  </span>
                </span>
              </label>

              <!-- El número -->
              <div class="space-y-2">
                <p class="text-xs font-semibold text-gray-500 uppercase">¿Qué pasa con el número?</p>

                <button
                  type="button" @click="eliminarModo = 'hueco'"
                  :class="['w-full text-left rounded-xl border-2 px-3 py-3 transition-colors',
                    eliminarModo === 'hueco' ? 'border-gray-800 bg-gray-50' : 'border-gray-200 hover:border-gray-300']"
                >
                  <p class="text-sm font-bold text-gray-800">Dejar el hueco</p>
                  <p class="text-xs text-gray-500 leading-snug">
                    El {{ eliminarPreview.referencia }} queda sin usar, como una factura anulada. Las demás no se tocan.
                  </p>
                </button>

                <button
                  type="button" @click="eliminarModo = 'correr'"
                  :disabled="!eliminarPreview.tiene_numero"
                  :class="['w-full text-left rounded-xl border-2 px-3 py-3 transition-colors disabled:opacity-50',
                    eliminarModo === 'correr' ? 'border-blue-600 bg-blue-50' : 'border-gray-200 hover:border-gray-300']"
                >
                  <p class="text-sm font-bold text-gray-800">Bajar las siguientes</p>
                  <p class="text-xs text-gray-500 leading-snug">
                    <template v-if="!eliminarPreview.tiene_numero">Esta orden no tiene consecutivo que soltar.</template>
                    <template v-else-if="!eliminarPreview.corridas.length">Es la última numerada: la próxima venta toma el {{ eliminarPreview.referencia }}.</template>
                    <template v-else>
                      Las {{ eliminarPreview.corridas.length }} orden(es) posteriores bajan un número, para que no quede hueco.
                    </template>
                  </p>
                </button>
              </div>

              <div v-if="eliminarModo === 'correr' && eliminarPreview.corridas.length" class="space-y-1.5">
                <p v-if="eliminarPreview.ya_entregadas" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                  ⚠︎ {{ eliminarPreview.ya_entregadas }} de esas ya se entregaron: su papel impreso quedará con el número viejo.
                </p>
                <div class="max-h-40 overflow-y-auto rounded-lg border border-gray-200 divide-y text-xs">
                  <div v-for="c in eliminarPreview.corridas" :key="c.id" class="flex items-center justify-between px-3 py-1.5">
                    <span class="truncate text-gray-700">{{ c.cliente || 'Sin cliente' }}</span>
                    <span class="shrink-0 ml-2 font-mono text-gray-500">{{ c.de }} → <strong class="text-gray-800">{{ c.a }}</strong></span>
                  </div>
                </div>
              </div>

              <!-- Por qué -->
              <div>
                <label class="block text-xs font-semibold text-gray-500 uppercase mb-1">¿Por qué se elimina?</label>
                <textarea
                  v-model="eliminarMotivo"
                  rows="2"
                  maxlength="500"
                  placeholder="Ej: se subió dos veces, la buena es la #4301"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-red-500"
                />
              </div>
            </template>
          </template>

          <div class="flex gap-3">
            <button @click="showEliminar = false" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              No, dejarla
            </button>
            <button
              v-if="!eliminarPreview?.bloqueos?.length"
              @click="confirmarEliminar"
              :disabled="eliminando || cargandoEliminar || eliminarMotivo.trim().length < 5"
              class="flex-1 bg-red-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-red-700 disabled:opacity-50 transition-colors"
            >
              {{ eliminando ? 'Eliminando...' : 'Eliminar definitivamente' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>

    <!-- ═══════════ NUMERACIÓN (solo supervisor) ═══════════ -->
    <Transition
      enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
      leave-active-class="transition-opacity duration-150" leave-to-class="opacity-0"
    >
      <div v-if="mostrarNumeracion" class="fixed inset-0 bg-black/50 backdrop-blur-[2px] z-50 flex items-end sm:items-center justify-center" @click.self="mostrarNumeracion = false">
        <div class="bg-white rounded-t-3xl sm:rounded-2xl w-full sm:max-w-lg max-h-[92vh] overflow-y-auto shadow-2xl">
          <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white/95 backdrop-blur-sm rounded-t-3xl sm:rounded-t-2xl">
            <p class="font-semibold text-gray-800">Numeración — {{ orden?.referencia }}</p>
            <button @click="mostrarNumeracion = false" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100">
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>

          <!-- Convertir a serie (o de vuelta a venta normal) -->
          <div class="p-5 space-y-4 border-b border-gray-100">
            <p class="text-xs font-semibold text-gray-500 uppercase">Convertir a</p>

            <div class="flex gap-2 bg-gray-100 rounded-xl p-1">
              <button
                type="button" @click="numSerie = 'FV2'"
                :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', numSerie === 'FV2' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
              >FV2 — descuento especial</button>
              <button
                type="button" @click="numSerie = 'R'"
                :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', numSerie === 'R' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
              >R — restauración</button>
              <button
                type="button" @click="numSerie = 'NORMAL'"
                :class="['flex-1 text-xs font-semibold rounded-lg py-1.5 transition-colors', numSerie === 'NORMAL' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']"
              >Venta normal</button>
            </div>

            <label class="flex items-start gap-2.5 cursor-pointer">
              <input type="checkbox" v-model="numCorrer" class="mt-0.5 w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
              <span class="text-xs text-gray-600 leading-snug">
                <span class="font-semibold text-gray-700">Correr las siguientes para cerrar el hueco.</span>
                Al salir de {{ orden?.referencia }}, ese número queda libre. Esto baja en 1 las que venían
                después en esa misma numeración, para que el consecutivo no se quede con un hueco para siempre.
              </span>
            </label>

            <div>
              <label class="block text-xs font-semibold text-gray-500 mb-1.5">Motivo (queda en el historial)</label>
              <input v-model="numMotivo" :placeholder="numMotivoPlaceholder" class="w-full rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>

            <!-- Vista previa -->
            <div v-if="numYaEsSerie" class="bg-emerald-50 border border-emerald-200 rounded-xl px-3 py-2.5">
              <p class="text-xs text-emerald-800 leading-snug">
                Esta orden <span class="font-semibold">ya es {{ orden?.referencia }}</span>.
                Elige otro destino arriba.
              </p>
            </div>

            <div v-else-if="numCargando" class="flex justify-center py-4">
              <IconoS class="w-8 h-8 text-blue-500" />
            </div>

            <div v-else-if="numPrevia" class="bg-gray-50 border border-gray-200 rounded-xl p-3 space-y-2">
              <p class="text-xs font-semibold text-gray-600 uppercase">Qué va a pasar</p>

              <div class="flex items-center justify-between text-sm bg-blue-50 rounded-lg px-2.5 py-1.5">
                <span class="text-gray-600 truncate">{{ numPrevia.orden.cliente || 'Esta orden' }}</span>
                <span class="font-semibold text-blue-800 shrink-0 ml-2">{{ numPrevia.orden.de }} → {{ numPrevia.orden.a }}</span>
              </div>

              <template v-if="numPrevia.corridas.length">
                <p class="text-[11px] text-gray-500">
                  {{ numPrevia.corridas.length }} orden(es) bajan un número:
                </p>
                <div class="max-h-44 overflow-y-auto space-y-1">
                  <div v-for="c in numPrevia.corridas" :key="c.id" class="flex items-center justify-between text-xs bg-white rounded-lg px-2.5 py-1.5 border border-gray-100">
                    <span class="text-gray-600 truncate">
                      {{ c.cliente || 'Sin cliente' }}
                      <span v-if="c.entregada" class="text-amber-600 font-medium">· ya entregada</span>
                    </span>
                    <span class="font-semibold text-gray-800 shrink-0 ml-2">{{ c.de }} → {{ c.a }}</span>
                  </div>
                </div>
                <p v-if="numPrevia.ya_entregadas" class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1.5">
                  {{ numPrevia.ya_entregadas }} de esas ya se entregaron: el cliente tiene su orden impresa con el número viejo.
                </p>
              </template>
              <p v-else class="text-[11px] text-gray-500">
                No se corre ninguna otra orden<span v-if="numPrevia.hueco">: queda libre el {{ numPrefijoActual }}{{ numPrevia.hueco }}</span>.
              </p>

              <!-- Lo que mueve plata, no solo el número: bonificaciones y reportes
                   no miran la serie, miran si los muebles son del cliente. -->
              <p v-if="numPrevia.items_a_tocar" class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1.5 leading-snug">
                <template v-if="numSerie === 'R'">
                  {{ numPrevia.items_a_tocar }} mueble(s) pasan a ser del cliente: la orden se cobra
                  como restauración —{{ num(reglasCom.pct_restauracion) }}% aparte— y deja de sumarle a la meta de la tienda.
                </template>
                <template v-else>
                  {{ numPrevia.items_a_tocar }} mueble(s) dejan de estar marcados como restauración:
                  la orden pasa a bonificar como venta normal, le suma a la meta de la tienda y en el
                  taller entra por la línea de mueble nuevo.
                </template>
              </p>
            </div>

            <button
              @click="aplicarConversion" :disabled="numAplicando || numCargando || !numPrevia"
              class="w-full bg-blue-600 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-blue-700 disabled:opacity-50 transition-colors"
            >
              {{ numAplicando ? 'Aplicando...' : 'Convertir' }}
            </button>
          </div>

          <!-- Corregir el número a mano -->
          <div v-if="!orden?.serie" class="p-5 space-y-3">
            <p class="text-xs font-semibold text-gray-500 uppercase">O corregir el número a mano</p>
            <p class="text-[11px] text-gray-400">
              Le pone a esta orden el número que le escribas. No corre ninguna otra: si el número ya lo tiene
              alguien más, se rechaza.
            </p>
            <div class="flex gap-2">
              <input
                v-numero="'entero'"
                v-model="numNuevoNumero" type="number" min="1" placeholder="4289"
                class="flex-1 rounded-xl border border-gray-200 px-3.5 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
              <button
                @click="aplicarNumeroManual" :disabled="numGuardandoNum"
                class="bg-gray-800 text-white text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-900 disabled:opacity-50 shrink-0"
              >
                {{ numGuardandoNum ? '...' : 'Cambiar' }}
              </button>
            </div>
          </div>

          <div class="p-5 pt-0">
            <button @click="mostrarNumeracion = false" class="w-full bg-gray-100 text-gray-700 text-sm font-semibold rounded-xl px-4 py-2.5 hover:bg-gray-200">Cerrar</button>
          </div>
        </div>
      </div>
    </Transition>
  </div>
</template>
