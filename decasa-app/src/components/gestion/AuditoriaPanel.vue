<script setup>
/**
 * Gestión → Auditoría: la bitácora general (auditoría ERP 2026-12-21).
 *
 * Cada creación, cambio y borrado de órdenes, productos de la orden, pagos,
 * clientes, catálogo, precios, promociones, materiales, trabajadores, roles,
 * tiendas, metas, gastos, sueldos, nómina y caja: quién, cuándo, desde dónde y
 * el valor de antes y de después. Solo lectura; la ve el super admin (o los
 * supervisores mientras nadie es super admin: lo decide el servidor).
 */
import { ref, reactive, onMounted, computed } from 'vue'
import { getAuditoria } from '@/api/auditoria'
import { pesos } from '@/utils/pesos'
import AppSpinner from '@/components/common/AppSpinner.vue'
import IconoS from '@/components/common/IconoS.vue'
import { ShieldCheckIcon, ChevronDownIcon, ChevronUpIcon } from '@heroicons/vue/24/outline'

const filas      = ref([])
const modelos    = ref({})
const hayMas     = ref(false)
const cargando   = ref(true)
const cargandoMas = ref(false)
const sinPermiso = ref('')
const error      = ref('')
const abiertos   = reactive(new Set())

const filtros = reactive({ modelo: '', registro_id: '', campo: '', accion: '', desde: '', hasta: '' })

const ACCIONES = [
  { valor: '',            label: 'Todo' },
  { valor: 'creado',      label: 'Creó' },
  { valor: 'actualizado', label: 'Cambió' },
  { valor: 'eliminado',   label: 'Borró' },
]

const TONO = {
  creado:      'bg-green-100 text-green-700',
  actualizado: 'bg-blue-100 text-blue-700',
  eliminado:   'bg-red-100 text-red-700',
}
const VERBO = { creado: 'Creó', actualizado: 'Cambió', eliminado: 'Borró' }

function params(extra = {}) {
  const p = {}
  for (const [k, v] of Object.entries(filtros)) if (String(v ?? '').trim() !== '') p[k] = String(v).trim()
  return { ...p, ...extra }
}

async function cargar() {
  cargando.value = true
  error.value = ''
  abiertos.clear()
  try {
    const { data } = await getAuditoria(params())
    filas.value   = data.data
    hayMas.value  = data.hay_mas
    modelos.value = data.modelos ?? {}
  } catch (e) {
    if (e.response?.status === 403) sinPermiso.value = e.response.data?.message || 'No tienes acceso a la bitácora.'
    else error.value = e.response?.data?.message || 'No se pudo cargar la bitácora.'
  } finally {
    cargando.value = false
  }
}

async function verMas() {
  if (!filas.value.length) return
  cargandoMas.value = true
  try {
    const { data } = await getAuditoria(params({ antes_de: filas.value[filas.value.length - 1].id }))
    filas.value  = [...filas.value, ...data.data]
    hayMas.value = data.hay_mas
  } catch (e) {
    error.value = e.response?.data?.message || 'No se pudieron cargar más.'
  } finally {
    cargandoMas.value = false
  }
}

function limpiar() {
  Object.assign(filtros, { modelo: '', registro_id: '', campo: '', accion: '', desde: '', hasta: '' })
  cargar()
}

const hayFiltros = computed(() => Object.values(filtros).some(v => String(v ?? '').trim() !== ''))

// "valor_total" → "Valor total"
function nombreCampo(c) {
  const s = String(c).replace(/_id$/, '').replace(/_/g, ' ')
  return s.charAt(0).toUpperCase() + s.slice(1)
}

// Los campos de plata se ven en pesos ("$ 250.000"), no como "250000.00".
const ES_PLATA = /(monto|precio|valor|total|saldo|costo|descuento|anticipo|abono|flete|sueldo|salario)/
function valor(v, campo = '') {
  if (v === null || v === undefined || v === '') return 'vacío'
  if (ES_PLATA.test(campo) && !/(_id|_pct|porcentaje)$/.test(campo) && v !== '' && !isNaN(Number(v))) return pesos(v)
  return String(v)
}

const fmtFecha = new Intl.DateTimeFormat('es-CO', {
  timeZone: 'America/Bogota', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit',
})
const fecha = (iso) => iso ? fmtFecha.format(new Date(iso)) : ''

// Al crear o borrar el registro viene entero: se muestra cerrado.
const MOSTRAR_SIN_ABRIR = 4
function campos(f) {
  const todos = Object.entries(f.cambios ?? {})
  if (f.accion === 'actualizado' || abiertos.has(f.id)) return todos
  return todos.slice(0, MOSTRAR_SIN_ABRIR)
}
function alternar(id) { abiertos.has(id) ? abiertos.delete(id) : abiertos.add(id) }

onMounted(cargar)
</script>

