<script setup>
/**
 * Configuración (el engrane del encabezado; ruta /perfil).
 *
 * Pedido del usuario (2026-12-03): "un buen módulo de configuración
 * profesional, separado por secciones". Antes era una sola columna larga
 * (cuenta, avisos, contraseña, firma, apariencia, perfiles) y lo de avisos
 * quedaba enterrado. Ahora:
 *  - en el celular, una lista de secciones (como los ajustes del teléfono) y
 *    cada una se abre con su botón de volver;
 *  - en el PC, el menú a la izquierda y la sección a la derecha.
 * La sección vive en la pantalla, no en la dirección: App.vue vuelve a montar
 * la página cuando cambia la dirección y se perdería lo escrito. `?seccion=`
 * sirve para llegar directo (p. ej. ?seccion=notificaciones).
 *
 * Nada de lo que hace cada sección cambió; solo cómo se ordena.
 */
import BotonAtras from '@/components/common/BotonAtras.vue'
import { cloudinaryOpt } from '@/utils/cloudinary'
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore, MAX_PERFILES } from '@/stores/auth'
import { useAppearanceStore } from '@/stores/appearance'
import api from '@/api'
import FirmaCanvas from '@/components/FirmaCanvas.vue'
import AvisosUrgentes from '@/components/usuarios/AvisosUrgentes.vue'
import MisSesiones from '@/components/usuarios/MisSesiones.vue'
import MiSegundoPaso from '@/components/segundoPaso/MiSegundoPaso.vue'
import PedirCodigo from '@/components/segundoPaso/PedirCodigo.vue'
import AvisosDelDia from '@/components/usuarios/AvisosDelDia.vue'
import { registrarPush } from '@/composables/usePushNotifications'
import { CheckCircleIcon, EyeIcon, EyeSlashIcon } from '@heroicons/vue/24/solid'
import { confirmar } from '@/composables/useConfirmar'
import {
  SunIcon, MoonIcon, UserCircleIcon, TrashIcon, PlusCircleIcon,
  LockClosedIcon, BellIcon, SwatchIcon, PencilSquareIcon, UsersIcon,
  ChevronRightIcon, DevicePhoneMobileIcon,
} from '@heroicons/vue/24/outline'

const auth       = useAuthStore()
const appearance = useAppearanceStore()
const route      = useRoute()
const ocultarFirma = computed(() => ['conductor', 'despachador'].includes(auth.usuario?.rol))

// ── Secciones ────────────────────────────────────────────────────────────────
const secciones = computed(() => [
  { clave: 'cuenta',         nombre: 'Mi cuenta',      icono: UserCircleIcon,   color: 'text-blue-600',
    descripcion: 'Tus datos en el sistema.', resumen: auth.usuario?.email ?? 'Nombre, correo y puesto' },
  { clave: 'notificaciones', nombre: 'Notificaciones', icono: BellIcon,         color: 'text-red-500',
    descripcion: 'Qué te llega como urgente, qué te llega en un resumen al día y los avisos en este aparato.',
    resumen: textoPush.value },
  { clave: 'apariencia',     nombre: 'Apariencia',     icono: SwatchIcon,       color: 'text-amber-500',
    descripcion: 'Modo claro u oscuro y tamaño de la letra. Se guarda en este aparato.',
    resumen: `${appearance.darkMode ? 'Oscuro' : 'Claro'} · letra ${(fontOptions.find(o => o.value === appearance.fontSize)?.label ?? 'normal').toLowerCase()}` },
  { clave: 'firma',          nombre: 'Mi firma',       icono: PencilSquareIcon, color: 'text-emerald-600', ve: !ocultarFirma.value,
    descripcion: 'Se usa automáticamente al crear órdenes.', resumen: auth.usuario?.firma_url ? 'Guardada' : 'Sin firma guardada' },
  { clave: 'perfiles',       nombre: 'Varios perfiles', icono: UsersIcon,       color: 'text-purple-600',
    descripcion: `Cambiar de usuario sin cerrar sesión cuando varias personas comparten un equipo. Hasta ${MAX_PERFILES}.`,
    resumen: `${auth.perfiles.length} de ${MAX_PERFILES} en este equipo` },
  { clave: 'seguridad',      nombre: 'Seguridad',      icono: LockClosedIcon,   color: 'text-gray-600',
    descripcion: 'Dónde está abierta tu cuenta, y tu correo y contraseña.', resumen: 'Sesiones, correo y contraseña' },
].filter(s => s.ve !== false))

