<script setup>
/**
 * El botón "Atrás" de todas las pantallas: siempre arriba a la izquierda, junto
 * al título (usuario, 2026-12-24: a muchos módulos les faltaba).
 *
 * Vuelve a donde estaba la persona. Si no hay a dónde (se abrió desde un aviso
 * o un enlace, o se recargó), va a la lista de esa pantalla o al Inicio: con
 * `router.back()` a secas el botón no hacía nada o se salía de la app.
 *
 * `accion`: cuando la pantalla tiene un paso propio al que volver (el paso
 * anterior de Nueva orden, la lista de rutas), se hace eso en vez de salir.
 */
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ accion: { type: Function, default: null } })

const route  = useRoute()
const router = useRouter()

// De qué lista sale cada pantalla de adentro. Las demás vuelven al Inicio.
const LISTA_DE = {
  'orden-detalle': 'ordenes', 'ordenes-eliminadas': 'ordenes', 'cliente-detalle': 'clientes',
  'usuario-detalle': 'usuarios', 'usuario-crear': 'usuarios', 'cotizacion-detalle': 'cotizaciones',
  'consulta-detalle': 'consultas', 'encargo-trabajador': 'encargos', 'stats-vendedor': 'reportes',
  'factura-orden': 'facturacion-electronica', 'metricas-redes': 'redes',
  'comisiones-ayuda': 'comisiones', 'comisiones-reglas': 'comisiones',
  'carga-trabajo': 'produccion', 'carga-trabajo-ayuda': 'carga-trabajo',
}

function volver() {
  if (props.accion) return props.accion()
  const anterior = window.history.state?.back
  // Recién entrado, lo de atrás es el login: eso no es volver a ningún lado.
  if (anterior && !anterior.startsWith('/login')) return router.back()
  router.replace({ name: LISTA_DE[route.name] ?? 'dashboard' })
}
</script>

<template>
  <button
    type="button" @click="volver"
    class="-ml-1.5 inline-flex min-h-10 shrink-0 items-center gap-1 rounded-lg px-1.5 text-sm font-semibold text-blue-600 transition-colors hover:bg-blue-50"
  >
    <ArrowLeftIcon class="h-5 w-5" aria-hidden="true" />Atrás
  </button>
</template>
