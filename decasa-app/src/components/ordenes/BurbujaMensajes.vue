<script setup>
/**
 * La burbuja de mensajes, como en Messenger (usuario, 2026-12-24).
 *
 * Cuando alguien escribe en el chat de una orden, a quien le toca le sale aquí,
 * esté en la pantalla que esté, y contesta sin ir a la orden a buscarlo. Es solo
 * un atajo: la conversación es la misma de la orden (el mismo ChatOrden) y queda
 * guardada allá.
 *
 * No se va hasta que se contesten todos los chats o se marquen leídos; verlos
 * (aquí, en la orden o en la campana) no la quita. Vuelve con un mensaje nuevo.
 */
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import {
  XMarkIcon, CheckIcon, ChevronLeftIcon, ChevronRightIcon, ArrowTopRightOnSquareIcon, ChatBubbleOvalLeftEllipsisIcon,
} from '@heroicons/vue/24/outline'
import ChatOrden from '@/components/ordenes/ChatOrden.vue'
import { useAuthStore } from '@/stores/auth'
import { useNotificacionesStore } from '@/stores/notificaciones'
import { useChatsOrdenesStore } from '@/stores/chatsOrdenes'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import { despuesDeLaPantalla } from '@/utils/despuesDeLaPantalla'

const router = useRouter()
const auth   = useAuthStore()
const notif  = useNotificacionesStore()
const store  = useChatsOrdenesStore()
const toast  = useToast()

// ── Cuándo se pide ──────────────────────────────────────────────────────────
// Al abrir la app y cada vez que cambian los avisos por contestar de la
// campana (llegó uno en vivo, se contestó en otro aparato). Sin reloj propio: la
// campana ya se pone al día sola.
const avisosDeChat = computed(() => notif.items
  .filter(n => n.tipo === 'orden_mensaje' && n.datos?.por_contestar).map(n => n.id).join(','))
let montada = true
let yaPidio = false
watch(avisosDeChat, () => { if (yaPidio) store.cargar() })
watch(() => auth.usuario?.id, async (id, antes) => {
  if (antes && antes !== id) { store.limpiar(); cerrar() }
  if (!id) return
  await despuesDeLaPantalla(() => {
    if (!montada) return
    yaPidio = true
    store.cargar()
  })
}, { immediate: true })

// ── Ventana ─────────────────────────────────────────────────────────────────
const abierta = ref(false)
const actual  = ref(null)      // el chat abierto; null = la lista
const otros   = computed(() => store.chats.filter(c => c.orden_id !== actual.value?.orden_id))
const primero = computed(() => store.chats[0] ?? null)

function abrir(chat = null) {
  ocultarVistazo()
  actual.value = chat ?? (store.chats.length === 1 ? store.chats[0] : null)
  abierta.value = true
}
function cerrar() {
  abierta.value = false
  actual.value  = null
}
function verOrden() {
  const id = actual.value.orden_id
  cerrar()
  // `chat` baja hasta la conversación (ver ChatOrden); cambia cada vez para que
  // también sirva si ya estaba en esa orden.
  router.push({ name: 'orden-detalle', params: { id }, query: { chat: String(Date.now()) } })
}

const marcando = ref(false)
async function marcar(accion) {
  if (marcando.value) return false
  marcando.value = true
  try {
    await accion()
    return true
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo marcar como leído. Inténtalo otra vez.')
    return false
  } finally {
    marcando.value = false
  }
}
async function marcarLeido(chat) {
  if (!await marcar(() => store.marcarLeido(chat.orden_id))) return
  if (store.chats.length) actual.value = null
  else cerrar()
}
async function marcarTodos() {
  if (!await confirmar('¿Marcar todos como leídos? Los mensajes siguen guardados en cada orden.', { boton: 'Marcar todos' })) return
  if (await marcar(() => store.marcarTodos())) cerrar()
}
const pendienteActual = computed(() => !!actual.value && store.tiene(actual.value.orden_id))

// ── Vistazo: quién escribió y qué, al lado de la burbuja, unos segundos ─────
const vistazo = ref(false)
let relojVistazo = null
let ultimoAviso  = 0
function ocultarVistazo() { vistazo.value = false; clearTimeout(relojVistazo) }
watch(primero, (c) => {
  if (!c) { ocultarVistazo(); return }
  const nuevo = c.aviso_id > ultimoAviso
  ultimoAviso = Math.max(ultimoAviso, c.aviso_id)
  if (!nuevo || abierta.value) return
  vistazo.value = true
  clearTimeout(relojVistazo)
  relojVistazo = setTimeout(() => { vistazo.value = false }, 8000)
}, { immediate: true })