// En el PC hay espacio para el menú y la sección a la vez.
const consultaAncha = window.matchMedia('(min-width: 640px)')
const esAncha = ref(consultaAncha.matches)
const alCambiarAncho = (e) => { esAncha.value = e.matches }
onMounted(() => consultaAncha.addEventListener('change', alCambiarAncho))
onUnmounted(() => consultaAncha.removeEventListener('change', alCambiarAncho))

const elegida = ref(route.query.seccion ?? null)
const abierta = computed(() => {
  const s = secciones.value.find(x => x.clave === elegida.value)
  return s ?? (esAncha.value ? secciones.value[0] : null)
})

function abrir(clave) {
  elegida.value = clave
  if (!esAncha.value) window.scrollTo({ top: 0 })
}
function volver() {
  elegida.value = null
  window.scrollTo({ top: 0 })
}

// ── Avisos en este aparato (push) ────────────────────────────────────────────
const soportaPush = 'Notification' in window && 'serviceWorker' in navigator && 'PushManager' in window
const permisoPush = ref(soportaPush ? Notification.permission : 'no')
const activandoPush = ref(false)
const textoPush = computed(() => ({
  granted: 'Avisos activos en este aparato',
  denied:  'Avisos bloqueados en este aparato',
  default: 'Avisos sin activar en este aparato',
  no:      'Urgentes y resumen del día',
}[permisoPush.value]))

async function activarPush() {
  activandoPush.value = true
  try {
    await registrarPush()
  } finally {
    permisoPush.value = Notification.permission
    activandoPush.value = false
  }
}

const iniciales = computed(() => (auth.usuario?.nombre ?? '?')
  .split(/\s+/).filter(Boolean).slice(0, 2).map(p => p[0].toUpperCase()).join(''))

const fontOptions = [
  { value: 'sm',   label: 'Pequeña', sizeClass: 'text-sm' },
  { value: 'base', label: 'Normal',  sizeClass: 'text-xl' },
  { value: 'lg',   label: 'Grande',  sizeClass: 'text-3xl' },
]

// ── Firma ────────────────────────────────────────────────────────────────────
const firmaBlob    = ref(null)
const cambiandoFirma = ref(!auth.usuario?.firma_url)
const guardando    = ref(false)
const guardado     = ref(false)
const errFirma     = ref('')