<template>
  <div class="space-y-4">
    <div class="bg-white rounded-xl shadow-sm p-4">
      <div class="flex items-start gap-3">
        <ShieldCheckIcon class="w-5 h-5 text-blue-600 shrink-0 mt-0.5" />
        <div>
          <h2 class="text-sm font-bold text-gray-800">Bitácora de auditoría</h2>
          <p class="text-xs text-gray-500 mt-0.5">
            Quién creó, cambió o borró qué, y el valor de antes y de después. Cubre órdenes, pagos,
            clientes, catálogo y precios, promociones, materiales, trabajadores, roles, tiendas,
            metas, gastos, nómina y caja. No se puede editar.
          </p>
        </div>
      </div>
    </div>

    <div v-if="sinPermiso" class="bg-white rounded-xl shadow-sm p-4 text-sm text-gray-600">
      {{ sinPermiso }}
    </div>

    <template v-else>
      <!-- Filtros -->
      <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
        <div class="grid grid-cols-2 gap-2">
          <label class="col-span-2 text-xs font-semibold text-gray-600">
            Qué
            <select v-model="filtros.modelo" @change="cargar"
              class="mt-1 w-full border border-gray-200 rounded-lg px-2 py-2 text-sm bg-white">
              <option value="">Todo</option>
              <option v-for="(nombre, clave) in modelos" :key="clave" :value="clave">{{ nombre }}</option>
            </select>
          </label>
          <label class="text-xs font-semibold text-gray-600">
            N.º interno
            <input v-model="filtros.registro_id" inputmode="numeric" placeholder="Ej. 1250" @keyup.enter="cargar"
              class="mt-1 w-full border border-gray-200 rounded-lg px-2 py-2 text-sm" />
          </label>
          <label class="text-xs font-semibold text-gray-600">
            Campo
            <input v-model="filtros.campo" placeholder="Ej. precio" @keyup.enter="cargar"
              class="mt-1 w-full border border-gray-200 rounded-lg px-2 py-2 text-sm" />
          </label>
          <label class="text-xs font-semibold text-gray-600">
            Desde
            <input v-model="filtros.desde" type="date" @change="cargar"
              class="mt-1 w-full border border-gray-200 rounded-lg px-2 py-2 text-sm" />
          </label>
          <label class="text-xs font-semibold text-gray-600">
            Hasta
            <input v-model="filtros.hasta" type="date" @change="cargar"
              class="mt-1 w-full border border-gray-200 rounded-lg px-2 py-2 text-sm" />
          </label>
        </div>

        <div class="flex gap-1 bg-gray-100 rounded-xl p-1">
          <button v-for="a in ACCIONES" :key="a.valor" type="button"
            @click="filtros.accion = a.valor; cargar()"
            :class="['flex-1 text-xs font-semibold rounded-lg py-1.5',
              filtros.accion === a.valor ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500']">
            {{ a.label }}
          </button>
        </div>

        <div class="flex gap-2">
          <button type="button" @click="cargar"
            class="flex-1 bg-blue-600 text-white rounded-lg text-xs font-semibold py-2">
            Buscar
          </button>
          <button v-if="hayFiltros" type="button" @click="limpiar"
            class="px-3 rounded-lg text-xs font-semibold text-gray-600 bg-gray-100">
            Limpiar
          </button>
        </div>
        <p class="text-xs text-gray-400">
          El N.º interno es el de la base (el de la dirección de la orden), no el consecutivo impreso.
        </p>
      </div>

      <AppSpinner v-if="cargando" />

      <p v-else-if="error" class="text-sm text-red-600 text-center">{{ error }}</p>

      <p v-else-if="!filas.length" class="text-sm text-gray-500 text-center py-6">
        No hay cambios anotados con esos filtros.
      </p>

      <ul v-else class="space-y-2">
        <li v-for="f in filas" :key="f.id" class="bg-white rounded-xl shadow-sm p-3">
          <div class="flex items-center gap-2 flex-wrap">
            <span :class="['rounded-full text-xs font-semibold px-2 py-0.5', TONO[f.accion]]">{{ VERBO[f.accion] }}</span>
            <span class="text-sm font-semibold text-gray-800">{{ f.modelo_nombre }} #{{ f.registro_id }}</span>
            <span v-if="f.origen !== 'web'" class="rounded-full text-xs font-semibold px-2 py-0.5 bg-gray-100 text-gray-600">
              {{ f.origen === 'cola' ? 'Automático' : 'Sistema' }}
            </span>
          </div>
          <p class="text-xs text-gray-500 mt-1">
            {{ f.usuario_nombre || 'Sin usuario (tarea automática)' }} · {{ fecha(f.fecha) }}
          </p>

          <dl class="mt-2 space-y-1">
            <div v-for="[campo, par] in campos(f)" :key="campo" class="text-xs flex flex-wrap gap-x-1">
              <dt class="font-semibold text-gray-600">{{ nombreCampo(campo) }}:</dt>
              <dd v-if="f.accion === 'actualizado'" class="min-w-0 break-words">
                <span class="text-red-600 line-through">{{ valor(par[0], campo) }}</span>
                <span class="text-gray-400"> → </span>
                <span class="text-green-700">{{ valor(par[1], campo) }}</span>
              </dd>
              <dd v-else class="min-w-0 break-words text-gray-700">{{ valor(f.accion === 'eliminado' ? par[0] : par[1], campo) }}</dd>
            </div>
          </dl>

          <button v-if="f.accion !== 'actualizado' && Object.keys(f.cambios ?? {}).length > MOSTRAR_SIN_ABRIR"
            type="button" @click="alternar(f.id)"
            class="mt-1 text-xs font-semibold text-blue-600 flex items-center gap-1">
            <template v-if="abiertos.has(f.id)">Ver menos <ChevronUpIcon class="w-3 h-3" /></template>
            <template v-else>Ver todo ({{ Object.keys(f.cambios).length }}) <ChevronDownIcon class="w-3 h-3" /></template>
          </button>
        </li>
      </ul>

      <button v-if="hayMas && !cargando" type="button" @click="verMas" :disabled="cargandoMas"
        class="w-full bg-white rounded-xl shadow-sm py-2 text-xs font-semibold text-blue-600 flex items-center justify-center gap-2">
        <IconoS v-if="cargandoMas" class="w-4 h-4" />
        {{ cargandoMas ? 'Cargando…' : 'Ver más' }}
      </button>
    </template>
  </div>
</template>
