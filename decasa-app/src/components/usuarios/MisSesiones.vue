<script setup>
/**
 * Mis sesiones (Configuración → Seguridad): en qué aparatos está abierta la
 * cuenta, y cerrarla en los que no se usan o no se reconocen. Solo las propias.
 */
import { ref, computed, onMounted } from 'vue'
import { ComputerDesktopIcon, DevicePhoneMobileIcon } from '@heroicons/vue/24/outline'
import api from '@/api'
import AppSpinner from '@/components/common/AppSpinner.vue'
import { confirmar } from '@/composables/useConfirmar'
import { useToast } from '@/composables/useToast'

const toast = useToast()
const datos = ref(null)
const cargando = ref(true)
const error = ref('')
const ocupado = ref(null) // qué se está cerrando: el id, 'todas' o 'cuenta-<id>'

const sesiones = computed(() => datos.value?.sesiones ?? [])
const cuentas = computed(() => datos.value?.cuentas ?? [])
const hayOtras = computed(() => sesiones.value.some(s => !s.actual))

async function cargar() {
  error.value = ''
  try {
    datos.value = (await api.get('/auth/sesiones', { silencioso: true })).data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'No se pudieron cargar tus sesiones.'
  } finally {
    cargando.value = false
  }
}
onMounted(cargar)

const esCelular = (s) => /celular|tablet|iPhone|iPad/i.test(s.aparato ?? '')
const dia = (iso) => new Date(iso).toLocaleDateString('es-CO', { day: 'numeric', month: 'short', timeZone: 'America/Bogota' })

function hace(iso) {
  const min = Math.floor((Date.now() - new Date(iso)) / 60_000)
  // El servidor anota el uso cada 10 minutos: más exacto que esto no se sabe.
  if (min < 15) return 'hace un momento'
  if (min < 60) return `hace ${min} min`
  const h = Math.floor(min / 60)
  if (h < 24) return `hace ${h} h`
  const d = Math.floor(h / 24)
  return d === 1 ? 'hace 1 día' : `hace ${d} días`
}

async function hacer(clave, ruta, listo) {
  ocupado.value = clave
  try {
    await api.delete(ruta)
    toast.success(listo)
    await cargar()
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cerrar. Intenta de nuevo.')
  } finally {
    ocupado.value = null
  }
}

async function cerrar(s) {
  if (!await confirmar(`¿Cerrar la sesión de ${s.aparato ?? 'ese aparato'}? Ahí habrá que volver a entrar y dejan de llegar tus avisos.`, { boton: 'Cerrar sesión', tono: 'peligro' })) return
  hacer(s.id, `/auth/sesiones/${s.id}`, 'Sesión cerrada.')
}

async function cerrarLasDemas() {
  const extra = cuentas.value.length ? ' Las cuentas que hoy te abren la sesión solas también dejan de hacerlo.' : ''
  if (!await confirmar(`¿Cerrar tus demás sesiones? Solo queda abierta la de este aparato.${extra}`, { boton: 'Cerrar las demás', tono: 'peligro' })) return
  hacer('todas', '/auth/sesiones', 'Listo: solo queda abierta esta sesión.')
}

async function quitarCuenta(c) {
  if (!await confirmar(`¿Quitarle el permiso a ${c.nombre}? Para pasar a tu perfil en un aparato nuevo tendrá que pedirte la contraseña.`, { boton: 'Quitar', tono: 'peligro' })) return
  hacer(`cuenta-${c.id}`, `/auth/sesiones/cuentas/${c.id}`, `${c.nombre} ya no abre tu sesión sola.`)
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
    <div>
      <p class="text-sm font-semibold text-gray-800">Mis sesiones</p>
      <p class="text-xs text-gray-500 mt-0.5">
        Dónde está abierta tu cuenta. Si no reconoces un aparato, cierra esa sesión y cambia tu contraseña.
      </p>
    </div>

    <AppSpinner v-if="cargando" />
    <div v-else-if="error" class="text-sm text-red-600 space-y-2">
      <p>{{ error }}</p>
      <button type="button" @click="cargar" class="text-xs font-semibold text-blue-600">Volver a intentar</button>
    </div>

    <template v-else>
      <ul class="divide-y divide-gray-100">
        <li v-for="s in sesiones" :key="s.id" class="flex items-center gap-3 py-3 first:pt-0">
          <component :is="esCelular(s) ? DevicePhoneMobileIcon : ComputerDesktopIcon" class="w-5 h-5 text-gray-500 flex-shrink-0" />
          <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-gray-800 break-words">{{ s.aparato ?? 'Aparato sin identificar' }}</p>
            <p class="text-xs text-gray-500">
              <template v-if="s.actual">Entraste el {{ dia(s.entro) }}</template>
              <template v-else>Usada {{ hace(s.ultimo_uso) }} · entró el {{ dia(s.entro) }}</template>
            </p>
          </div>
          <span v-if="s.actual" class="text-xs font-semibold rounded-full px-2 py-0.5 bg-blue-50 text-blue-700 flex-shrink-0">Este aparato</span>
          <button
            v-else type="button" @click="cerrar(s)" :disabled="ocupado !== null"
            class="text-xs font-semibold text-red-600 px-2 py-1.5 disabled:opacity-50 flex-shrink-0"
          >{{ ocupado === s.id ? 'Cerrando…' : 'Cerrar' }}</button>
        </li>
      </ul>

      <button
        v-if="hayOtras || cuentas.length" type="button" @click="cerrarLasDemas" :disabled="ocupado !== null"
        class="w-full py-2 rounded-lg border border-red-200 text-red-600 text-xs font-semibold disabled:opacity-50"
      >{{ ocupado === 'todas' ? 'Cerrando…' : 'Cerrar las demás sesiones' }}</button>

      <div v-if="cuentas.length" class="border-t border-gray-100 pt-3 space-y-1">
        <p class="text-xs font-semibold text-gray-600">Abren tu sesión sin pedir contraseña</p>
        <p class="text-xs text-gray-500">Porque aceptaste turnarte con ellas en Varios perfiles.</p>
        <div v-for="c in cuentas" :key="c.id" class="flex items-center justify-between gap-3">
          <span class="text-sm text-gray-800 min-w-0 truncate">{{ c.nombre }}</span>
          <button
            type="button" @click="quitarCuenta(c)" :disabled="ocupado !== null"
            class="text-xs font-semibold text-red-600 px-2 py-1.5 disabled:opacity-50 flex-shrink-0"
          >Quitar</button>
        </div>
      </div>

      <p class="text-xs text-gray-500">Una sesión se cierra sola si pasas {{ datos.dias_sin_uso }} días sin usarla.</p>
    </template>
  </div>
</template>
