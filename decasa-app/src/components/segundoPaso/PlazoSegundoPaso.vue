<script setup>
/**
 * A quien le toca el código y no lo ha activado: durante el plazo se le
 * recuerda una vez al día (con "Después"); vencido, no sigue sin activarlo.
 */
import { computed, ref, onMounted, onUnmounted } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { hoyBogota } from '@/utils/fechas'
import HojaSegundoPaso from './HojaSegundoPaso.vue'

const emit = defineEmits(['salir'])
const auth = useAuthStore()

const llave   = computed(() => `segundoPasoDespues:${auth.usuario?.id}`)
const cerrada = ref(null) // la persona que ya dijo "Después" en esta pantalla
const estado  = computed(() => auth.usuario?.segundo_paso ?? {})
const obligada = computed(() => !!estado.value.vencido)
const recordar = computed(() => estado.value.obligatorio && !estado.value.activo && !obligada.value
  && cerrada.value !== llave.value && localStorage.getItem(llave.value) !== hoyBogota())

// La que se está usando se queda abierta aunque la sesión se refresque: al ir a
// guardar los códigos de respaldo y volver, la app ya sabe que está activado y
// la cerraba con ellos a la vista.
const enUso = ref(null)
const hoja  = computed(() => enUso.value ?? (obligada.value ? 'obligada' : recordar.value ? 'invita' : null))

function despues() {
  enUso.value = null
  try { localStorage.setItem(llave.value, hoyBogota()) } catch { /* se recuerda solo en esta pantalla */ }
  cerrada.value = llave.value
}
// Vencido no había cargado nada de la app: se empieza de nuevo.
const recargar = () => window.location.reload()

// El servidor frenó algo por el plazo antes de que la app se enterara.
const ponerAlDia = () => auth.fetchMe()
onMounted(() => window.addEventListener('falta-segundo-paso', ponerAlDia))
onUnmounted(() => window.removeEventListener('falta-segundo-paso', ponerAlDia))
</script>

<template>
  <HojaSegundoPaso
    v-if="hoja === 'obligada'" obligada :otro-perfil="auth.perfilAlternativo?.nombre ?? ''"
    @empezo="enUso = 'obligada'" @listo="recargar" @salir="emit('salir')" @cambiar-perfil="auth.cambiarPerfil()"
  />
  <HojaSegundoPaso v-else-if="hoja === 'invita'" invita :dias="estado.dias" @empezo="enUso = 'invita'" @cerrar="despues" @listo="despues" />
</template>
