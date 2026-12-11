<script setup>
/**
 * Botón "Video" + hoja para recortarlo como en WhatsApp, comprimirlo y subirlo.
 *
 * Pedido del usuario (2026-12-02): en diseños especiales (bocetos) y garantías
 * poder mandar un video corto y escoger "la parte importante", con un tope de
 * segundos y que no pese mucho (plan gratis de Cloudinary). El tope es
 * SEGUNDOS_MAXIMOS (30) y el servidor lo repite.
 *
 * Uso: <AgregarVideo carpeta="bocetos" @subido="url => …" class="…">Video</AgregarVideo>
 * Emite `subido` con el enlace del video ya en Cloudinary. El video se sube
 * apenas se escoge el tramo: no se guarda en el respaldo del celular (pesa).
 */
import { computed, ref, watch, onUnmounted } from 'vue'
import { XMarkIcon, PlayIcon, PauseIcon, VideoCameraIcon } from '@heroicons/vue/24/outline'
import IconoS from '@/components/common/IconoS.vue'
import { useToast } from '@/composables/useToast'
import { SEGUNDOS_MAXIMOS, duracionTexto } from '@/utils/video'
import { comprimirVideo, subirVideo, MB_MAXIMOS_SIN_COMPRIMIR } from '@/utils/subirVideo'

defineOptions({ inheritAttrs: false })

const props = defineProps({
  carpeta: { type: String, required: true },
  deshabilitado: { type: Boolean, default: false },
})
const emit = defineEmits(['subido'])
const toast = useToast()

const archivo = ref(null)
const urlLocal = ref(null)
const video = ref(null)
const barra = ref(null)

const duracion = ref(0)
const inicio = ref(0)
const fin = ref(0)
const actual = ref(0)
const reproduciendo = ref(false)
const sinVista = ref(false)   // el navegador no sabe mostrar este formato (HEVC en Android…)

// 'eligiendo' → 'comprimiendo' → 'subiendo'
const estado = ref('eligiendo')
const progreso = ref(0)

const largo = computed(() => Math.max(0, fin.value - inicio.value))
const MINIMO = computed(() => Math.min(1, duracion.value || 1))
const pct = (s) => (duracion.value ? (s / duracion.value) * 100 : 0)
const ocupado = computed(() => estado.value !== 'eligiendo')

function escoger(e) {
  const f = e.target.files?.[0]
  e.target.value = ''
  if (!f) return
  if (!f.type.startsWith('video/') && !/\.(mp4|mov|webm|m4v|3gp)$/i.test(f.name)) {
    toast.error('Ese archivo no es un video.')
    return
  }
  archivo.value = f
  urlLocal.value = URL.createObjectURL(f)
  duracion.value = 0
  inicio.value = 0
  fin.value = 0
  sinVista.value = false
  estado.value = 'eligiendo'
  progreso.value = 0
}

function alCargar() {
  const d = video.value?.duration
  if (!Number.isFinite(d) || d <= 0) return
  ponerDuracion(d)
}

function ponerDuracion(d) {
  duracion.value = d
  inicio.value = 0
  fin.value = Math.min(d, SEGUNDOS_MAXIMOS)
}

// Si el navegador no puede mostrarlo, igual se puede escoger el tramo a ciegas:
// la duración se lee del archivo.
async function alFallarVista() {
  sinVista.value = true
  if (duracion.value) return
  try {
    const mb = await import('mediabunny')
    const input = new mb.Input({ source: new mb.BlobSource(archivo.value), formats: mb.ALL_FORMATS })
    const d = await input.computeDuration()
    input.dispose()
    if (d > 0) ponerDuracion(d)
    else throw new Error('sin duración')
  } catch {
    toast.error('No se pudo leer ese video. Prueba con otro.')
    cerrar()
  }
}

function irA(s) {
  if (video.value && !sinVista.value) video.value.currentTime = s
  actual.value = s
}

// Se repite solo el tramo escogido.
function alAvanzar() {
  const t = video.value?.currentTime ?? 0
  actual.value = t
  if (t >= fin.value - 0.05) video.value.currentTime = inicio.value
}

function alternar() {
  const v = video.value
  if (!v || sinVista.value) return
  if (v.paused) {
    if (v.currentTime < inicio.value || v.currentTime >= fin.value - 0.05) v.currentTime = inicio.value
    v.play().catch(() => {})
  } else v.pause()
}

// ── Arrastrar las manijas (o el tramo entero) ───────────────────────────────
let arrastre = null

