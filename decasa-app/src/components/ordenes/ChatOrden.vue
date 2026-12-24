<script setup>
import { ref, computed, nextTick, onMounted, onBeforeUnmount, watch } from 'vue'
import { useRoute } from 'vue-router'
import api from '@/api'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { useNotificacionesStore } from '@/stores/notificaciones'
import { useChatsOrdenesStore } from '@/stores/chatsOrdenes'
import { marcarChatVisto } from '@/api/ordenes'
import { escucharChatOrden, contarMensajeNuevo, contarMensajeCambiado } from '@/utils/canalOrden'
import IconoS from '@/components/common/IconoS.vue'
import { comprimirImagen } from '@/utils/comprimirImagen'
import { conReintento } from '@/utils/colaPeticiones'
import { confirmar } from '@/composables/useConfirmar'
import { cloudinaryOpt } from '@/utils/cloudinary'
import {
  ChatBubbleLeftRightIcon, PaperAirplaneIcon, AtSymbolIcon, LockClosedIcon,
  PhotoIcon, XMarkIcon, InformationCircleIcon, PencilSquareIcon, TrashIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  ordenId: { type: [Number, String], required: true },
  estado:  { type: String, default: '' },
  // Dentro de la burbuja (BurbujaMensajes): llena la ventana, sin título propio,
  // y tenerlo abierto NO lo da por visto; ahí se contesta o se marca leído.
  flotante: { type: Boolean, default: false },
})

const auth  = useAuthStore()
const toast = useToast()
const notif = useNotificacionesStore()
const chats = useChatsOrdenesStore()
const route = useRoute()

const mensajes      = ref([])
const destinatarios = ref([])
const abierto       = ref(true)
const cargando      = ref(true)
const enviando      = ref(false)
const texto         = ref('')
const mencionados   = ref([])          // ids de a quién se le pregunta
const mostrarMenciones = ref(false)
const hilo          = ref(null)
const permitido     = ref(true)    // el servidor dijo que esta persona participa

// ── Fotos adjuntas ──────────────────────────────────────────────────────────
// Varias por mensaje (la tela, la veta y el golpe). Cada una se sube apenas se
// elige, por su cuenta: si una falla, las demás siguen y esa se puede
// reintentar o quitar. Antes había un solo cupo y fallaba seguido:
//   - elegir la misma foto otra vez no hacía nada (el input no se limpiaba
//     cuando algo salía mal);
//   - si se elegía otra mientras subía la primera, la que fallara borraba a
//     la que sí subió;
//   - el envío iba con `fetch` a mano, sin reintento ante un corte de señal.
const MAX_FOTOS  = 6
const MAX_BYTES  = 10 * 1024 * 1024   // el mismo tope del servidor
const adjuntos   = ref([])            // [{ id, file, preview, url, estado: subiendo|lista|error, error }]
let _seqAdjunto  = 0

const subiendo   = computed(() => adjuntos.value.some(a => a.estado === 'subiendo'))
const conError   = computed(() => adjuntos.value.some(a => a.estado === 'error'))
const fotosListas = computed(() => adjuntos.value.filter(a => a.estado === 'lista').map(a => a.url))

const puedeEscribir = computed(() => abierto.value && !enviando.value)
const hayAlgoQueEnviar = computed(() => !!texto.value.trim() || fotosListas.value.length > 0)

function onFoto(e) {
  // Se limpia ya: así se puede volver a elegir la misma foto aunque algo falle.
  const archivos = Array.from(e.target.files || [])
  e.target.value = ''
  agregarArchivos(archivos)
}

/** Pegar una imagen (pantallazo) en el cuadro de texto, desde el computador. */
function onPegar(e) {
  const imagenes = Array.from(e.clipboardData?.items || [])
    .filter(it => it.kind === 'file' && it.type.startsWith('image/'))
    .map(it => it.getAsFile()).filter(Boolean)
  if (imagenes.length) {
    e.preventDefault()
    agregarArchivos(imagenes)
  }
}

function agregarArchivos(archivos) {
  const imagenes = archivos.filter(f => !f.type || f.type.startsWith('image/') || /\.(heic|heif)$/i.test(f.name || ''))
  if (imagenes.length < archivos.length) toast.error('Solo se pueden mandar fotos.')
  const cupo = MAX_FOTOS - adjuntos.value.length
  if (imagenes.length > cupo) toast.error(`Máximo ${MAX_FOTOS} fotos por mensaje.`)
  for (const original of imagenes.slice(0, Math.max(0, cupo))) {
    const a = { id: ++_seqAdjunto, file: original, preview: '', url: '', estado: 'subiendo', error: '' }
    adjuntos.value.push(a)
    subirAdjunto(a.id)
  }
}

