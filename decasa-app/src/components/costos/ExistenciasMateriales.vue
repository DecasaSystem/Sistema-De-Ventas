<script setup>
/**
 * Existencias de materias primas (Costos → Materiales → Existencias; auditoría ERP, Fase 2,
 * usuario 2026-12-22). Solo los materiales que se marquen llevan existencias. Lo que entra por
 * Compras suma solo; el taller las baja solo según la receta si "Descontar con el taller" está
 * prendido, y siempre se pueden anotar entradas, salidas y conteos a mano.
 */
import { ref, computed, onMounted } from 'vue'
import { PlusIcon, ChevronRightIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { getExistencias, configurarExistencias, definirConsumoAutomatico, getMateriales } from '@/api/materiales'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { confirmar } from '@/composables/useConfirmar'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import MaterialExistencia from './MaterialExistencia.vue'
import { useCostos } from './useCostos'

const auth  = useAuthStore()
const toast = useToast()
const { formatPeso, formatCantidad } = useCostos()

const datos    = ref(null)
const cargando = ref(false)
const filtro   = ref('todos')   // 'todos' | 'bajo'
const abierto  = ref(null)

async function cargar() {
  cargando.value = true
  try {
    const { data } = await getExistencias()
    datos.value = data
  } catch {
    toast.error('No se pudieron cargar las existencias.')
  } finally {
    cargando.value = false
  }
}

const materiales = computed(() => datos.value?.materiales ?? [])
const lista = computed(() => filtro.value === 'bajo' ? materiales.value.filter(m => m.bajo_minimo || m.libre < 0) : materiales.value)
const conFalta = computed(() => materiales.value.filter(m => m.bajo_minimo || m.libre < 0).length)

// ── Lo automático ────────────────────────────────────────────────────────────
const cambiandoAuto = ref(false)
async function cambiarAutomatico() {
  const activo = !datos.value.automatico
  const texto = activo
    ? '¿Descontar con el taller? Desde ahora, al mandar a fabricar se aparta lo que dice la receta de Costos y al terminar la pieza se descuenta. Lo que ya está en el taller no se aparta: descuéntalo a mano.'
    : '¿Dejar de descontar con el taller? Se suelta lo que estaba apartado y desde ahora todo se anota a mano.'
  if (!await confirmar(texto, { boton: activo ? 'Prender' : 'Apagar', tono: 'aviso' })) return
  cambiandoAuto.value = true
  try {
    const { data } = await definirConsumoAutomatico(activo)
    toast.success(activo ? 'Ahora el taller descuenta solo.' : `Apagado. Se soltaron ${data.soltadas} apartados.`)
    cargar()
  } catch (e) {
    toast.error(e?.response?.data?.message || 'No se pudo cambiar.')
  } finally {
    cambiandoAuto.value = false
  }
}

// ── Agregar un material a la lista ───────────────────────────────────────────
const agregando  = ref(false)
const catalogo   = ref([])
const escogido   = ref('')
const guardando  = ref(false)
const cargandoCat = ref(false)

async function abrirAgregar() {
  agregando.value = true
  escogido.value = ''
  catalogo.value = []
  cargandoCat.value = true
  try {
    const { data } = await getMateriales()
    const ya = new Set(materiales.value.map(m => m.id))
    catalogo.value = data.filter(m => !ya.has(m.id)).map(m => ({
      id: m.id, nombre: m.nombre,
      detalle: `${formatPeso(m.precio_unitario)} por ${(m.unidad || 'unidad').toLowerCase()}${Number(m.usos) ? ` · en ${m.usos} ${Number(m.usos) === 1 ? 'receta' : 'recetas'}` : ''}`,
    }))
  } catch {
    toast.error('No se pudo cargar el catálogo de materiales.')
  } finally {
    cargandoCat.value = false
  }
}

async function agregar() {
  if (!escogido.value) return
  guardando.value = true
  try {
    const { data } = await configurarExistencias(escogido.value, { lleva_existencias: true })
    agregando.value = false
    await cargar()
    abierto.value = data   // de una a contar lo que hay
  } catch (e) {
    toast.error(e?.response?.data?.message || 'No se pudo agregar.')
  } finally {
    guardando.value = false
  }
}

onMounted(cargar)
</script>

<template>
  <div class="space-y-3">
    <AppSpinner v-if="cargando && !datos" />

    <template v-else-if="datos">
      <!-- Resumen + lo automático -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="grid grid-cols-3 gap-2 text-center">
          <div>
            <p class="text-xs text-gray-500">Materiales</p>
            <p class="text-lg font-bold text-gray-900 tabular-nums">{{ datos.resumen.materiales }}</p>
          </div>
          <div>
            <p class="text-xs text-gray-500">Valor a costo</p>
            <p class="text-lg font-bold text-gray-900 tabular-nums">{{ formatPeso(datos.resumen.valor) }}</p>
          </div>
          <div>
            <p class="text-xs text-gray-500">Por comprar</p>
            <p :class="['text-lg font-bold tabular-nums', conFalta ? 'text-amber-700' : 'text-gray-900']">{{ conFalta }}</p>
          </div>
        </div>
        <div class="flex items-center justify-between gap-3 border-t border-gray-100 pt-3">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800">Descontar con el taller</p>
            <p class="text-xs text-gray-500">
              {{ datos.automatico
                ? 'Al mandar a fabricar se aparta la receta; al terminar se descuenta.'
                : 'Apagado: las salidas se anotan a mano.' }}
            </p>
          </div>
          <button v-if="auth.isSupervisor" role="switch" :aria-checked="datos.automatico" :disabled="cambiandoAuto"
            aria-label="Descontar con el taller" @click="cambiarAutomatico"
            :class="['relative w-11 h-6 rounded-full shrink-0 transition-colors disabled:opacity-50', datos.automatico ? 'bg-blue-600' : 'bg-gray-300']">
            <span :class="['absolute top-0.5 left-0.5 w-5 h-5 rounded-full bg-white shadow transition-transform', datos.automatico ? 'translate-x-5' : '']" />
          </button>
          <span v-else :class="['px-2 py-0.5 rounded-full text-xs font-semibold shrink-0', datos.automatico ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-600']">
            {{ datos.automatico ? 'Prendido' : 'Apagado' }}
          </span>
        </div>
      </div>

      <div class="flex items-center justify-between gap-2">
        <div v-if="conFalta" class="flex gap-1 bg-gray-100 rounded-lg p-0.5">
          <button @click="filtro = 'todos'"
            :class="['px-2 py-1 rounded-md text-xs font-semibold', filtro === 'todos' ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">Todos</button>
          <button @click="filtro = 'bajo'"
            :class="['px-2 py-1 rounded-md text-xs font-semibold', filtro === 'bajo' ? 'bg-white text-gray-800 shadow-sm' : 'text-gray-500']">Por comprar · {{ conFalta }}</button>
        </div>
        <span v-else class="text-xs text-gray-400">Toca uno para anotar entradas, salidas o un conteo.</span>
        <button @click="abrirAgregar"
          class="flex items-center gap-1 px-3 py-2 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700 shrink-0">
          <PlusIcon class="w-4 h-4" />Agregar
        </button>
      </div>

      <div v-if="!lista.length" class="bg-white rounded-xl shadow-sm px-4 py-8 text-center space-y-1">
        <p class="text-sm font-semibold text-gray-700">Ningún material lleva existencias todavía</p>
        <p class="text-xs text-gray-500">Empieza con los importantes (madera, espuma, herrajes): agrégalos y cuenta lo que hay.</p>
      </div>

      <div v-else class="bg-white rounded-xl shadow-sm divide-y divide-gray-100 overflow-hidden">
        <button v-for="m in lista" :key="m.id" @click="abierto = m"
          class="w-full flex items-center gap-3 px-3 py-3 hover:bg-gray-50 text-left">
          <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-gray-800 truncate">{{ m.nombre }}</p>
            <p class="text-xs text-gray-500 truncate">
              {{ formatCantidad(m.existencia) }} en bodega<template v-if="m.apartado > 0"> · {{ formatCantidad(m.apartado) }} apartado</template>
            </p>
          </div>
          <div class="text-right flex-shrink-0">
            <p :class="['text-sm font-semibold tabular-nums', m.libre < 0 ? 'text-red-600' : m.bajo_minimo ? 'text-amber-700' : 'text-gray-900']">
              {{ formatCantidad(m.libre) }}
            </p>
            <p class="text-xs text-gray-400">libre</p>
          </div>
          <span v-if="m.libre < 0 || m.bajo_minimo"
            :class="['px-2 py-0.5 rounded-full text-xs font-semibold shrink-0', m.libre < 0 ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800']">
            {{ m.libre < 0 ? 'Falta' : 'Bajo' }}
          </span>
          <ChevronRightIcon class="w-4 h-4 text-gray-300 flex-shrink-0" />
        </button>
      </div>
    </template>
  </div>

  <MaterialExistencia v-if="abierto" :material="abierto" @cerrar="abierto = null" @cambio="cargar" />

  <!-- Agregar un material del catálogo -->
  <Teleport to="body">
    <div v-if="agregando" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/40" @click.self="agregando = false">
      <div role="dialog" aria-modal="true" class="bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl max-h-[90vh] flex flex-col">
        <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200 shrink-0">
          <h3 class="text-base font-bold text-gray-800">Llevar existencias de…</h3>
          <button @click="agregando = false" class="text-gray-400 hover:text-gray-600 p-1" aria-label="Cerrar"><XMarkIcon class="w-5 h-5" /></button>
        </div>
        <div class="overflow-y-auto flex-1 px-5 py-4 space-y-3">
          <p class="text-xs text-gray-500">Escoge un material del catálogo de Costos. Arranca en 0: después anota lo que hay con un conteo.</p>
          <IconoS v-if="cargandoCat" class="w-6 h-6 mx-auto" />
          <p v-else-if="!catalogo.length" class="text-sm text-gray-400 text-center py-4">Todos los materiales ya llevan existencias.</p>
          <ListaEscoger v-else v-model="escogido" :opciones="catalogo" etiqueta="Material" placeholder="Buscar material…" />
        </div>
        <div class="px-5 py-3 border-t border-gray-200 shrink-0">
          <button @click="agregar" :disabled="!escogido || guardando"
            class="w-full py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 disabled:opacity-50 flex items-center justify-center gap-2">
            <IconoS v-if="guardando" class="w-4 h-4" />Agregar
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