function empezar(tipo, e) {
  if (ocupado.value || !duracion.value) return
  e.preventDefault()
  video.value?.pause()
  arrastre = { tipo, x0: e.clientX, ini0: inicio.value, fin0: fin.value }
  window.addEventListener('pointermove', mover)
  window.addEventListener('pointerup', soltar, { once: true })
  window.addEventListener('pointercancel', soltar, { once: true })
}

function mover(e) {
  if (!arrastre || !barra.value) return
  const dt = ((e.clientX - arrastre.x0) / barra.value.clientWidth) * duracion.value
  const { tipo, ini0, fin0 } = arrastre
  const d = duracion.value
  if (tipo === 'inicio') {
    const nuevo = Math.min(Math.max(ini0 + dt, 0), fin0 - MINIMO.value)
    inicio.value = nuevo
    // Como en WhatsApp: si se pasa del tope, la otra manija la sigue.
    if (fin0 - nuevo > SEGUNDOS_MAXIMOS) fin.value = nuevo + SEGUNDOS_MAXIMOS
    else fin.value = fin0
    irA(nuevo)
  } else if (tipo === 'fin') {
    const nuevo = Math.max(Math.min(fin0 + dt, d), ini0 + MINIMO.value)
    fin.value = nuevo
    if (nuevo - ini0 > SEGUNDOS_MAXIMOS) inicio.value = nuevo - SEGUNDOS_MAXIMOS
    else inicio.value = ini0
    irA(nuevo)
  } else {
    const l = fin0 - ini0
    const nuevo = Math.min(Math.max(ini0 + dt, 0), d - l)
    inicio.value = nuevo
    fin.value = nuevo + l
    irA(nuevo)
  }
}

function soltar() {
  arrastre = null
  window.removeEventListener('pointermove', mover)
}

// ── Recortar, comprimir y subir ─────────────────────────────────────────────
async function usar() {
  if (ocupado.value || !archivo.value || largo.value <= 0) return
  video.value?.pause()
  const ini = inicio.value, f = fin.value
  try {
    estado.value = 'comprimiendo'
    progreso.value = 0
    let blob = await comprimirVideo(archivo.value, { inicio: ini, fin: f, onProgreso: p => { progreso.value = p } })
    let tramo = { inicio: 0, fin: f - ini }
    if (!blob) {
      // Este celular no pudo comprimir: va el original y recorta Cloudinary.
      if (archivo.value.size > MB_MAXIMOS_SIN_COMPRIMIR * 1024 * 1024) {
        throw new Error('Este celular no puede recortar un video tan pesado. Recórtalo primero en la galería o grábalo más corto.')
      }
      blob = archivo.value
      tramo = { inicio: ini, fin: f }
    }
    estado.value = 'subiendo'
    progreso.value = 0
    const url = await subirVideo(blob, { carpeta: props.carpeta, ...tramo, onProgreso: p => { progreso.value = p } })
    emit('subido', url)
    estado.value = 'eligiendo'
    cerrar()
  } catch (e) {
    toast.error(e?.response?.data?.message || e?.message || 'No se pudo subir el video.')
    estado.value = 'eligiendo'
  }
}

function cerrar() {
  if (estado.value !== 'eligiendo' && archivo.value) return
  soltar()
  if (urlLocal.value) URL.revokeObjectURL(urlLocal.value)
  urlLocal.value = null
  archivo.value = null
  reproduciendo.value = false
}

watch(archivo, (a) => { if (!a) estado.value = 'eligiendo' })
onUnmounted(() => {
  soltar()
  if (urlLocal.value) URL.revokeObjectURL(urlLocal.value)
})

const textoEstado = computed(() =>
  estado.value === 'comprimiendo' ? `Recortando y comprimiendo… ${Math.round(progreso.value * 100)} %`
  : estado.value === 'subiendo' ? `Subiendo… ${Math.round(progreso.value * 100)} %`
  : '')
</script>