function buscar(id) {
  return adjuntos.value.find(a => a.id === id)
}

async function subirAdjunto(id) {
  let a = buscar(id)
  if (!a) return
  a.estado = 'subiendo'
  a.error  = ''
  try {
    // Achicada antes de mostrarla y subirla: la original de la cámara llena
    // la memoria del teléfono y tarda en subir con poca señal.
    const file = await comprimirImagen(a.file)
    a = buscar(id)
    if (!a) return                       // la quitaron mientras se achicaba
    if (!a.preview) a.preview = URL.createObjectURL(file)
    if (file.size > MAX_BYTES) throw new Error('La foto pesa más de 10 MB.')

    const fd = new FormData()
    // El nombre según lo que de verdad es: si no se pudo achicar, sigue
    // siendo la original (PNG, HEIC...).
    const ext = file.type === 'image/jpeg' ? 'jpg' : ((a.file.name || '').split('.').pop() || 'jpg')
    fd.append('foto', file, `chat.${ext}`)
    fd.append('folder', 'chat-ordenes')
    const { data } = await conReintento(() => api.post('/upload/foto', fd, {
      headers: { 'Content-Type': 'multipart/form-data' }, silencioso: true, timeout: 60000,
    }))
    if (!data?.url) throw new Error('El servidor no devolvió la foto.')
    a = buscar(id)
    if (!a) return
    a.url = data.url
    a.estado = 'lista'
  } catch (err) {
    a = buscar(id)
    if (!a) return
    a.estado = 'error'
    a.error  = err?.response?.data?.message
      || (err?.response ? `El servidor respondió ${err.response.status}` : (err?.message || 'Sin conexión'))
  }
}

function quitarFoto(id) {
  const i = adjuntos.value.findIndex(a => a.id === id)
  if (i === -1) return
  if (adjuntos.value[i].preview) URL.revokeObjectURL(adjuntos.value[i].preview)
  adjuntos.value.splice(i, 1)
}

function quitarTodas() {
  adjuntos.value.forEach(a => a.preview && URL.revokeObjectURL(a.preview))
  adjuntos.value = []
}

/** Las fotos de un mensaje; los viejos traen una sola en `imagen_url`. */
function fotosDe(m) {
  if (Array.isArray(m.imagenes) && m.imagenes.length) return m.imagenes
  return m.imagen_url ? [m.imagen_url] : []
}

/** Los mensajes en los que a mí me preguntaron: van resaltados. */
function meMencionaron(m) {
  return (m.mencionados ?? []).includes(auth.usuario?.id)
}

function esMio(m) {
  return m.usuario?.id === auth.usuario?.id
}

function nombresMencionados(m) {
  return (m.mencionados ?? [])
    .map(id => destinatarios.value.find(d => d.id === id)?.nombre
             ?? (id === auth.usuario?.id ? 'ti' : null))
    .filter(Boolean)
}

function toggleMencion(id) {
  const i = mencionados.value.indexOf(id)
  if (i >= 0) mencionados.value.splice(i, 1)
  else        mencionados.value.push(id)
}

// ── A quién se le puede preguntar, por grupos ───────────────────────────────
// La venta es de quien la subió y de con quien se compartió (pedido del
// usuario, 2026-11-25): primero los dueños de la venta, después cada tienda
// (la de la orden y la compartida) con un botón para arrobarla entera, y al
// final supervisores y Producción.
const deLaVenta = computed(() => destinatarios.value.filter(d => d.es_de_la_orden))
const otros     = computed(() => destinatarios.value.filter(d => !d.es_de_la_orden && !d.grupo))
const tiendasMencion = computed(() => {
  const grupos = []
  for (const clave of ['compartida', 'tienda']) {
    const gente = destinatarios.value.filter(d => d.grupo === clave)
    if (!gente.length) continue
    grupos.push({
      clave,
      titulo: clave === 'compartida'
        ? `Tienda con la que se compartió${gente[0].tienda ? ' · ' + gente[0].tienda : ''}`
        : `Tienda de la orden${gente[0].tienda ? ' · ' + gente[0].tienda : ''}`,
      gente,
    })
  }
  return grupos
})

function todaLaTiendaMarcada(g) {
  return g.gente.every(d => mencionados.value.includes(d.id))
}
function toggleTienda(g) {
  if (todaLaTiendaMarcada(g)) {
    mencionados.value = mencionados.value.filter(id => !g.gente.some(d => d.id === id))
  } else {
    for (const d of g.gente) if (!mencionados.value.includes(d.id)) mencionados.value.push(d.id)
  }
}

