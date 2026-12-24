<script setup>
/**
 * ¿Quién hace cada paso? (2026-12-22, programación de producción)
 *
 * Debajo de los pasos escogidos en Producir: por cada paso, las personas que lo
 * van a hacer. Opcional. Salen primero los encargados de ese proceso (los de
 * Procesos → Encargados) y, con "Ver todos", el resto del taller: ahí adentro
 * ayuda quien esté libre. Al arrancar la pieza quedan apuntados en el paso, como
 * con "Asignar" del tablero, y al cerrar el paso vienen puestos.
 *
 * v-model: { clave_del_paso: [usuario_id, …] }
 */
import { ref, computed, watch } from 'vue'
import { XMarkIcon, MagnifyingGlassIcon, UserPlusIcon } from '@heroicons/vue/24/outline'
import { getTrabajadoresTaller } from '@/api/produccion'

const props = defineProps({
  modelValue: { type: Object, default: () => ({}) },
  pasos:      { type: Array, default: () => [] },   // [{ tipo_proceso, orden }]
  nombrePaso: { type: Function, default: (c) => c },
})
const emit = defineEmits(['update:modelValue'])

// Una lista por proceso (cambia solo quién sale "del proceso"); se guardan
// entre aperturas para no pedirla cada vez.
const listas = ref({})   // clave → [{ id, nombre, rol, del_proceso, calidad_promedio }]
const cargando = ref({})
const abierto = ref(null)   // clave del paso cuya lista está abierta
const verTodos = ref(false)
const busqueda = ref('')

async function cargar(clave) {
  if (listas.value[clave] || cargando.value[clave]) return
  cargando.value = { ...cargando.value, [clave]: true }
  try {
    const { data } = await getTrabajadoresTaller(clave, 'normal')
    listas.value = { ...listas.value, [clave]: data ?? [] }
  } catch {
    listas.value = { ...listas.value, [clave]: [] }
  } finally {
    cargando.value = { ...cargando.value, [clave]: false }
  }
}

// Los nombres de los ya escogidos (vienen como ids) salen de cualquier lista.
const nombres = computed(() => {
  const m = {}
  for (const l of Object.values(listas.value)) for (const u of l) m[u.id] = u.nombre
  return m
})

const pasosOrdenados = computed(() => [...props.pasos].sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0)))

// Con algo ya escogido, se cargan las listas para poder mostrar los nombres.
watch(() => [props.pasos.map(p => p.tipo_proceso).join(','), Object.keys(props.modelValue ?? {}).join(',')], () => {
  for (const p of props.pasos) if ((props.modelValue?.[p.tipo_proceso] ?? []).length) cargar(p.tipo_proceso)
}, { immediate: true })

function deEste(clave) { return props.modelValue?.[clave] ?? [] }

function alternar(clave, id) {
  const ya = deEste(clave)
  const nuevo = ya.includes(id) ? ya.filter(x => x !== id) : [...ya, id]
  const todo = { ...(props.modelValue ?? {}) }
  if (nuevo.length) todo[clave] = nuevo
  else delete todo[clave]
  emit('update:modelValue', todo)
}

function abrir(clave) {
  if (abierto.value === clave) { abierto.value = null; return }
  abierto.value = clave
  verTodos.value = false
  busqueda.value = ''
  cargar(clave)
}

const sinTildes = (s) => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

const opciones = computed(() => {
  const clave = abierto.value
  if (!clave) return { delProceso: [], otros: [] }
  const q = sinTildes(busqueda.value.trim())
  const lista = (listas.value[clave] ?? []).filter(u => !q || sinTildes(u.nombre).includes(q))
  return {
    delProceso: lista.filter(u => u.del_proceso),
    otros: lista.filter(u => !u.del_proceso),
  }
})
</script>

<template>
  <div v-if="pasos.length" class="rejilla">
    <p class="col-span-full text-sm font-semibold text-gray-800">
      ¿Quién lo hace? <span class="text-gray-400 font-normal">(opcional)</span>
    </p>
    <div v-for="p in pasosOrdenados" :key="p.tipo_proceso" class="rounded-xl border border-gray-200 bg-white p-2.5 space-y-2">
      <div class="flex items-center gap-2 flex-wrap">
        <span class="text-xs font-semibold text-gray-700 min-w-0">{{ p.orden }}. {{ nombrePaso(p.tipo_proceso) }}</span>
        <span
          v-for="id in deEste(p.tipo_proceso)" :key="id"
          class="inline-flex items-center gap-1 rounded-full bg-blue-50 text-blue-700 px-2 py-0.5 text-xs font-semibold"
        >
          {{ nombres[id] ?? '…' }}
          <button type="button" class="text-blue-400 hover:text-blue-700" :aria-label="`Quitar a ${nombres[id] ?? ''}`" @click="alternar(p.tipo_proceso, id)">
            <XMarkIcon class="w-3.5 h-3.5" />
          </button>
        </span>
        <button
          type="button"
          class="ml-auto inline-flex items-center gap-1 text-xs font-semibold text-blue-600 hover:text-blue-800"
          @click="abrir(p.tipo_proceso)"
        >
          <UserPlusIcon class="w-4 h-4" />
          {{ abierto === p.tipo_proceso ? 'Listo' : (deEste(p.tipo_proceso).length ? 'Cambiar' : 'Asignar') }}
        </button>
      </div>

      <!-- La lista va dentro de la hoja, no flotando (MEMORY: listas en el flujo). -->
      <div v-if="abierto === p.tipo_proceso" class="space-y-1.5">
        <div v-if="(listas[p.tipo_proceso]?.length ?? 0) > 8" class="relative">
          <MagnifyingGlassIcon class="absolute left-2.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
          <input v-model="busqueda" placeholder="Buscar persona…"
            class="w-full rounded-lg border border-gray-300 pl-8 pr-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
        </div>
        <p v-if="cargando[p.tipo_proceso]" class="text-xs text-gray-400">Cargando el taller…</p>
        <template v-else>
          <p v-if="!opciones.delProceso.length && !opciones.otros.length" class="text-xs text-gray-500">
            No hay nadie del taller con ese nombre. Las personas salen si en su ficha tienen "Apto para producción".
          </p>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="u in opciones.delProceso" :key="u.id" type="button" @click="alternar(p.tipo_proceso, u.id)"
              :class="['px-2.5 py-1 rounded-full text-xs font-semibold border',
                deEste(p.tipo_proceso).includes(u.id) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white border-gray-300 text-gray-700']"
            >
              {{ u.nombre }}
            </button>
          </div>
          <template v-if="opciones.otros.length">
            <button v-if="!verTodos && !busqueda" type="button" class="text-xs font-medium text-gray-500 hover:text-gray-700" @click="verTodos = true">
              {{ opciones.delProceso.length ? 'Ver todos' : 'Ver el taller' }} ({{ opciones.otros.length }})
            </button>
            <div v-else class="space-y-1">
              <p v-if="opciones.delProceso.length" class="text-[11px] text-gray-400">Otros del taller</p>
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="u in opciones.otros" :key="u.id" type="button" @click="alternar(p.tipo_proceso, u.id)"
                  :class="['px-2.5 py-1 rounded-full text-xs font-medium border',
                    deEste(p.tipo_proceso).includes(u.id) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white border-gray-200 text-gray-600']"
                >
                  {{ u.nombre }}
                </button>
              </div>
            </div>
          </template>
        </template>
      </div>
    </div>
  </div>
</template>