async function guardarFirma() {
  if (!firmaBlob.value) return
  guardando.value = true
  errFirma.value  = ''
  guardado.value  = false
  try {
    const fd = new FormData()
    fd.append('foto', firmaBlob.value, 'firma.png')
    fd.append('folder', 'firmas')
    const { data: uploadData } = await api.post('/upload/foto', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    await api.patch('/auth/mi-firma', { firma_url: uploadData.url })
    auth.setFirma(uploadData.url)
    cambiandoFirma.value = false
    firmaBlob.value = null
    guardado.value  = true
  } catch (e) {
    errFirma.value = e.response?.data?.message ?? 'Error al guardar la firma'
  } finally {
    guardando.value = false
  }
}

function iniciarCambio() {
  cambiandoFirma.value = true
  firmaBlob.value = null
  guardado.value  = false
}

function cancelarCambio() {
  cambiandoFirma.value = false
  firmaBlob.value = null
}

// ── Seguridad (email / contraseña) ───────────────────────────────────────────
const segForm = ref({ password_actual: '', email: '', password_nuevo: '', password_nuevo_confirmation: '' })
const segGuardando  = ref(false)
const segOk         = ref(false)
const vueltaSesiones = ref(0) // al cambiar la cuenta se cierran las demás: se vuelve a pedir la lista
const segErr        = ref('')
const segFieldErrs  = ref({})
const mostrarActual = ref(false)
const mostrarNuevo  = ref(false)

function resetSeg() {
  segForm.value = { password_actual: '', email: '', password_nuevo: '', password_nuevo_confirmation: '' }
  segErr.value  = ''
  segFieldErrs.value = {}
  segOk.value   = false
  mostrarActual.value = false
  mostrarNuevo.value  = false
}

async function guardarCuenta() {
  segErr.value = ''
  segFieldErrs.value = {}
  segOk.value  = false

  if (!segForm.value.email && !segForm.value.password_nuevo) {
    segErr.value = 'Escribe un nuevo email, una nueva contraseña, o ambos.'
    return
  }
  if (segForm.value.password_nuevo && segForm.value.password_nuevo !== segForm.value.password_nuevo_confirmation) {
    segFieldErrs.value.password_nuevo_confirmation = 'Las contraseñas no coinciden.'
    return
  }

  segGuardando.value = true
  try {
    const payload = { password_actual: segForm.value.password_actual }
    if (segForm.value.email)         payload.email = segForm.value.email
    if (segForm.value.password_nuevo) {
      payload.password_nuevo = segForm.value.password_nuevo
      payload.password_nuevo_confirmation = segForm.value.password_nuevo_confirmation
    }

    const { data } = await api.patch('/auth/mi-cuenta', payload)
    if (data.email) auth.setEmail(data.email)
    segOk.value = true
    resetSeg()
    segOk.value = true
    vueltaSesiones.value++
  } catch (e) {
    const errs = e.response?.data?.errors ?? {}
    segFieldErrs.value = errs
    segErr.value = e.response?.data?.message ?? 'Error al guardar los cambios.'
  } finally {
    segGuardando.value = false
  }
}

// ── Perfiles alternativos (hasta MAX_PERFILES personas en un mismo equipo) ──
const mostrarFormAlt  = ref(false)
const altEmail        = ref('')
const altPassword     = ref('')
const altGuardando    = ref(false)
const altErr          = ref('')
const altMostrarPass  = ref(false)
const altPideCodigo   = ref(null) // esa cuenta entra además con código: { reto, dias }

async function perfilConCodigo(datos) {
  await auth.perfilConCodigo(datos)
  altPideCodigo.value = null
  mostrarFormAlt.value = false
}

// Colores del avatar por puesto en la lista, para distinguirlos de un vistazo.
const AVATAR_COLORS = ['bg-blue-500', 'bg-purple-500', 'bg-emerald-500', 'bg-amber-500']

function abrirFormAlt(recordado = null) {
  // Si la cuenta ya recuerda con quién alterna, el correo viene puesto: solo
  // falta la contraseña.
  altEmail.value    = recordado?.email ?? ''
  altPassword.value = ''
  altErr.value      = ''
  mostrarFormAlt.value = true
}

function cancelarAlt() {
  mostrarFormAlt.value = false
  altPideCodigo.value = null
  altErr.value = ''
}

async function activarPerfilAlternativo() {
  altErr.value = ''
  if (!altEmail.value || !altPassword.value) {
    altErr.value = 'Ingresa el correo y la contraseña del otro perfil.'
    return
  }
  altGuardando.value = true
  try {
    await auth.loginPerfilAlternativo(altEmail.value, altPassword.value)
    mostrarFormAlt.value = false
  } catch (e) {
    if (e.response?.data?.segundo_paso) {
      altPideCodigo.value = e.response.data
      altPassword.value = ''
    } else if (e.message?.includes('ya está entre') || e.message?.includes('Máximo')) {
      altErr.value = e.message
    } else {
      const serverMsg = e.response?.data?.errors?.email?.[0] ?? e.response?.data?.message ?? null
      altErr.value = serverMsg
        ? `Correo o contraseña incorrectos. Usa exactamente el correo y contraseña con los que ese usuario entra a SODEGE.`
        : 'No se pudo verificar. Revisa correo y contraseña.'
    }
  } finally {
    altGuardando.value = false
  }
}

async function quitarPerfil(p) {
  if (!await confirmar(`¿Quitar a ${p.usuario?.nombre} de este equipo? Su sesión aquí se cierra.`, { boton: 'Quitar', tono: 'peligro' })) return
  auth.eliminarPerfilAlternativo(p.idx)
}

/**
 * Cómo se llama el puesto de alguien.
 *
 * Manda el nombre que le puso la empresa: renombrar "Ebanista" a lo que sea en
 * Gestión tiene que verse también aquí. La lista de abajo es sólo el repuesto
 * para una sesión guardada de antes de que el nombre viajara.
 */
function rolLabel(usuario) {
  if (usuario?.rol_nombre) return usuario.rol_nombre
  const map = { supervisor: 'Supervisor', vendedor: 'Vendedor', conductor: 'Conductor', ebanista: 'Ebanista', despachador: 'Despachador', costurero: 'Costurero' }
  return map[usuario?.rol] ?? usuario?.rol ?? ''
}
</script>

<template>
  <div class="p-4 pantalla-media space-y-4 pb-10">

    <!-- Encabezado: en el celular, dentro de una sección se vuelve a la lista -->
    <div class="flex items-center gap-2">
      <BotonAtras :accion="!esAncha && abierta ? volver : null" />
      <h2 class="text-lg font-bold text-gray-800">
        {{ !esAncha && abierta ? abierta.nombre : 'Configuración' }}
      </h2>
    </div>

    <div class="sm:grid sm:grid-cols-[13rem_1fr] sm:gap-4 sm:items-start">

      <!-- ── Menú de secciones ─────────────────────────────────────────── -->
      <nav v-if="esAncha || !abierta" class="space-y-4 sm:sticky sm:top-4">
        <!-- Quién eres -->
        <div class="bg-white rounded-xl shadow-sm p-4 flex items-center gap-3">
          <div class="w-11 h-11 rounded-full bg-blue-600 text-white flex items-center justify-center text-sm font-bold flex-shrink-0">
            {{ iniciales }}
          </div>
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800 truncate">{{ auth.usuario?.nombre }}</p>
            <p class="text-xs text-gray-500 truncate">{{ rolLabel(auth.usuario) }}</p>
          </div>
        </div>

        <div class="bg-white rounded-xl shadow-sm divide-y divide-gray-100 overflow-hidden">
          <button
            v-for="s in secciones" :key="s.clave"
            type="button" @click="abrir(s.clave)"
            :class="['w-full flex items-center gap-3 px-4 py-3 text-left transition-colors',
              esAncha && abierta?.clave === s.clave ? 'bg-gray-100' : 'hover:bg-gray-50']"
          >
            <div class="w-9 h-9 rounded-lg bg-gray-100 flex items-center justify-center flex-shrink-0">
              <component :is="s.icono" :class="['w-5 h-5', s.color]" />
            </div>
            <div class="flex-1 min-w-0">
              <p :class="['text-sm font-semibold truncate', esAncha && abierta?.clave === s.clave ? 'text-blue-600' : 'text-gray-800']">{{ s.nombre }}</p>
              <p class="text-xs text-gray-500 truncate sm:hidden">{{ s.resumen }}</p>
            </div>
            <ChevronRightIcon class="w-4 h-4 text-gray-300 flex-shrink-0 sm:hidden" />
          </button>
        </div>
      </nav>

      <!-- ── Sección abierta ────────────────────────────────────────────── -->
      <section v-if="abierta" class="space-y-4 min-w-0">
        <div class="hidden sm:block">
          <h3 class="text-base font-bold text-gray-800">{{ abierta.nombre }}</h3>
          <p class="text-xs text-gray-500 mt-0.5">{{ abierta.descripcion }}</p>
        </div>
        <p class="text-xs text-gray-500 sm:hidden">{{ abierta.descripcion }}</p>

        <!-- Mi cuenta -->
        <template v-if="abierta.clave === 'cuenta'">
          <div class="bg-white rounded-xl shadow-sm divide-y divide-gray-100">
            <div class="flex justify-between gap-4 px-4 py-3 text-sm">
              <span class="text-gray-500">Nombre</span>
              <span class="font-medium text-gray-800 text-right">{{ auth.usuario?.nombre }}</span>
            </div>
            <div class="flex justify-between gap-4 px-4 py-3 text-sm">
              <span class="text-gray-500">Correo</span>
              <span class="font-medium text-gray-800 text-right break-all">{{ auth.usuario?.email ?? '—' }}</span>
            </div>
            <div class="flex justify-between gap-4 px-4 py-3 text-sm">
              <span class="text-gray-500">Puesto</span>
              <span class="font-medium text-gray-800 text-right">{{ rolLabel(auth.usuario) }}</span>
            </div>
          </div>
          <p class="text-xs text-gray-500">
            El nombre y el puesto los cambia un supervisor en Trabajadores. El correo y la contraseña, tú en
            <button type="button" @click="abrir('seguridad')" class="text-blue-600 font-semibold">Seguridad</button>.
          </p>
        </template>

        <!-- Notificaciones -->
        <template v-else-if="abierta.clave === 'notificaciones'">
          <!-- En este aparato -->
          <div class="bg-white rounded-xl shadow-sm p-4 flex items-start gap-3">
            <DevicePhoneMobileIcon class="w-5 h-5 text-gray-500 flex-shrink-0 mt-0.5" />
            <div class="flex-1 min-w-0 space-y-1">
              <p class="text-sm font-semibold text-gray-800">Avisos en este aparato</p>
              <p v-if="permisoPush === 'granted'" class="text-xs text-gray-500">
                Activos: los avisos te llegan aunque la app esté cerrada.
              </p>
              <p v-else-if="permisoPush === 'denied'" class="text-xs text-gray-500">
                Bloqueados en el navegador. Para recibirlos, permite las notificaciones de este sitio en los
                ajustes del navegador o del celular.
              </p>
              <p v-else-if="permisoPush === 'default'" class="text-xs text-gray-500">
                Sin activar: solo los ves en la campana mientras la app está abierta.
              </p>
              <p v-else class="text-xs text-gray-500">Este navegador no recibe avisos con la app cerrada.</p>
            </div>
            <span v-if="permisoPush === 'granted'" class="text-xs font-semibold rounded-full px-2 py-0.5 bg-gray-100 text-emerald-600 flex-shrink-0">Activos</span>
            <button
              v-else-if="permisoPush === 'default'"
              type="button" @click="activarPush" :disabled="activandoPush"
              class="bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-1.5 disabled:opacity-50 flex-shrink-0"
            >{{ activandoPush ? 'Activando…' : 'Activar' }}</button>
          </div>

          <div class="bg-white rounded-xl shadow-sm p-4">
            <AvisosUrgentes incrustado />
          </div>
          <div class="bg-white rounded-xl shadow-sm p-4">
            <AvisosDelDia incrustado />
          </div>
          <p class="text-xs text-gray-500">
            Qué avisos te llegan (o cuáles se apagan) lo decide un supervisor en Trabajadores → Notificaciones.
          </p>
        </template>

        <!-- Apariencia -->
        <template v-else-if="abierta.clave === 'apariencia'">
          <div class="bg-white rounded-xl shadow-sm p-4 space-y-5">
            <div class="flex items-center justify-between gap-4">
              <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-gray-100 flex items-center justify-center flex-shrink-0">
                  <MoonIcon v-if="appearance.darkMode" class="w-5 h-5 text-indigo-400" />
                  <SunIcon  v-else                      class="w-5 h-5 text-amber-500" />
                </div>
                <div>
                  <p class="text-sm font-semibold text-gray-800">{{ appearance.darkMode ? 'Modo oscuro' : 'Modo claro' }}</p>
                  <p class="text-xs text-gray-500 mt-0.5">{{ appearance.darkMode ? 'Interfaz oscura activa' : 'Interfaz clara activa' }}</p>
                </div>
              </div>
              <button
                @click="appearance.toggleDark()"
                :class="['relative inline-flex h-6 w-11 flex-shrink-0 items-center rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500', appearance.darkMode ? 'bg-indigo-600' : 'bg-gray-300']"
                role="switch"
                :aria-checked="appearance.darkMode"
                aria-label="Alternar modo oscuro"
              >
                <span :class="['pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-lg transition duration-200 ease-in-out', appearance.darkMode ? 'translate-x-6' : 'translate-x-1']" />
              </button>
            </div>

            <hr class="border-gray-100" />

            <div class="space-y-3">
              <p class="text-sm font-semibold text-gray-800">Tamaño de letra</p>
              <div class="grid grid-cols-3 gap-2">
                <button
                  v-for="opt in fontOptions" :key="opt.value"
                  @click="appearance.setFontSize(opt.value)"
                  :class="['flex flex-col items-center gap-1.5 py-4 rounded-xl border-2 transition-all duration-150',
                    appearance.fontSize === opt.value ? 'border-blue-500 bg-white' : 'border-gray-200 bg-white hover:border-gray-300']"
                >
                  <span :class="['font-bold leading-none', opt.sizeClass, appearance.fontSize === opt.value ? 'text-blue-600' : 'text-gray-700']">Aa</span>
                  <span :class="['text-xs font-medium', appearance.fontSize === opt.value ? 'text-blue-600' : 'text-gray-500']">{{ opt.label }}</span>
                </button>
              </div>
              <p class="text-xs text-gray-500 text-center">Se aplica de inmediato y se guarda solo.</p>
            </div>
          </div>
        </template>

        <!-- Mi firma -->
        <template v-else-if="abierta.clave === 'firma'">
          <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <div class="flex items-start justify-between">
              <p class="text-sm font-semibold text-gray-800">Firma guardada</p>
              <button
                v-if="auth.usuario?.firma_url && !cambiandoFirma"
                @click="iniciarCambio"
                class="text-xs text-blue-600 font-semibold hover:underline flex-shrink-0"
              >Cambiar</button>
            </div>

            <div v-if="auth.usuario?.firma_url && !cambiandoFirma">
              <div class="border border-gray-200 rounded-lg p-3 inline-block bg-white papel">
                <img :src="cloudinaryOpt(auth.usuario.firma_url, 200)" alt="Mi firma" class="h-20 max-w-xs object-contain" />
              </div>
              <div v-if="guardado" class="flex items-center gap-1.5 text-green-600 text-sm mt-2">
                <CheckCircleIcon class="w-4 h-4" />
                Firma guardada correctamente
              </div>
            </div>

            <div v-else-if="!cambiandoFirma" class="text-center py-6 text-gray-500 text-sm rounded-lg border border-dashed border-gray-200">
              Sin firma guardada
            </div>

            <div v-if="cambiandoFirma" class="space-y-3">
              <FirmaCanvas v-model="firmaBlob" />
              <p v-if="errFirma" class="text-sm text-red-600">{{ errFirma }}</p>
              <div class="flex gap-2">
                <button
                  v-if="auth.usuario?.firma_url"
                  type="button" @click="cancelarCambio"
                  class="flex-1 py-2 rounded-lg border border-gray-200 text-sm text-gray-600 hover:bg-gray-50"
                >Cancelar</button>
                <button
                  type="button" @click="guardarFirma" :disabled="!firmaBlob || guardando"
                  class="flex-1 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50"
                >{{ guardando ? 'Guardando...' : 'Guardar firma' }}</button>
              </div>
            </div>
          </div>
        </template>

        <!-- Varios perfiles -->
        <template v-else-if="abierta.clave === 'perfiles'">
          <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
            <div class="flex items-center justify-between">
              <p class="text-sm font-semibold text-gray-800">Perfiles en este equipo</p>
              <span class="text-xs font-semibold rounded-full px-2 py-0.5 bg-gray-100 text-gray-600">{{ auth.perfiles.length }} de {{ MAX_PERFILES }}</span>
            </div>

            <!-- Los perfiles de este aparato. El principal es la sesión: no se quita. -->
            <div
              v-for="p in auth.perfiles" :key="p.idx"
              :class="['flex items-center gap-3 rounded-xl p-3 border-2 transition-all',
                p.activo ? 'border-blue-500' : 'border-gray-200 cursor-pointer hover:border-blue-300']"
              @click="!p.activo && auth.cambiarPerfil(p.idx)"
            >
              <div :class="['w-9 h-9 rounded-full flex items-center justify-center flex-shrink-0 text-white text-sm font-bold', AVATAR_COLORS[p.idx % AVATAR_COLORS.length]]">
                {{ p.usuario?.nombre?.charAt(0)?.toUpperCase() }}
              </div>
              <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-800 truncate">{{ p.usuario?.nombre }}</p>
                <p class="text-xs text-gray-500">
                  {{ rolLabel(p.usuario) }}<span v-if="p.principal" class="text-gray-400"> · principal</span>
                </p>
              </div>
              <span v-if="p.activo" class="text-xs bg-blue-600 text-white px-2 py-0.5 rounded-full font-semibold flex-shrink-0">Activo</span>
              <span v-else class="text-xs text-blue-600 font-semibold flex-shrink-0">Cambiar →</span>
              <!-- Quitar: solo los alternativos. Se frena el click para no cambiar de perfil al mismo tiempo. -->
              <button
                v-if="!p.principal"
                @click.stop="quitarPerfil(p)"
                class="p-1.5 rounded-lg text-gray-400 hover:text-red-500 hover:bg-gray-100 transition-colors flex-shrink-0"
                title="Quitar de este equipo"
              ><TrashIcon class="w-4 h-4" /></button>
            </div>

            <!-- La cuenta recuerda con quiénes alterna. Los que ya autorizaron se
                 abren solos en cualquier aparato; aquí solo quedan los que todavía
                 no han escrito su contraseña (vínculos viejos, o la cambiaron). -->
            <div
              v-if="auth.perfilesPorActivar.length && auth.puedeAgregarPerfil"
              class="border border-blue-200 rounded-xl px-3 py-2.5 space-y-2"
            >
              <p class="text-xs text-gray-600 leading-snug">
                En tu cuenta también alternas con estas personas, pero todavía no están activas.
                Escribe su contraseña una vez y quedan listas en todos tus dispositivos.
              </p>
              <button
                v-for="r in auth.perfilesPorActivar" :key="r.id"
                @click="abrirFormAlt(r)"
                class="w-full flex items-center justify-between gap-2 rounded-lg bg-white border border-blue-200 px-3 py-2 text-sm hover:bg-gray-50 transition-colors"
              >
                <span class="font-medium text-gray-800 truncate">{{ r.nombre }}</span>
                <span class="text-xs text-blue-600 font-semibold flex-shrink-0">Activar aquí →</span>
              </button>
            </div>

            <template v-if="auth.puedeAgregarPerfil">
              <button
                v-if="!mostrarFormAlt"
                @click="abrirFormAlt()"
                class="w-full flex items-center justify-center gap-2 py-2.5 rounded-xl border-2 border-dashed border-blue-300 text-blue-600 text-sm font-semibold hover:bg-gray-50 transition-colors"
              >
                <PlusCircleIcon class="w-5 h-5" />
                {{ auth.tienePerfilAlternativo ? 'Agregar otro perfil' : 'Activar perfil alternativo' }}
              </button>

              <PedirCodigo v-else-if="altPideCodigo" :reto="altPideCodigo.reto" :dias="altPideCodigo.dias" :al-enviar="perfilConCodigo" @volver="altPideCodigo = null" />

              <div v-else class="space-y-3">
                <p class="text-xs text-gray-700 font-medium">Ingresa el correo y contraseña de la otra persona:</p>
                <p class="text-xs text-gray-500">Debe ser un usuario que ya tenga cuenta en SODEGE (creado en el módulo Usuarios).</p>
                <input
                  v-model="altEmail" type="email"
                  placeholder="Correo con el que esa persona inicia sesión"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
                <div class="relative">
                  <input
                    v-model="altPassword" :type="altMostrarPass ? 'text' : 'password'" placeholder="Contraseña"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm pr-10 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                  <button type="button" @click="altMostrarPass = !altMostrarPass" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400">
                    <EyeIcon v-if="!altMostrarPass" class="w-4 h-4" />
                    <EyeSlashIcon v-else class="w-4 h-4" />
                  </button>
                </div>
                <p v-if="altErr" class="text-xs text-red-500">{{ altErr }}</p>
                <div class="flex gap-2">
                  <button @click="cancelarAlt" class="flex-1 py-2 rounded-lg border border-gray-300 text-sm text-gray-600 hover:bg-gray-50 transition-colors">Cancelar</button>
                  <button
                    @click="activarPerfilAlternativo" :disabled="altGuardando"
                    class="flex-1 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
                  >{{ altGuardando ? 'Verificando...' : 'Activar' }}</button>
                </div>
              </div>
            </template>
            <p v-else class="text-xs text-gray-500 text-center">
              Ya están los {{ MAX_PERFILES }} perfiles que caben en un equipo. Quita uno para agregar otro.
            </p>
          </div>
        </template>

        <!-- Seguridad -->
        <template v-else-if="abierta.clave === 'seguridad'">
          <MiSegundoPaso :key="`codigo-${vueltaSesiones}`" />
          <MisSesiones :key="vueltaSesiones" />
          <div class="bg-white rounded-xl shadow-sm p-4 space-y-4">
            <div>
              <p class="text-sm font-semibold text-gray-800">Correo y contraseña</p>
              <p class="text-xs text-gray-500 mt-0.5">Se pide la contraseña actual. Al cambiarlos se cierran tus demás sesiones.</p>
            </div>
            <div v-if="segOk" class="flex items-center gap-2 text-green-600 text-sm border border-green-200 rounded-lg px-3 py-2">
              <CheckCircleIcon class="w-4 h-4 flex-shrink-0" />
              Cambios guardados correctamente.
            </div>

            <div class="space-y-1">
              <label class="block text-xs font-semibold text-gray-600">Contraseña actual <span class="text-red-500">*</span></label>
              <div class="relative">
                <input
                  v-model="segForm.password_actual" :type="mostrarActual ? 'text' : 'password'"
                  placeholder="Tu contraseña actual" autocomplete="current-password"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 pr-10 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  :class="{ 'border-red-400': segFieldErrs.password_actual }"
                />
                <button type="button" @click="mostrarActual = !mostrarActual" class="absolute right-3 top-2.5 text-gray-400 hover:text-gray-600">
                  <EyeSlashIcon v-if="mostrarActual" class="w-4 h-4" />
                  <EyeIcon v-else class="w-4 h-4" />
                </button>
              </div>
              <p v-if="segFieldErrs.password_actual" class="text-xs text-red-500">{{ segFieldErrs.password_actual[0] }}</p>
            </div>

            <hr class="border-gray-100" />
            <p class="text-xs text-gray-500 -mt-1">Llena uno o los dos:</p>

            <div class="space-y-1">
              <label class="block text-xs font-semibold text-gray-600">Nuevo correo electrónico</label>
              <input
                v-model="segForm.email" type="email" placeholder="nuevo@correo.com" autocomplete="email"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                :class="{ 'border-red-400': segFieldErrs.email }"
              />
              <p v-if="segFieldErrs.email" class="text-xs text-red-500">{{ segFieldErrs.email[0] }}</p>
            </div>

            <div class="space-y-1">
              <label class="block text-xs font-semibold text-gray-600">Nueva contraseña</label>
              <div class="relative">
                <input
                  v-model="segForm.password_nuevo" :type="mostrarNuevo ? 'text' : 'password'"
                  placeholder="Mínimo 8 caracteres" autocomplete="new-password"
                  class="w-full rounded-lg border border-gray-300 px-3 py-2 pr-10 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                  :class="{ 'border-red-400': segFieldErrs.password_nuevo }"
                />
                <button type="button" @click="mostrarNuevo = !mostrarNuevo" class="absolute right-3 top-2.5 text-gray-400 hover:text-gray-600">
                  <EyeSlashIcon v-if="mostrarNuevo" class="w-4 h-4" />
                  <EyeIcon v-else class="w-4 h-4" />
                </button>
              </div>
              <p v-if="segFieldErrs.password_nuevo" class="text-xs text-red-500">{{ segFieldErrs.password_nuevo[0] }}</p>
            </div>

            <div v-if="segForm.password_nuevo" class="space-y-1">
              <label class="block text-xs font-semibold text-gray-600">Confirmar nueva contraseña</label>
              <input
                v-model="segForm.password_nuevo_confirmation" :type="mostrarNuevo ? 'text' : 'password'"
                placeholder="Repite la nueva contraseña" autocomplete="new-password"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500"
                :class="{ 'border-red-400': segFieldErrs.password_nuevo_confirmation }"
              />
              <p v-if="segFieldErrs.password_nuevo_confirmation" class="text-xs text-red-500">{{ segFieldErrs.password_nuevo_confirmation[0] }}</p>
            </div>

            <p v-if="segErr" class="text-sm text-red-600 border border-red-200 rounded-lg px-3 py-2">{{ segErr }}</p>

            <button
              @click="guardarCuenta" :disabled="segGuardando || !segForm.password_actual"
              class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 transition-colors"
            >{{ segGuardando ? 'Guardando...' : 'Guardar cambios' }}</button>
          </div>
        </template>
      </section>
    </div>
  </div>
</template>