function claseChip(d) {
  if (mencionados.value.includes(d.id)) return 'bg-amber-500 text-white border-amber-500'
  return d.es_de_la_orden
    ? 'bg-white text-blue-700 border-blue-300 hover:border-amber-400 font-medium'
    : 'bg-white text-gray-600 border-gray-300 hover:border-amber-400'
}

/** ¿El hilo está abajo del todo (o casi)? Si la persona subió a leer algo, no se la baja sola. */
function estaAbajo() {
  const h = hilo.value
  return !h || h.scrollHeight - h.scrollTop - h.clientHeight < 60
}

async function alFinal() {
  await nextTick()
  if (hilo.value) hilo.value.scrollTop = hilo.value.scrollHeight
}

/**
 * Trae el hilo del servidor.
 *
 * `silencioso`: es el respaldo del tiempo real (al volver a la app y cada
 * minuto), sin rueda de carga ni bajar el hilo si la persona está leyendo
 * arriba. Antes el chat solo se pedía al abrir la orden: si el WebSocket se
 * caía —en el celular pasa apenas la app queda en segundo plano— los mensajes
 * nuevos no salían hasta recargar la página.
 */
async function cargar({ silencioso = false } = {}) {
  if (!silencioso) cargando.value = true
  try {
    const { data } = await api.get(`/ordenes/${props.ordenId}/mensajes`, silencioso ? { silencioso: true } : undefined)
    const nuevos  = data.mensajes ?? []
    const habiaAbajo = estaAbajo()
    // Cambió si hay mensajes nuevos o si alguno se corrigió o se borró.
    const firma = (lista) => lista.map(m => `${m.id}:${m.editado_at ?? ''}:${m.eliminado_at ?? ''}`).join(',')
    const cambio  = firma(nuevos) !== firma(mensajes.value)
    const crecio  = nuevos.length > mensajes.value.length
    // Mientras corrige uno propio, el respaldo no le pisa lo que escribe
    // (la caja de edición usa su propia copia del texto).
    if (!silencioso || cambio) mensajes.value = nuevos
    destinatarios.value = data.destinatarios ?? []
    abierto.value       = !!data.abierto
    if (!silencioso || (crecio && habiaAbajo)) await alFinal()
  } catch (e) {
    // Quién participa lo decide el servidor (OrdenMensajeController): si dice
    // que no, el chat no se pinta. Si es la señal, se queda con lo que había.
    if (e.response?.status === 403) permitido.value = false
    else if (!mensajes.value.length) mensajes.value = []
  } finally {
    if (!silencioso) cargando.value = false
  }
}

// ── Respaldo del tiempo real ────────────────────────────────────────────────
// Cada minuto con la app a la vista, y al volver a ella. Es una consulta
// liviana (solo el hilo de esta orden).
const CADA_RESPALDO = 60_000
let relojRespaldo = null
let ultimoRespaldo = 0
function respaldo() {
  if (document.hidden || !permitido.value || cargando.value) return
  ultimoRespaldo = Date.now()
  cargar({ silencioso: true })
}

// ── Llegar desde el aviso ───────────────────────────────────────────────────
// El aviso del chat abre la orden con ?chat=<mensaje>: se baja hasta el chat,
// que está al final de una página larga. Antes había que buscarlo.
async function enfocarSiLoPiden() {
  if (props.flotante || !route.query.chat) return
  await alFinal()
  // El resto del detalle termina de pintarse un momento después (fotos,
  // pagos…) y empuja el chat hacia abajo: se espera a que se asiente y se
  // vuelve a mirar una vez más por si se movió.
  for (const espera of [250, 700]) {
    await new Promise(r => setTimeout(r, espera))
    if (!caja.value) return
    caja.value.scrollIntoView({ block: 'start' })
  }
}

// ── Escribir ────────────────────────────────────────────────────────────────
// En el celular, Enter baja de línea (no hay Shift+Enter) y se envía con el
// botón. En el computador, Enter envía y Shift+Enter baja de línea. Antes
// Enter enviaba siempre: en el celular no se podía escribir en varias líneas.
const cajaTexto = ref(null)
const esTactil = typeof window !== 'undefined' && !!window.matchMedia?.('(pointer: coarse)').matches

function alEnter(e) {
  if (esTactil || e.shiftKey || e.isComposing) return   // nueva línea
  e.preventDefault()
  enviar()
}

