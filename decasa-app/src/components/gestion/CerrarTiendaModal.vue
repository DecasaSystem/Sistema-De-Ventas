<script setup>
/**
 * Gestión → Tiendas → Cerrar tienda.
 *
 * Usuario, 2026-12-14: al cerrar Circunvalar todo se hizo a mano (el traslado
 * de Génesis, el stock, las órdenes). Esta hoja muestra lo que queda en la
 * tienda y la cierra pasando a su gente a otra:
 *   - cada persona se pasa como en Trabajadores (queda trasladada en
 *     Bonificaciones desde hoy, en el equipo nuevo desde el mes siguiente);
 *   - el stock se manda ANTES con el Traslado de siempre (alguien lo recibe y
 *     queda el historial); cerrada, la tienda ya no sale como origen;
 *   - las órdenes abiertas siguen siendo de esta tienda y se entregan normal.
 */
import { ref, computed, watch } from 'vue'
import { useRouter } from 'vue-router'
import api from '@/api'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import IconoS from '@/components/common/IconoS.vue'
import { XMarkIcon, BuildingStorefrontIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ tienda: { type: Object, default: null } })
const emit  = defineEmits(['close', 'cerrada'])
const toast = useToast()
const router = useRouter()

const datos    = ref(null)
const cargando = ref(false)
const destinoDe = ref({})     // usuario_id → tienda_id ('' = se queda sin cambiar)
const todosA    = ref('')
const cerrando  = ref(false)

watch(() => props.tienda?.id, async (id) => {
  datos.value = null
  destinoDe.value = {}
  todosA.value = ''
  if (!id) return
  cargando.value = true
  try {
    const { data } = await api.get(`/tiendas/${id}/cierre`)
    datos.value = data
    destinoDe.value = Object.fromEntries(data.personas.map(p => [p.id, '']))
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo ver lo que queda en la tienda.')
    emit('close')
  } finally {
    cargando.value = false
  }
}, { immediate: true })

watch(todosA, (t) => {
  if (!t || !datos.value) return
  for (const p of datos.value.personas) destinoDe.value[p.id] = t
})

const sinDestino = computed(() => (datos.value?.personas ?? []).filter(p => !destinoDe.value[p.id]))

function mandarStock() {
  emit('close')
  router.push({ path: '/surtir', query: { tab: 'traslado', origen: props.tienda.id } })
}

async function cerrar() {
  const d = datos.value
  const partes = []
  if (sinDestino.value.length) partes.push(`${sinDestino.value.length} persona(s) se quedan con la tienda cerrada.`)
  if (d.inventario.libres) partes.push(`Quedan ${d.inventario.libres} unidad(es) libres de stock que ya no se podrán trasladar desde aquí.`)
  if (d.ordenes_abiertas.cuantas) partes.push(`Las ${d.ordenes_abiertas.cuantas} órdenes abiertas siguen siendo de esta tienda.`)
  if (!await confirmar(`¿Cerrar ${props.tienda.nombre}? ${partes.join(' ')} Se puede reactivar después.`, {
    boton: 'Cerrar tienda', tono: 'aviso',
  })) return

  cerrando.value = true
  try {
    const personas = d.personas.filter(p => destinoDe.value[p.id])
      .map(p => ({ usuario_id: p.id, tienda_id: Number(destinoDe.value[p.id]) }))
    const { data } = await api.post(`/tiendas/${props.tienda.id}/cerrar`, { personas })
    toast.success(data.movidas.length
      ? `${props.tienda.nombre} quedó cerrada y ${data.movidas.length} persona(s) pasaron a su nueva tienda.`
      : `${props.tienda.nombre} quedó cerrada.`)
    emit('cerrada')
  } catch (e) {
    toast.error(e.response?.data?.message ?? 'No se pudo cerrar la tienda.')
  } finally {
    cerrando.value = false
  }
}

const select = 'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-blue-500'
</script>