// ── Moverla ─────────────────────────────────────────────────────────────────
// Se arrastra y al soltarla se pega al borde más cercano. De entrada va encima
// del botón del asistente, a la derecha.
const TAM    = 56
const MARGEN = 10
const CLAVE  = 'burbuja-mensajes-pos'
// `clientWidth`: sin la barra de scroll del computador, que tapaba el globo del número.
const tamVentana = () => ({ w: document.documentElement.clientWidth, h: window.innerHeight })
const ventana = ref(tamVentana())
const guardada = (() => {
  try {
    const p = JSON.parse(localStorage.getItem(CLAVE))
    if (p && ['izq', 'der'].includes(p.lado) && Number.isFinite(p.y)) return p
  } catch { /* sin memoria: la de siempre */ }
  return null
})()
const sitio = ref(guardada ?? { lado: 'der', y: window.innerHeight - 52 - 160 - TAM - 14 })
const enLaMano = ref(null)     // { x, y } mientras se arrastra

const alcance = (v, max) => Math.min(Math.max(MARGEN, v), max - TAM - MARGEN)
const pos = computed(() => {
  const { w, h } = ventana.value
  if (enLaMano.value) return { x: alcance(enLaMano.value.x, w), y: alcance(enLaMano.value.y, h) }
  return { x: sitio.value.lado === 'izq' ? MARGEN : w - TAM - MARGEN, y: alcance(sitio.value.y, h) }
})
const aLaDerecha = computed(() => pos.value.x + TAM / 2 > ventana.value.w / 2)

let agarre = null
let seArrastro = false
function alApretar(e) {
  if (e.button !== 0) return
  e.currentTarget.setPointerCapture(e.pointerId)
  seArrastro = false
  agarre = { cx: e.clientX, cy: e.clientY, ...pos.value }
}
function alMover(e) {
  if (!agarre) return
  const dx = e.clientX - agarre.cx, dy = e.clientY - agarre.cy
  if (!seArrastro && Math.hypot(dx, dy) < 6) return
  seArrastro = true
  ocultarVistazo()
  enLaMano.value = { x: agarre.x + dx, y: agarre.y + dy }
}
function alSoltar() {
  if (enLaMano.value) {
    sitio.value = { lado: aLaDerecha.value ? 'der' : 'izq', y: pos.value.y }
    try { localStorage.setItem(CLAVE, JSON.stringify(sitio.value)) } catch { /* no se recuerda */ }
  }
  agarre = null
  enLaMano.value = null
}
// Por `click`, no al soltar: así también abre con el teclado.
function alTocar() {
  if (seArrastro) { seArrastro = false; return }
  abrir()
}

// ── Celular: la ventana ocupa lo que deja libre el teclado ──────────────────
const libre = ref(null)
function medir() {
  ventana.value = tamVentana()
  const vv = window.visualViewport
  libre.value = vv && window.innerWidth < 640 ? { top: `${vv.offsetTop}px`, height: `${vv.height}px` } : null
}
function alTeclear(e) {
  if (e.key === 'Escape' && abierta.value && !e.defaultPrevented) cerrar()
}
onMounted(() => {
  medir()
  window.addEventListener('resize', medir)
  window.addEventListener('keydown', alTeclear)
  window.visualViewport?.addEventListener('resize', medir)
  window.visualViewport?.addEventListener('scroll', medir)
})
onBeforeUnmount(() => {
  montada = false
  clearTimeout(relojVistazo)
  window.removeEventListener('resize', medir)
  window.removeEventListener('keydown', alTeclear)
  window.visualViewport?.removeEventListener('resize', medir)
  window.visualViewport?.removeEventListener('scroll', medir)
})

const iniciales = (nombre) =>
  (nombre || '?').trim().split(/\s+/).slice(0, 2).map(p => p[0]).join('').toUpperCase()
const tope = (n) => (n > 99 ? '99+' : n)
function hace(iso) {
  const min = Math.floor((Date.now() - new Date(iso)) / 60000)
  if (min < 1)  return 'Ahora'
  if (min < 60) return `${min} min`
  if (min < 60 * 24) return `${Math.floor(min / 60)} h`
  return new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })
}
</script>

