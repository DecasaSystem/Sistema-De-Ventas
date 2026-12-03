<script setup>
/**
 * La lista de un resumen del día dentro de la campana ("5 órdenes atrasadas").
 *
 * Pedido del usuario (2026-12-03): un solo aviso al día y adentro la lista de
 * las órdenes; cada una se despliega para ver la información y se puede ir a
 * la orden. Lo de una misma orden va junto (dos productos atrasados de la
 * #4401 son una fila). Lo que no es de una orden (rutas, citas) va suelto.
 *
 * Un resumen que llegó en vivo o por el push viene sin la lista (no cabe en
 * el mensaje): se pide aquí al desplegarlo.
 */
import { ref, computed, onMounted } from 'vue'
import { notificacionesApi } from '@/api/notificaciones'
import IconoS from '@/components/common/IconoS.vue'
import { ChevronDownIcon, ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  n:       { type: Object, required: true },
  destino: { type: Function, required: true },   // destinoNotificacion de App.vue
})
const emit = defineEmits(['ir'])

const cargando = ref(false)
const error    = ref('')
const abierta  = ref(null)

const items = computed(() => props.n.datos?.items ?? [])

onMounted(async () => {
  if (props.n.datos?.items) return
  cargando.value = true
  try {
    const { data } = await notificacionesApi.obtener(props.n.id)
    // Se guarda en el aviso mismo: al volver a abrirlo ya no se pide.
    props.n.datos = data.datos
  } catch {
    error.value = 'No se pudo cargar la lista. Intenta otra vez.'
  } finally {
    cargando.value = false
  }
})

const grupos = computed(() => {
  const porClave = new Map()
  items.value.forEach((it, i) => {
    const d = it.datos ?? {}
    const clave = d.orden_id ? `o${d.orden_id}` : `i${i}`
    if (!porClave.has(clave)) porClave.set(clave, { clave, items: [] })
    porClave.get(clave).items.push(it)
  })
  return [...porClave.values()].map(g => {
    const d = g.items[0].datos ?? {}
    const dias = Math.max(0, ...g.items.map(it => Number(it.datos?.dias ?? it.datos?.dias_restantes ?? 0)))
    return {
      ...g,
      ref:      d.orden_ref ?? null,
      cliente:  d.cliente ?? null,
      titulo:   d.orden_ref ? [d.orden_ref, d.cliente].filter(Boolean).join(' · ') : g.items[0].titulo,
      linea:    d.orden_ref
        ? (g.items.length > 1 ? `${g.items.length} productos` : (d.producto ?? g.items[0].mensaje))
        : g.items[0].mensaje,
      dias,
      destino:  props.destino(g.items[0].tipo, d),
    }
  })
})

function fecha(f) {
  if (!f) return ''
  const [a, m, d] = String(f).slice(0, 10).split('-').map(Number)
  if (!a) return ''
  return new Date(a, m - 1, d).toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })
}

function textoDias(it) {
  const d = it.datos ?? {}
  if (d.dias_restantes != null) return d.dias_restantes === 0 ? 'vence hoy' : `vence en ${d.dias_restantes} día(s)`
  if (d.dias != null && d.dias > 0) return `${d.dias} día(s) de retraso`
  return ''
}
</script>

<template>
  <div class="px-3 pb-3">
    <div v-if="cargando" class="flex justify-center py-3"><IconoS class="w-5 h-5 text-blue-500" /></div>
    <p v-else-if="error" class="text-xs text-red-600 px-1">{{ error }}</p>
    <div v-else class="rounded-lg border border-gray-100 divide-y divide-gray-100 bg-white">
      <div v-for="g in grupos" :key="g.clave">
        <button
          type="button"
          @click.stop="abierta = abierta === g.clave ? null : g.clave"
          class="w-full flex items-center gap-2 px-3 py-2 text-left"
        >
          <div class="flex-1 min-w-0">
            <p class="text-xs font-semibold text-gray-800 truncate">{{ g.titulo }}</p>
            <p class="text-xs text-gray-500 truncate">{{ g.linea }}</p>
          </div>
          <span
            v-if="g.dias > 0 && g.items[0].datos?.dias != null"
            class="text-xs font-semibold rounded-full px-2 py-0.5 bg-gray-100 text-red-600 flex-shrink-0"
          >{{ g.dias }} d</span>
          <ChevronDownIcon :class="['w-4 h-4 text-gray-400 flex-shrink-0 transition-transform', abierta === g.clave ? 'rotate-180' : '']" />
        </button>

        <div v-if="abierta === g.clave" class="px-3 pb-3 space-y-2">
          <div v-for="(it, i) in g.items" :key="i" class="text-xs text-gray-600 space-y-0.5">
            <p class="text-gray-800 font-medium break-words">{{ it.datos?.producto ?? it.titulo }}</p>
            <p v-if="!it.datos?.producto" class="break-words">{{ it.mensaje }}</p>
            <p v-if="textoDias(it)" class="text-red-600">{{ textoDias(it) }}</p>
            <p v-if="it.datos?.fecha" class="text-gray-500">Fecha prometida: {{ fecha(it.datos.fecha) }}</p>
            <p v-if="it.datos?.conductor" class="text-gray-500">Conductor: {{ it.datos.conductor }}</p>
          </div>
          <!-- Quién la vendió y dónde: una vez por orden -->
          <p v-if="g.items[0].datos?.vendedor || g.items[0].datos?.tienda" class="text-xs text-gray-500">
            {{ [g.items[0].datos?.vendedor, g.items[0].datos?.tienda].filter(Boolean).join(' · ') }}
          </p>
          <button
            v-if="g.destino"
            type="button"
            @click.stop="emit('ir', g.destino)"
            class="inline-flex items-center gap-1 bg-blue-600 text-white rounded-lg text-xs font-semibold px-3 py-1.5"
          >
            <ArrowTopRightOnSquareIcon class="w-3.5 h-3.5" />
            {{ g.ref ? 'Ir a la orden' : 'Abrir' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