<template>
  <Teleport to="body">
    <div v-if="tienda" class="fixed inset-0 bg-black/40 z-50 flex items-end sm:items-center justify-center" @click.self="emit('close')">
      <div class="bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-md max-h-[92vh] overflow-y-auto shadow-2xl">
        <div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-gray-100 sticky top-0 bg-white rounded-t-2xl">
          <div class="flex items-center gap-2.5 min-w-0">
            <div class="w-9 h-9 rounded-xl bg-amber-50 flex items-center justify-center shrink-0">
              <BuildingStorefrontIcon class="w-5 h-5 text-amber-600" />
            </div>
            <p class="font-semibold text-gray-800 truncate">Cerrar {{ tienda.nombre }}</p>
          </div>
          <button @click="emit('close')" class="w-8 h-8 rounded-full flex items-center justify-center text-gray-400 hover:text-gray-600 hover:bg-gray-100" aria-label="Cerrar">
            <XMarkIcon class="w-5 h-5" />
          </button>
        </div>

        <div v-if="cargando || !datos" class="flex justify-center py-12"><IconoS class="w-8 h-8 text-blue-500" /></div>

        <div v-else class="p-5 space-y-5">
          <!-- 1. Gente -->
          <section class="space-y-2">
            <p class="text-sm font-bold text-gray-800">1. ¿A dónde pasa su gente?</p>
            <p v-if="!datos.personas.length" class="text-xs text-gray-400">Nadie tiene esta tienda asignada.</p>
            <template v-else>
              <p class="text-xs text-gray-500">
                Queda trasladada en Bonificaciones desde hoy, igual que al cambiarle la tienda en Trabajadores.
              </p>
              <select v-if="datos.personas.length > 1" v-model="todosA" :class="select">
                <option value="">Pasar a todos a…</option>
                <option v-for="t in datos.destinos" :key="t.id" :value="t.id">{{ t.nombre }}</option>
              </select>
              <div v-for="p in datos.personas" :key="p.id" class="rounded-lg border border-gray-200 p-3 space-y-1.5">
                <p class="text-sm font-semibold text-gray-800">{{ p.nombre }} <span class="text-xs font-normal text-gray-400">{{ p.rol }}</span></p>
                <select v-model="destinoDe[p.id]" :class="select">
                  <option value="">Dejarla así (la cambio después)</option>
                  <option v-for="t in datos.destinos" :key="t.id" :value="t.id">{{ t.nombre }}</option>
                </select>
              </div>
            </template>
          </section>

          <!-- 2. Stock -->
          <section class="space-y-2">
            <p class="text-sm font-bold text-gray-800">2. El stock</p>
            <p v-if="!datos.inventario.libres && !datos.inventario.apartadas" class="text-xs text-gray-400">No tiene stock.</p>
            <template v-else>
              <p class="text-xs text-gray-600">
                <span class="font-semibold">{{ datos.inventario.libres }}</span> unidad(es) libres en {{ datos.inventario.productos }} producto(s)
                <template v-if="datos.inventario.apartadas"> · {{ datos.inventario.apartadas }} apartada(s) para órdenes (salen de aquí al entregarse)</template>.
              </p>
              <button
                v-if="datos.inventario.libres" type="button" @click="mandarStock"
                class="w-full rounded-lg border border-blue-600 text-blue-600 py-2 text-sm font-semibold hover:bg-blue-50"
              >Trasladar el stock antes de cerrar</button>
              <p v-if="datos.inventario.libres" class="text-[11px] text-gray-400">
                Abre Traslado con esta tienda como origen. Después vuelve aquí a cerrarla.
              </p>
            </template>
          </section>

          <!-- 3. Órdenes -->
          <section class="space-y-2">
            <p class="text-sm font-bold text-gray-800">3. Órdenes abiertas</p>
            <p v-if="!datos.ordenes_abiertas.cuantas" class="text-xs text-gray-400">No tiene órdenes abiertas.</p>
            <template v-else>
              <p class="text-xs text-gray-600">
                {{ datos.ordenes_abiertas.cuantas }} siguen siendo de esta tienda (las ventas de la tienda son de la tienda) y se entregan normal.
              </p>
              <div class="flex flex-wrap gap-1.5">
                <RouterLink
                  v-for="o in datos.ordenes_abiertas.lista" :key="o.id" :to="`/ordenes/${o.id}`" @click="emit('close')"
                  class="px-2.5 py-1 rounded-full bg-gray-100 text-xs font-semibold text-gray-700 hover:bg-gray-200"
                >{{ o.referencia }}<span class="font-normal text-gray-500"> · {{ o.cliente }}</span></RouterLink>
              </div>
            </template>
          </section>

          <button
            type="button" :disabled="cerrando" @click="cerrar"
            class="w-full bg-amber-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-amber-700 disabled:opacity-50 flex items-center justify-center gap-2"
          >
            <IconoS v-if="cerrando" class="w-4 h-4" />
            {{ cerrando ? 'Cerrando…' : 'Cerrar la tienda' }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