/** La caja crece con lo escrito (hasta unas 6 líneas; después hace scroll). */
function crecer() {
  const el = cajaTexto.value
  if (!el) return
  el.style.height = 'auto'
  // Más el borde: sin él quedaba 2 px corta y le salía barra de scroll vacía.
  el.style.height = `${Math.min(el.scrollHeight + el.offsetHeight - el.clientHeight, 128)}px`
}

// Clave de este envío: si la señal se corta justo después de que el servidor
// lo guardó, el reintento (o volver a tocar Enviar) manda la misma clave y el
// servidor devuelve el mismo mensaje en vez de guardarlo dos veces. Se cambia
// solo cuando el envío salió bien.
let claveEnvio = null
function nuevaClave() {
  return (crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`)
}

async function enviar() {
  const t = texto.value.trim()
  if (subiendo.value) { toast.info('Espera a que terminen de subir las fotos.'); return }
  if (conError.value) { toast.error('Una foto no subió: reintenta o quítala antes de enviar.'); return }
  if ((!t && !fotosListas.value.length) || enviando.value) return
  enviando.value = true
  claveEnvio ??= nuevaClave()
  try {
    const { data } = await conReintento(() => api.post(`/ordenes/${props.ordenId}/mensajes`, {
      mensaje: t || undefined,
      imagenes: fotosListas.value.length ? fotosListas.value : undefined,
      mencionados: mencionados.value.length ? mencionados.value : undefined,
      clave: claveEnvio,
    }, { silencioso: true }))
    claveEnvio = null
    // Se agrega de una: el eco del WebSocket puede tardar y se siente lento
    if (!mensajes.value.some(m => m.id === data.id)) mensajes.value.push(data)
    contarMensajeNuevo(props.ordenId, data)
    // Contestó: el servidor ya dio por leído lo anterior y la burbuja se va.
    chats.quitar(props.ordenId, data.id)
    texto.value = ''
    await nextTick(); crecer()
    quitarTodas()
    mencionados.value = []
    mostrarMenciones.value = false
    await alFinal()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo enviar el mensaje. Revisa la señal e inténtalo otra vez.')
  } finally {
    enviando.value = false
  }
}

// ── Corregir o borrar lo propio ─────────────────────────────────────────────
// Se toca el mensaje propio y salen "Editar" y "Eliminar". Queda marcado con la
// fecha y la hora (usuario, 2026-11-25: "que se sepa que lo editó"); el
// servidor guarda lo que decía antes.
const menuDe = ref(null)
const editando = ref(null)        // { id, texto }
const guardandoEdicion = ref(false)

function sePuedeCambiar(m) {
  return abierto.value && esMio(m) && !m.es_sistema && !m.eliminado_at
}
function tocarMensaje(m) {
  if (!sePuedeCambiar(m)) return
  menuDe.value = menuDe.value === m.id ? null : m.id
}
function empezarEdicion(m) {
  editando.value = { id: m.id, texto: m.mensaje ?? '' }
  menuDe.value = null
}
function reemplazar(m) {
  const i = mensajes.value.findIndex(x => x.id === m.id)
  if (i >= 0) mensajes.value.splice(i, 1, m)
}
async function guardarEdicion() {
  if (!editando.value || guardandoEdicion.value) return
  guardandoEdicion.value = true
  try {
    const { data } = await api.patch(`/ordenes/${props.ordenId}/mensajes/${editando.value.id}`,
      { mensaje: editando.value.texto }, { silencioso: true })
    contarMensajeCambiado(props.ordenId, data)
    editando.value = null
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo guardar el cambio.')
  } finally {
    guardandoEdicion.value = false
  }
}
async function eliminarMensaje(m) {
  menuDe.value = null
  if (!await confirmar('¿Eliminar este mensaje? Queda la marca "Mensaje eliminado" con la fecha y la hora.', { boton: 'Eliminar', tono: 'peligro' })) return
  try {
    const { data } = await api.delete(`/ordenes/${props.ordenId}/mensajes/${m.id}`, { silencioso: true })
    contarMensajeCambiado(props.ordenId, data)
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo eliminar el mensaje.')
  }
}

// ── Tiempo real ─────────────────────────────────────────────────────────────
let soltarCanal = null
function conectar() {
  soltarCanal ??= escucharChatOrden(props.ordenId, {
    alLlegar(m) {
      // El propio ya se agregó al enviar; sin esto saldría dos veces
      if (mensajes.value.some(x => x.id === m.id)) return
      const habiaAbajo = estaAbajo()
      mensajes.value.push(m)
      if (habiaAbajo || esMio(m)) alFinal()
    },
    // Alguien corrigió o borró su mensaje
    alCambiar: reemplazar,
  })
}
function desconectar() {
  soltarCanal?.()
  soltarCanal = null
}

// ── Visto ───────────────────────────────────────────────────────────────────
// Cuando el chat está a la vista (no solo la orden abierta: el chat va abajo),
// los avisos de este chat quedan leídos. Así el urgente "te preguntaron" se
// despega de la campana cuando de verdad se vio. Solo marca leído: no borra.
const caja    = ref(null)
const aLaVista = ref(false)
let observador = null
let marcando   = false

async function marcarVisto() {
  if (props.flotante || !aLaVista.value || marcando || !mensajes.value.length || document.hidden) return
  // Solo si hay algo suyo sin leer de esta orden: no gastar una petición por nada.
  const pendientes = notif.items.filter(n => !n.leida && n.tipo === 'orden_mensaje'
    && Number(n.datos?.orden_id) === Number(props.ordenId))
  if (!pendientes.length && !chats.tiene(props.ordenId)) return
  marcando = true
  try {
    const { data } = await marcarChatVisto(props.ordenId)
    notif.marcarLeidasLocal(data?.leidas ?? [])
    chats.quitar(props.ordenId)
  } catch { /* se intenta otra vez la próxima que se vea */ }
  finally { marcando = false }
}

function observar() {
  if (props.flotante) return
  if (!caja.value || typeof IntersectionObserver === 'undefined') { aLaVista.value = true; return }
  observador = new IntersectionObserver(([e]) => {
    aLaVista.value = e.isIntersecting
    if (aLaVista.value) marcarVisto()
  }, { threshold: 0.3 })
  observador.observe(caja.value)
}

// Lo que llega por la campana mientras el chat se ve, también queda visto.
watch(() => notif.items.length, () => marcarVisto())
watch(() => mensajes.value.length, () => marcarVisto())
watch(() => chats.chats, () => marcarVisto())
function alVolver() {
  if (document.hidden) return
  marcarVisto()
  // Al volver a la app el WebSocket pudo haberse caído mientras tanto: se
  // pregunta de una (salvo que se haya preguntado hace un momento).
  if (Date.now() - ultimoRespaldo > 5_000) respaldo()
}

onMounted(async () => {
  conectar()
  nextTick(observar)
  document.addEventListener('visibilitychange', alVolver)
  relojRespaldo = setInterval(respaldo, CADA_RESPALDO)
  await cargar()
  enfocarSiLoPiden()
  // En el celular no: el teclado taparía lo que se vino a leer.
  if (props.flotante && !esTactil) { await nextTick(); cajaTexto.value?.focus() }
})
onBeforeUnmount(() => {
  desconectar(); quitarTodas()
  observador?.disconnect()
  document.removeEventListener('visibilitychange', alVolver)
  clearInterval(relojRespaldo)
})
watch(() => props.estado, () => cargar({ silencioso: true }))
// Ya estaba en esta orden y tocó otro aviso del mismo chat.
watch(() => route.query.chat, async (v) => {
  if (!v || props.flotante) return
  await cargar({ silencioso: true })
  enfocarSiLoPiden()
})

function hora(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  const hoy = new Date()
  const mismoDia = d.toDateString() === hoy.toDateString()
  return mismoDia
    ? d.toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' })
    : d.toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })
      + ' ' + d.toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit' })
}

function iniciales(nombre) {
  return (nombre ?? '?').trim().split(/\s+/).slice(0, 2).map(p => p[0]).join('').toUpperCase()
}
</script>

<template>
  <p v-if="flotante && !permitido" class="text-sm text-gray-500 text-center px-6 py-12">
    Ya no participas en el chat de esta orden.
  </p>
  <div v-else-if="permitido" ref="caja"
    :class="flotante ? 'flex-1 min-h-0 flex flex-col bg-white' : 'bg-white rounded-xl shadow-sm overflow-hidden scroll-mt-20'">
    <div v-if="!flotante" class="px-4 py-3 border-b border-gray-100 flex items-center justify-between gap-2">
      <p class="text-xs font-semibold text-gray-500 uppercase flex items-center gap-1.5">
        <ChatBubbleLeftRightIcon class="w-4 h-4" />
        Dudas de esta orden
        <span v-if="mensajes.length" class="text-gray-400 font-normal normal-case">({{ mensajes.length }})</span>
      </p>
      <span
        v-if="!cargando && !abierto"
        class="text-[11px] text-gray-500 bg-gray-100 rounded-full px-2 py-0.5 flex items-center gap-1"
      >
        <LockClosedIcon class="w-3 h-3" /> Cerrado
      </span>
    </div>

    <!-- Hilo -->
    <div ref="hilo" :class="['overflow-y-auto px-4 py-3 space-y-3 bg-gray-50', flotante ? 'flex-1 min-h-0 overscroll-contain' : 'max-h-80']">
      <div v-if="cargando" class="flex justify-center py-6">
        <IconoS class="w-6 h-6 text-blue-500" />
      </div>

      <p v-else-if="!mensajes.length" class="text-xs text-gray-400 text-center py-6 leading-relaxed">
        Sin mensajes todavía.<br />
        Pregúntale a un supervisor sobre esta orden y queda guardado aquí.
      </p>

      <template v-for="m in mensajes" :key="m.id">
      <!-- Nota automática ("se canceló lo que faltaba", "garantía resuelta"…):
           al centro y en gris, con quién hizo la acción. Antes salía como si
           esa persona la hubiera escrito. -->
      <div v-if="m.es_sistema" class="flex justify-center">
        <div class="max-w-[90%] rounded-xl border border-dashed border-gray-300 bg-white px-3 py-2 text-center">
          <p class="text-[10px] font-semibold uppercase tracking-wide text-gray-400 flex items-center justify-center gap-1">
            <InformationCircleIcon class="w-3 h-3" />
            Aviso del sistema<template v-if="m.usuario?.nombre"> · {{ m.usuario.nombre }}</template> · {{ hora(m.created_at) }}
          </p>
          <div v-if="fotosDe(m).length" :class="['my-1', fotosDe(m).length > 1 ? 'grid grid-cols-2 gap-1' : 'flex justify-center']">
            <a v-for="(url, k) in fotosDe(m)" :key="k" :href="url" target="_blank" rel="noopener" class="block">
              <img :src="cloudinaryOpt(url, 300)" loading="lazy" class="rounded-lg object-cover border border-gray-200 max-h-32 w-auto" />
            </a>
          </div>
          <p v-if="m.mensaje" class="text-xs text-gray-600 leading-snug whitespace-pre-line break-words">{{ m.mensaje }}</p>
        </div>
      </div>
      <div
        v-else
        :class="['flex gap-2', esMio(m) ? 'flex-row-reverse' : '']"
      >
        <!-- Avatar con iniciales -->
        <div
          :class="['w-7 h-7 rounded-full flex items-center justify-center text-[10px] font-bold flex-shrink-0 mt-0.5',
            esMio(m) ? 'bg-blue-600 text-white' : 'bg-gray-300 text-gray-700']"
          :title="m.usuario?.nombre"
        >{{ iniciales(m.usuario?.nombre) }}</div>

        <div :class="['max-w-[78%] min-w-0', esMio(m) ? 'items-end' : '']">
          <p :class="['text-[11px] text-gray-400 mb-0.5 flex items-center gap-1', esMio(m) ? 'justify-end' : '']">
            <span class="font-medium text-gray-500">{{ esMio(m) ? 'Tú' : m.usuario?.nombre }}</span>
            · {{ hora(m.created_at) }}
          </p>

          <!-- Borrado: queda el rastro, con la fecha y la hora -->
          <div v-if="m.eliminado_at"
            class="rounded-2xl px-3 py-2 text-xs italic text-gray-400 border border-dashed border-gray-300 bg-white">
            Mensaje eliminado · {{ hora(m.eliminado_at) }}
          </div>

          <!-- Corrigiendo el propio -->
          <div v-else-if="editando?.id === m.id" class="rounded-2xl border border-blue-300 bg-white p-2 space-y-1.5">
            <textarea
              v-model="editando.texto" rows="3" maxlength="2000"
              class="w-full resize-none rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
            <div class="flex justify-end gap-2">
              <button type="button" @click="editando = null" class="text-xs font-semibold text-gray-500 px-2 py-1">Cancelar</button>
              <button type="button" @click="guardarEdicion" :disabled="guardandoEdicion"
                class="text-xs font-semibold text-white bg-blue-600 rounded-lg px-3 py-1 disabled:opacity-40">
                {{ guardandoEdicion ? 'Guardando…' : 'Guardar' }}
              </button>
            </div>
          </div>

          <div
            v-else
            @click="tocarMensaje(m)"
            :class="['rounded-2xl px-3 py-2 text-sm leading-snug break-words',
              sePuedeCambiar(m) ? 'cursor-pointer' : '',
              esMio(m)          ? 'bg-blue-600 text-white rounded-br-sm'
              // Me arrobaron: importante, en rojo como en la campana (sin relleno claro: modo oscuro)
              : meMencionaron(m) ? 'bg-white border-2 border-red-400 text-gray-800 rounded-bl-sm'
                                 : 'bg-white border border-gray-200 text-gray-800 rounded-bl-sm']"
          >
            <p
              v-if="nombresMencionados(m).length"
              :class="['text-[11px] font-semibold mb-0.5 flex items-center gap-0.5',
                esMio(m) ? 'text-blue-100' : meMencionaron(m) ? 'text-red-600' : 'text-amber-700']"
            >
              <AtSymbolIcon class="w-3 h-3" />
              {{ nombresMencionados(m).join(', ') }}
            </p>

            <!-- Una foto se ve grande; varias, en cuadrícula. Cada una abre la original. -->
            <div v-if="fotosDe(m).length" :class="['mb-1', fotosDe(m).length > 1 ? 'grid grid-cols-2 gap-1' : '']">
              <a v-for="(url, k) in fotosDe(m)" :key="k" :href="url" target="_blank" rel="noopener" class="block">
                <img
                  :src="cloudinaryOpt(url, fotosDe(m).length > 1 ? 300 : 500)"
                  loading="lazy"
                  :class="['rounded-lg object-cover border', fotosDe(m).length > 1 ? 'w-full h-24' : 'max-h-52 w-auto',
                    esMio(m) ? 'border-blue-400' : 'border-gray-200']"
                />
              </a>
            </div>

            <p v-if="m.mensaje" class="whitespace-pre-line">{{ m.mensaje }}</p>
          </div>

          <!-- Se corrigió: que se sepa, con la fecha y la hora -->
          <p v-if="m.editado_at && !m.eliminado_at"
            :class="['text-[10px] text-gray-400 mt-0.5 italic', esMio(m) ? 'text-right' : '']">
            Editado · {{ hora(m.editado_at) }}
          </p>

          <!-- Al tocar un mensaje propio: corregirlo o borrarlo -->
          <div v-if="menuDe === m.id && editando?.id !== m.id"
            :class="['flex gap-3 mt-1 text-[11px] font-semibold', esMio(m) ? 'justify-end' : '']">
            <button type="button" @click.stop="empezarEdicion(m)" class="text-blue-600 flex items-center gap-0.5">
              <PencilSquareIcon class="w-3.5 h-3.5" /> Editar
            </button>
            <button type="button" @click.stop="eliminarMensaje(m)" class="text-red-600 flex items-center gap-0.5">
              <TrashIcon class="w-3.5 h-3.5" /> Eliminar
            </button>
          </div>
        </div>
      </div>
      </template>
    </div>

    <!-- Escribir -->
    <div v-if="!cargando" class="border-t border-gray-100 p-3 space-y-2 flex-shrink-0">
      <template v-if="abierto">
        <!-- A quién se le pregunta -->
        <div v-if="mostrarMenciones && destinatarios.length" :class="['space-y-2 pb-1', flotante ? 'max-h-40 overflow-y-auto' : '']">
          <!-- Los dueños de la venta: quien la subió y con quien la compartió -->
          <div v-if="deLaVenta.length" class="flex flex-wrap gap-1.5">
            <button
              v-for="d in deLaVenta" :key="d.id" type="button" @click="toggleMencion(d.id)"
              :class="['text-xs px-2.5 py-1 rounded-full border transition-colors', claseChip(d)]"
            >
              {{ d.nombre }}
              <span class="opacity-70">· {{ d.es_covendedor ? 'comparte la venta' : 'hizo la venta' }}</span>
            </button>
          </div>

          <!-- Cada tienda (la compartida y la de la orden), con "toda la tienda" -->
          <div v-for="g in tiendasMencion" :key="g.clave">
            <p class="text-[11px] font-semibold text-gray-500 mb-1">{{ g.titulo }}</p>
            <div class="flex flex-wrap gap-1.5">
              <button
                type="button" @click="toggleTienda(g)"
                :class="['text-xs px-2.5 py-1 rounded-full border font-semibold transition-colors',
                  todaLaTiendaMarcada(g) ? 'bg-amber-500 text-white border-amber-500'
                                         : 'bg-white text-amber-700 border-amber-300 hover:border-amber-500']"
              >
                Toda la tienda ({{ g.gente.length }})
              </button>
              <button
                v-for="d in g.gente" :key="d.id" type="button" @click="toggleMencion(d.id)"
                :class="['text-xs px-2.5 py-1 rounded-full border transition-colors', claseChip(d)]"
              >{{ d.nombre }}</button>
            </div>
          </div>

          <!-- Supervisores y Producción -->
          <div v-if="otros.length">
            <p v-if="deLaVenta.length || tiendasMencion.length" class="text-[11px] font-semibold text-gray-500 mb-1">Supervisores y Producción</p>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="d in otros" :key="d.id" type="button" @click="toggleMencion(d.id)"
                :class="['text-xs px-2.5 py-1 rounded-full border transition-colors', claseChip(d)]"
              >{{ d.nombre }}</button>
            </div>
          </div>
        </div>

        <p v-if="mencionados.length" class="text-[11px] text-amber-700">
          Le llega la notificación a
          <strong>{{ destinatarios.filter(d => mencionados.includes(d.id)).map(d => d.nombre).join(' y ') }}</strong>.
          Los demás lo ven igual y pueden responder.
        </p>

        <!-- Fotos adjuntas antes de mandarlas: cada una con su estado -->
        <div v-if="adjuntos.length" class="flex flex-wrap gap-2">
          <div v-for="a in adjuntos" :key="a.id" class="relative">
            <img v-if="a.preview" :src="a.preview" alt=""
              :class="['h-20 w-20 rounded-lg border object-cover', a.estado === 'error' ? 'border-red-400 opacity-60' : 'border-gray-200']" />
            <div v-else class="h-20 w-20 rounded-lg border border-gray-200 bg-gray-100" />
            <button
              type="button"
              @click="quitarFoto(a.id)"
              class="absolute -top-1.5 -right-1.5 bg-white rounded-full shadow p-0.5 text-red-500 hover:text-red-700"
              aria-label="Quitar foto"
            >
              <XMarkIcon class="w-3.5 h-3.5" />
            </button>
            <div v-if="a.estado === 'subiendo'" class="absolute inset-0 bg-white/70 rounded-lg flex items-center justify-center">
              <IconoS class="w-5 h-5 text-blue-500" />
            </div>
            <button v-else-if="a.estado === 'error'" type="button" @click="subirAdjunto(a.id)" :title="a.error"
              class="absolute inset-x-1 bottom-1 bg-red-600 text-white text-[10px] font-semibold rounded py-0.5">
              Reintentar
            </button>
          </div>
        </div>
        <p v-if="conError" class="text-[11px] text-red-600">
          {{ adjuntos.find(a => a.estado === 'error')?.error }} — toca "Reintentar" o quita la foto.
        </p>

        <div class="flex items-end gap-2">
          <label
            class="h-9 w-9 rounded-lg border border-gray-300 bg-white text-gray-500 flex items-center justify-center flex-shrink-0 cursor-pointer hover:border-blue-400 hover:text-blue-500 transition-colors"
            title="Mandar fotos (puedes elegir varias)"
          >
            <PhotoIcon class="w-4 h-4" />
            <input type="file" accept="image/*" multiple class="hidden" @change="onFoto" />
          </label>

          <button
            type="button"
            @click="mostrarMenciones = !mostrarMenciones"
            :class="['h-9 w-9 rounded-lg border flex items-center justify-center flex-shrink-0 transition-colors',
              mencionados.length
                ? 'bg-amber-500 text-white border-amber-500'
                : 'bg-white text-gray-500 border-gray-300 hover:border-amber-400']"
            title="Elegir a quién preguntarle"
          >
            <AtSymbolIcon class="w-4 h-4" />
          </button>

          <textarea
            ref="cajaTexto"
            v-model="texto"
            rows="1"
            :placeholder="flotante ? 'Escribe tu respuesta...' : 'Escribe tu duda...'"
            @keydown.enter="alEnter"
            @input="crecer"
            @paste="onPegar"
            class="flex-1 resize-none rounded-lg border border-gray-300 px-3 py-2 text-sm leading-snug focus:outline-none focus:ring-2 focus:ring-blue-500 max-h-32 overflow-y-auto"
          />

          <button
            type="button"
            @click="enviar"
            :disabled="!hayAlgoQueEnviar || !puedeEscribir || subiendo || conError"
            class="h-9 w-9 rounded-lg bg-blue-600 text-white flex items-center justify-center flex-shrink-0 hover:bg-blue-700 disabled:opacity-40 transition-colors"
          >
            <IconoS v-if="enviando" class="w-4 h-4" />
            <PaperAirplaneIcon v-else class="w-4 h-4" />
          </button>
        </div>
      </template>

      <p v-else class="text-xs text-gray-400 text-center py-1">
        El chat se cerró porque la orden se canceló. La conversación queda de consulta.
      </p>
    </div>
  </div>
</template>