<template>
  <Teleport to="body">
    <!-- La burbuja. Por debajo de las ventanas de la app (z-50): no las tapa. -->
    <Transition name="burbuja">
      <div
        v-if="primero && !abierta"
        class="fixed z-40 left-0 top-0"
        :class="enLaMano ? '' : 'transition-transform duration-200'"
        :style="{ transform: `translate(${pos.x}px, ${pos.y}px)` }"
      >
        <button
          type="button"
          :aria-label="`${store.total} mensaje${store.total === 1 ? '' : 's'} por contestar en ${store.chats.length} ${store.chats.length === 1 ? 'orden' : 'órdenes'}`"
          title="Mensajes de tus órdenes. Arrastra para mover."
          class="relative block w-14 h-14 rounded-full bg-blue-900 text-white text-base font-bold shadow-lg ring-2 ring-white select-none touch-none"
          :class="enLaMano ? 'cursor-grabbing' : ''"
          @pointerdown="alApretar" @pointermove="alMover" @pointerup="alSoltar" @pointercancel="alSoltar"
          @click="alTocar"
        >
          {{ iniciales(primero.autor) }}
          <span class="absolute -bottom-1 -right-1 w-6 h-6 rounded-full bg-blue-600 ring-2 ring-white flex items-center justify-center">
            <ChatBubbleOvalLeftEllipsisIcon class="w-4 h-4" />
          </span>
          <span class="absolute -top-1.5 -right-1.5 min-w-[1.5rem] h-6 px-1.5 rounded-full bg-red-600 text-white text-xs font-bold flex items-center justify-center ring-2 ring-white">
            {{ tope(store.total) }}
          </span>
        </button>

        <!-- Quién escribió y qué -->
        <button
          v-if="vistazo"
          type="button" @click="abrir(primero)"
          class="despliega absolute top-1/2 -translate-y-1/2 w-60 text-left bg-white border border-gray-200 rounded-2xl shadow-lg px-3 py-2"
          :class="aLaDerecha ? 'right-[4.25rem]' : 'left-[4.25rem]'"
        >
          <span class="block text-xs font-semibold text-gray-800 truncate">{{ primero.autor ?? 'Mensaje nuevo' }} · {{ primero.referencia }}</span>
          <span class="block text-xs text-gray-600 leading-snug line-clamp-2 break-words">{{ primero.texto }}</span>
        </button>
      </div>
    </Transition>

    <!-- La ventana: toda la pantalla en el celular, abajo a la derecha en el computador -->
    <Transition name="ventana">
      <section
        v-if="abierta"
        role="dialog" :aria-label="actual ? `Mensajes de la orden ${actual.referencia}` : 'Mensajes por contestar'"
        class="fixed z-[60] inset-x-0 top-0 h-dvh flex flex-col bg-white overflow-hidden shadow-2xl
               sm:inset-x-auto sm:top-auto sm:right-4 sm:bottom-4 sm:w-[25rem] sm:h-[min(38rem,85dvh)] sm:rounded-2xl sm:border sm:border-gray-200"
        :style="libre"
      >
        <header class="flex items-center gap-2 px-3 py-2.5 bg-blue-900 text-white flex-shrink-0">
          <button v-if="actual && otros.length" type="button" @click="actual = null"
            class="flex items-center gap-0.5 p-1.5 -ml-1 rounded-lg hover:bg-white/15 text-sm font-semibold"
            :aria-label="`Volver a los mensajes, faltan ${otros.length}`">
            <ChevronLeftIcon class="w-5 h-5" />{{ otros.length }}
          </button>
          <div class="flex-1 min-w-0 pl-1">
            <p class="text-sm font-semibold leading-tight truncate">{{ actual ? `Orden ${actual.referencia}` : 'Mensajes por contestar' }}</p>
            <p class="text-xs text-white/75 leading-tight truncate">
              {{ actual ? actual.cliente : 'Se van cuando contestas o los marcas leídos' }}
            </p>
          </div>
          <button v-if="pendienteActual" type="button" @click="marcarLeido(actual)" :disabled="marcando"
            class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-white/15 hover:bg-white/25 text-xs font-semibold disabled:opacity-50 flex-shrink-0">
            <CheckIcon class="w-4 h-4" /> Marcar leído
          </button>
          <button v-if="actual" type="button" @click="verOrden" title="Ver la orden" aria-label="Ver la orden"
            class="p-1.5 rounded-lg hover:bg-white/15 flex-shrink-0">
            <ArrowTopRightOnSquareIcon class="w-5 h-5" />
          </button>
          <button type="button" @click="cerrar" title="Cerrar" aria-label="Cerrar" class="p-1.5 rounded-lg hover:bg-white/15 flex-shrink-0">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </header>

        <!-- Este ya está: al siguiente sin volver a la lista -->
        <button v-if="actual && !pendienteActual && otros.length" type="button" @click="actual = otros[0]"
          class="flex items-center gap-2 px-4 py-2.5 bg-blue-50 border-b border-blue-200 text-left flex-shrink-0">
          <span class="flex-1 min-w-0 truncate text-sm text-blue-700">
            {{ otros.length === 1 ? 'Te falta 1 chat' : `Te faltan ${otros.length} chats` }}: {{ otros[0].autor ?? 'Mensaje' }} · {{ otros[0].referencia }}
          </span>
          <span class="flex items-center gap-0.5 text-sm font-semibold text-blue-700 flex-shrink-0">Siguiente <ChevronRightIcon class="w-4 h-4" /></span>
        </button>

        <ChatOrden v-if="actual" :key="actual.orden_id" :orden-id="actual.orden_id" flotante />

        <template v-else>
          <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain divide-y divide-gray-100">
            <p v-if="!store.chats.length" class="text-sm text-gray-500 text-center py-12">No tienes mensajes por contestar.</p>
            <div v-for="c in store.chats" :key="c.orden_id" class="flex items-center hover:bg-gray-50">
              <button type="button" @click="abrir(c)" class="flex-1 min-w-0 flex items-center gap-3 text-left pl-3 py-3">
                <span class="w-11 h-11 rounded-full bg-blue-900 text-white text-sm font-bold flex items-center justify-center flex-shrink-0">{{ iniciales(c.autor) }}</span>
                <span class="flex-1 min-w-0">
                  <span class="flex items-baseline gap-2">
                    <span class="flex-1 min-w-0 truncate text-sm font-semibold text-gray-800">{{ c.autor ?? 'Mensaje' }}</span>
                    <span class="text-xs text-gray-500 flex-shrink-0">{{ hace(c.created_at) }}</span>
                  </span>
                  <span class="block truncate text-xs text-gray-500">Orden {{ c.referencia }} · {{ c.cliente }}</span>
                  <span class="flex items-center gap-2">
                    <span class="flex-1 min-w-0 truncate text-sm text-gray-700">{{ c.texto }}</span>
                    <span :class="['min-w-[1.25rem] h-5 px-1.5 rounded-full text-xs font-bold text-white flex items-center justify-center flex-shrink-0',
                      c.mencion ? 'bg-red-600' : 'bg-blue-600']"
                      :title="c.mencion ? 'Te preguntaron' : 'Mensajes sin leer'">{{ tope(c.total) }}</span>
                  </span>
                </span>
              </button>
              <button type="button" @click="marcarLeido(c)" :disabled="marcando"
                title="Marcar leído" :aria-label="`Marcar leído el chat de la orden ${c.referencia}`"
                class="p-3 text-gray-400 hover:text-blue-600 disabled:opacity-50 flex-shrink-0">
                <CheckIcon class="w-5 h-5" />
              </button>
            </div>
          </div>
          <footer v-if="store.chats.length > 1" class="border-t border-gray-100 p-3 flex-shrink-0">
            <button type="button" @click="marcarTodos" :disabled="marcando"
              class="w-full bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold hover:bg-gray-200 disabled:opacity-50">
              Marcar todos como leídos
            </button>
          </footer>
        </template>
      </section>
    </Transition>
  </Teleport>
</template>

<style scoped>
/* El tamaño lo cambia el botón y no la caja: la caja está puesta en su sitio con
   `transform`, y un `scale` encima también le achica el camino (entraba volando). */
.burbuja-enter-active, .burbuja-leave-active { transition: opacity 150ms ease-out; }
.burbuja-enter-active > button { transition: scale 150ms ease-out; }
.burbuja-enter-from, .burbuja-leave-to { opacity: 0; }
.burbuja-enter-from > button { scale: 0.6; }
.ventana-enter-active { transition: opacity 160ms ease-out, translate 160ms ease-out; }
.ventana-leave-active { transition: opacity 100ms ease-out; }
.ventana-enter-from { opacity: 0; translate: 0 16px; }
.ventana-leave-to { opacity: 0; }
</style>