<template>
  <label
    v-bind="$attrs"
    :class="{ 'opacity-50 pointer-events-none': deshabilitado }"
  >
    <slot>
      <VideoCameraIcon class="w-4 h-4" />
      Video
    </slot>
    <input type="file" accept="video/*" class="hidden" :disabled="deshabilitado" @change="escoger" />
  </label>

  <Teleport to="body">
    <div
      v-if="archivo"
      class="fixed inset-0 z-[120] bg-black/40 flex items-end sm:items-center justify-center"
      @click.self="cerrar"
    >
      <div class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl shadow-xl max-h-[95vh] flex flex-col">
        <div class="flex items-center justify-between px-4 pt-4 pb-2">
          <div>
            <h3 class="text-base font-bold text-gray-900">Recortar video</h3>
            <p class="text-xs text-gray-500">Escoge la parte importante · máximo {{ SEGUNDOS_MAXIMOS }} segundos</p>
          </div>
          <button
            type="button"
            class="p-1.5 rounded-full text-gray-400 hover:text-gray-600 disabled:opacity-40"
            :disabled="ocupado"
            aria-label="Cerrar"
            @click="cerrar"
          >
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div class="px-4 pb-4 space-y-3 overflow-y-auto">
          <!-- Vista previa: se repite solo el tramo escogido -->
          <div class="relative bg-black rounded-xl overflow-hidden flex items-center justify-center" style="height: min(45vh, 22rem)">
            <video
              v-show="!sinVista"
              ref="video"
              :src="urlLocal"
              playsinline
              preload="metadata"
              class="max-w-full max-h-full cursor-pointer"
              @loadedmetadata="alCargar"
              @error="alFallarVista"
              @timeupdate="alAvanzar"
              @play="reproduciendo = true"
              @pause="reproduciendo = false"
              @click="alternar"
            />
            <p v-if="sinVista" class="text-white/80 text-xs text-center px-6">
              Este video no se puede ver aquí, pero sí se puede recortar y subir.
            </p>
            <button
              v-if="!sinVista && duracion"
              type="button"
              class="absolute bottom-2 left-2 w-9 h-9 rounded-full bg-black/60 text-white flex items-center justify-center"
              :aria-label="reproduciendo ? 'Pausar' : 'Reproducir'"
              @click="alternar"
            >
              <PauseIcon v-if="reproduciendo" class="w-5 h-5" />
              <PlayIcon v-else class="w-5 h-5" />
            </button>
          </div>

          <!-- Barra para escoger el tramo -->
          <div v-if="duracion" class="space-y-1.5 select-none">
            <div ref="barra" class="relative h-11 rounded-lg bg-gray-200 touch-none">
              <!-- el tramo escogido: se arrastra entero -->
              <div
                class="absolute inset-y-0 border-y-2 border-blue-600 bg-blue-600/20 cursor-grab"
                :style="{ left: pct(inicio) + '%', width: pct(largo) + '%' }"
                @pointerdown="empezar('tramo', $event)"
              />
              <!-- dónde va la reproducción -->
              <div
                v-if="!sinVista"
                class="absolute inset-y-0 w-0.5 bg-gray-900 pointer-events-none"
                :style="{ left: pct(actual) + '%' }"
              />
              <button
                type="button"
                class="absolute inset-y-0 -ml-3 w-6 flex items-center justify-center cursor-ew-resize"
                :style="{ left: pct(inicio) + '%' }"
                aria-label="Inicio del recorte"
                @pointerdown="empezar('inicio', $event)"
              >
                <span class="block w-3 h-full rounded-l-md bg-blue-600" />
              </button>
              <button
                type="button"
                class="absolute inset-y-0 -ml-3 w-6 flex items-center justify-center cursor-ew-resize"
                :style="{ left: pct(fin) + '%' }"
                aria-label="Fin del recorte"
                @pointerdown="empezar('fin', $event)"
              >
                <span class="block w-3 h-full rounded-r-md bg-blue-600" />
              </button>
            </div>
            <div class="flex justify-between text-xs text-gray-500">
              <span>{{ duracionTexto(inicio) }}</span>
              <span class="font-semibold" :class="largo > SEGUNDOS_MAXIMOS ? 'text-red-600' : 'text-gray-900'">
                {{ duracionTexto(largo) }} de {{ duracionTexto(duracion) }}
              </span>
              <span>{{ duracionTexto(fin) }}</span>
            </div>
          </div>
          <div v-else class="flex justify-center py-3"><IconoS /></div>

          <div v-if="ocupado" class="space-y-1.5">
            <div class="flex items-center gap-2 text-xs text-gray-600">
              <IconoS :registra-carga="false" class="w-4 h-4" />
              {{ textoEstado }}
            </div>
            <div class="h-1.5 rounded-full bg-gray-200 overflow-hidden">
              <div class="h-full bg-blue-600 transition-all" :style="{ width: Math.round(progreso * 100) + '%' }" />
            </div>
          </div>

          <button
            type="button"
            class="w-full bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold py-3 disabled:opacity-50"
            :disabled="ocupado || !duracion || largo <= 0"
            @click="usar"
          >
            {{ ocupado ? 'Espera…' : 'Usar este tramo' }}
          </button>
          <p class="text-[0.7rem] text-gray-400 text-center">
            Se guarda comprimido y sin el resto del video, para que no pese.
          </p>
        </div>
      </div>
    </div>
  </Teleport>
</template>
