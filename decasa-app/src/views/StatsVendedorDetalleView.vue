<script setup>
// Las cifras de comisión de los textos salen de las reglas (Comisiones → Reglas).
import { useReglasComision } from '@/composables/useReglasComision'
import { partePagada, laParte } from '@/utils/reglasComision'
const reglasCom = useReglasComision()
import { ref, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Chart } from 'chart.js/auto'
import { getStatsVendedor, getTendencia } from '@/api/stats'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import BadgeEstado from '@/components/common/BadgeEstado.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'
import { formatPct } from '@/utils/descuentos'

const route  = useRoute()
const router = useRouter()
const vendedorId = Number(route.params.id)

// ── Período ───────────────────────────────────────────────────────────────────
const presets = [
  { label: 'Hoy',      value: 'hoy' },
  { label: 'Semana',   value: 'semana' },
  { label: 'Mes',      value: 'mes' },
  { label: 'Mes ant.', value: 'mes_anterior' },
  { label: 'Año',      value: 'anio' },
]
const periodoActivo = ref('mes')
const modoCustom    = ref(false)
const desdeCustom   = ref('')
const hastaCustom   = ref('')

function params() {
  if (modoCustom.value && desdeCustom.value && hastaCustom.value)
    return { desde: desdeCustom.value, hasta: hastaCustom.value }
  return { periodo: periodoActivo.value }
}

function selPreset(v) { periodoActivo.value = v; modoCustom.value = false; cargar() }

function aplicarCustom() {
  if (!desdeCustom.value || !hastaCustom.value) return
  modoCustom.value = true
  cargar()
}

// ── Datos ─────────────────────────────────────────────────────────────────────
const loading   = ref(true)
const stats     = ref(null)
const tendencia = ref(null)

// ── Canvas refs + instancias ──────────────────────────────────────────────────
const lineCanvas = ref(null)
const barCanvas  = ref(null)
let lineChart = null
let barChart  = null

// ── Formato moneda COP ────────────────────────────────────────────────────────
/** De qué es lo vendido por la tienda: ventas, restauraciones y FV2 (las que haya). */
function tipoTienda(t) {
  const total = Number(t.total_vendido) || 0
  const pct = (v) => (total > 0 ? Math.round((v / total) * 100) : 0)
  const v = t.vendido_por_tipo ?? {}
  return [
    { label: 'Ventas',          valor: Number(v.venta) || 0,        color: 'bg-blue-500' },
    { label: 'Restauraciones',  valor: Number(v.restauracion) || 0, color: 'bg-amber-500' },
    { label: 'FV2 (descuento)', valor: Number(v.fv2) || 0,          color: 'bg-purple-500' },
  ].filter((f, i) => i === 0 || f.valor > 0).map(f => ({ ...f, pct: pct(f.valor) }))
}

function cop(n) {
  return new Intl.NumberFormat('es-CO', {
    style: 'currency', currency: 'COP', maximumFractionDigits: 0,
  }).format(n ?? 0)
}
function copCompact(v) {
  // Se trabaja sobre el valor absoluto y el signo se pone al final: con un
  // negativo ningún `>=` se cumplía y se devolvía el número crudo, así que
  // una cifra en rojo salía como "$-1500000", sin puntos ni abreviar.
  const n = Math.abs(Number(v) || 0)
  const signo = (Number(v) || 0) < 0 ? '-' : ''
  if (n >= 1_000_000) return `${signo}$${(n / 1_000_000).toFixed(1)}M`
  if (n >= 1_000)     return `${signo}$${(n / 1_000).toFixed(0)}K`
  // Por debajo de mil no hay nada que abreviar, pero sí que puntuar y
  // redondear: es lo que se ve en los ejes y en algún indicador.
  return `${signo}$${Math.round(n).toLocaleString('es-CO')}`
}

// ── Carga ─────────────────────────────────────────────────────────────────────
async function cargar() {
  loading.value = true
  try {
    const p = params()
    const sRes = await getStatsVendedor(vendedorId, p)
    stats.value = sRes.data
    const tRes = await getTendencia({ ...p, vendedor_id: vendedorId })
    tendencia.value = tRes.data
  } finally {
    loading.value = false
  }
  await nextTick()
  buildLine()
  buildBar()
}

// ── Gráfica de línea ──────────────────────────────────────────────────────────
function buildLine() {
  if (lineChart) { lineChart.destroy(); lineChart = null }
  if (!lineCanvas.value || !tendencia.value) return
  const { labels, cobrado, ordenes_valor } = tendencia.value
  lineChart = new Chart(lineCanvas.value, {
    type: 'line',
    data: {
      labels,
      datasets: [
        {
          label: 'Cobrado',
          data: cobrado,
          borderColor: '#2563eb',
          backgroundColor: 'rgba(37,99,235,0.08)',
          fill: true, tension: 0.4,
          pointRadius: labels.length > 20 ? 0 : 3,
        },
        {
          label: 'Valor órdenes',
          data: ordenes_valor,
          borderColor: '#94a1b3',
          backgroundColor: 'rgba(148,161,179,0.10)',
          fill: true, tension: 0.4,
          pointRadius: labels.length > 20 ? 0 : 3,
        },
      ],
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { position: 'bottom', labels: { boxWidth: 10, font: { size: 11 } } },
        tooltip: { callbacks: { label: (c) => ` ${cop(c.raw)}` } },
      },
      scales: {
        x: { ticks: { font: { size: 10 }, maxTicksLimit: 8 }, grid: { display: false } },
        y: { ticks: { callback: copCompact, font: { size: 10 } }, grid: { color: '#f3f4f6' } },
      },
    },
  })
}

// ── Gráfica horizontal de productos ──────────────────────────────────────────
function buildBar() {
  if (barChart) { barChart.destroy(); barChart = null }
  if (!barCanvas.value || !stats.value?.top_productos?.length) return
  const prods = stats.value.top_productos.slice(0, 5)
  barChart = new Chart(barCanvas.value, {
    type: 'bar',
    data: {
      labels: prods.map(p => p.nombre.length > 22 ? p.nombre.slice(0, 20) + '…' : p.nombre),
      datasets: [{
        label: 'Valor',
        data: prods.map(p => p.valor_total),
        backgroundColor: '#2563eb',
        borderRadius: 4,
      }],
    },
    options: {
      indexAxis: 'y',
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: { label: (c) => ` ${cop(c.raw)}` } },
      },
      scales: {
        x: { ticks: { callback: copCompact, font: { size: 10 } }, grid: { color: '#f3f4f6' } },
        y: { ticks: { font: { size: 11 } }, grid: { display: false } },
      },
    },
  })
}

onMounted(cargar)
onBeforeUnmount(() => {
  lineChart?.destroy()
  barChart?.destroy()
})
</script>

<template>
  <div class="p-4 pantalla space-y-4 pb-8">

    <!-- Header -->
    <div class="flex items-center gap-3">
      <button @click="router.back()" class="p-1.5 rounded-lg hover:bg-gray-100 transition-colors">
        <ArrowLeftIcon class="w-5 h-5 text-gray-600" />
      </button>
      <div class="flex-1">
        <h2 class="text-lg font-bold text-gray-800">{{ stats?.vendedor?.nombre ?? 'Estadísticas vendedor' }}</h2>
        <p v-if="stats?.vendedor?.tienda" class="text-xs text-gray-400 mt-0.5">{{ stats.vendedor.tienda }}</p>
      </div>
    </div>

    <!-- Selector período -->
    <div class="space-y-2">
      <div class="flex gap-1.5 flex-wrap">
        <button
          v-for="p in presets" :key="p.value"
          @click="selPreset(p.value)"
          :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
            !modoCustom && periodoActivo === p.value
              ? 'bg-blue-600 text-white border-blue-600'
              : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400']"
        >{{ p.label }}</button>
        <button
          @click="modoCustom = !modoCustom"
          :class="['px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors',
            modoCustom ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-600 border-gray-300 hover:border-blue-400']"
        >Personalizado</button>
      </div>
      <div v-if="modoCustom" class="flex gap-2 items-center">
        <input v-model="desdeCustom" type="date"
          class="flex-1 rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <span class="text-gray-400 text-xs">→</span>
        <input v-model="hastaCustom" type="date"
          class="flex-1 rounded-lg border border-gray-300 px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-blue-500" />
        <button @click="aplicarCustom"
          class="bg-blue-600 text-white text-xs px-3 py-1.5 rounded-lg font-semibold hover:bg-blue-700">
          Aplicar
        </button>
      </div>
    </div>

    <!-- Loading -->
    <AppSpinner v-if="loading" />

    <template v-else-if="stats">

      <div class="dos-columnas">
      <div class="columna">
      <!-- KPI cards -->
      <div class="grid grid-cols-2 gap-3">
        <div class="col-span-2 bg-green-50 border border-green-200 rounded-xl shadow-sm p-4">
          <p class="text-xs text-green-700 font-semibold mb-1 uppercase tracking-wide">Total vendido</p>
          <p class="text-2xl font-bold text-green-700 leading-tight">{{ cop(stats.total_vendido) }}</p>
          <p class="text-xs text-green-600 mt-1">
            {{ stats.ordenes_creadas }} orden{{ stats.ordenes_creadas === 1 ? '' : 'es' }} en el período
          </p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Dinero cobrado</p>
          <p class="text-xl font-bold text-blue-600 leading-tight">{{ cop(stats.dinero_vendido) }}</p>
          <p class="text-[11px] text-gray-400 mt-1">De las órdenes vendidas en el período.</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Cobranza del período</p>
          <p class="text-xl font-bold text-blue-500 leading-tight">{{ cop(stats.cobranza_periodo) }}</p>
          <p class="text-[11px] text-gray-400 mt-1">Todo lo que entró en el rango, incluidos abonos de órdenes de otros meses.</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Órdenes creadas</p>
          <p class="text-xl font-bold text-gray-800">{{ stats.ordenes_creadas }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Entregadas</p>
          <p class="text-xl font-bold text-green-600">{{ stats.ordenes_entregadas }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Pendientes</p>
          <p class="text-xl font-bold text-amber-500">{{ stats.ordenes_pendientes }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Ticket promedio</p>
          <p class="text-xl font-bold text-gray-800 leading-tight">{{ cop(stats.ticket_promedio) }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm p-4">
          <p class="text-xs text-gray-400 mb-1">Cartera pendiente</p>
          <p class="text-xl font-bold text-red-500 leading-tight">{{ cop(stats.cartera_pendiente) }}</p>
          <p class="text-[11px] text-gray-400 mt-1">Saldo vivo de sus órdenes a hoy, sin filtro de período.</p>
        </div>
      </div>

      <!-- Su tienda en el período: todo lo vendido, de qué es, y debajo (en la
           meta) lo que de eso cuenta para bonificaciones. Sin esto solo se veía
           "lo que cuenta para la meta" y parecía que la tienda vendía menos. -->
      <div v-if="stats.tienda_periodo" class="bg-white rounded-xl shadow-sm p-4">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-700 truncate">{{ stats.tienda_periodo.nombre }}</p>
            <p class="text-[11px] text-gray-400">Lo que vendió toda la tienda en el período</p>
          </div>
          <div class="text-right shrink-0">
            <p class="text-lg font-bold text-gray-800 leading-tight">{{ cop(stats.tienda_periodo.total_vendido) }}</p>
            <p class="text-[11px] text-gray-400">{{ stats.tienda_periodo.ordenes_totales }} órdenes</p>
          </div>
        </div>
        <div class="mt-3 space-y-1.5">
          <div
            v-for="fila in tipoTienda(stats.tienda_periodo)"
            :key="fila.label"
            class="flex items-center justify-between text-xs"
          >
            <span class="flex items-center gap-1.5 text-gray-600">
              <span class="w-2 h-2 rounded-full" :class="fila.color" />
              {{ fila.label }}
            </span>
            <span class="font-semibold text-gray-800 tabular-nums">
              {{ cop(fila.valor) }}
              <span class="text-gray-400 font-normal">· {{ fila.pct }}%</span>
            </span>
          </div>
        </div>
        <p class="mt-3 text-[11px] text-gray-500">
          Cobrado <span class="font-semibold text-gray-700">{{ cop(stats.tienda_periodo.ingresos) }}</span>
          · por cobrar <span class="font-semibold text-gray-700">{{ cop(stats.tienda_periodo.cartera_pendiente) }}</span>
        </p>
      </div>

      <!-- Barra de meta mensual -->
      <div v-if="stats.meta_mes?.meta" class="bg-white rounded-xl shadow-sm p-4">
        <div class="flex items-center justify-between mb-1">
          <div>
            <p class="text-sm font-semibold text-gray-700">Meta mensual · {{ stats.meta_mes.mes }}</p>
            <p v-if="stats.meta_mes.tienda" class="text-[11px] text-gray-400">
              {{ stats.meta_mes.tienda }}<span v-if="stats.meta_mes.por_que"> · {{ stats.meta_mes.por_que }}</span>
            </p>
          </div>
          <span
            :class="[
              'text-xs font-bold px-2 py-0.5 rounded-full',
              stats.meta_mes.cumplida
                ? 'bg-green-100 text-green-700'
                : stats.meta_mes.pct >= 80
                  ? 'bg-blue-100 text-blue-700'
                  : stats.meta_mes.pct >= 50
                    ? 'bg-yellow-100 text-yellow-700'
                    : 'bg-gray-100 text-gray-500'
            ]"
          >{{ formatPct(stats.meta_mes.pct) }}%</span>
        </div>
        <div class="h-3 bg-gray-100 rounded-full overflow-hidden mb-2">
          <div
            class="h-full rounded-full transition-all duration-700"
            :class="[
              stats.meta_mes.cumplida
                ? 'bg-green-500'
                : stats.meta_mes.pct >= 80
                  ? 'bg-blue-500'
                  : stats.meta_mes.pct >= 50
                    ? 'bg-yellow-400'
                    : 'bg-gray-300'
            ]"
            :style="{ width: `${Math.min(stats.meta_mes.pct, 100)}%` }"
          />
        </div>
        <div class="flex items-center justify-between text-xs text-gray-500">
          <span>Cuenta para la meta: <span class="font-semibold text-gray-700">{{ cop(stats.meta_mes.total_tienda) }}</span></span>
          <span>Meta: <span class="font-semibold text-gray-700">{{ cop(stats.meta_mes.meta) }}</span></span>
        </div>
        <!-- Sigue siendo venta, pero no le suma a la meta hasta que el
             cliente pague la mitad (igual que en Bonificaciones y Reportes). -->
        <p v-if="stats.meta_mes.sin_mitad > 0" class="mt-1.5 text-xs text-amber-700">
          + {{ cop(stats.meta_mes.sin_mitad) }} vendido sin {{ partePagada(reglasCom.meta_req_pagado_pct) }} (todavía no cuenta)
        </p>
        <p class="mt-1.5 text-[11px] text-gray-400 leading-snug">
          Es lo del mes calendario que cuenta en Bonificaciones: solo ventas con {{ partePagada(reglasCom.meta_req_pagado_pct) }} (sin restauraciones ni canceladas),
          más {{ laParte(reglasCom.almacen_fraccion_meta) }} que le abonan los independientes, y a lo pagado con tarjeta se le quita la bonificación del datáfono.
        </p>
        <p v-if="stats.meta_mes.cumplida" class="mt-2 text-xs font-semibold text-green-600">
          ✓ ¡Meta alcanzada! La bonificación del mes está activa.
        </p>
        <p v-else class="mt-2 text-xs text-gray-400">
          Faltan <span class="font-semibold text-gray-600">{{ cop(stats.meta_mes.meta - stats.meta_mes.total_tienda) }}</span> para activar bonificaciones
        </p>
      </div>

      <!-- Comparativa equipo -->
      <div v-if="stats.comparativa_equipo" class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-sm font-semibold text-gray-700 mb-3">Comparativa con el equipo</p>
        <div class="grid grid-cols-2 gap-3 text-center">
          <div class="bg-blue-50 rounded-xl py-3 px-2">
            <p class="text-lg font-bold text-blue-700">{{ formatPct(stats.comparativa_equipo.pct_del_total) }}%</p>
            <p class="text-xs text-gray-500 mt-0.5">Del total de ingresos</p>
          </div>
          <div class="bg-gray-50 rounded-xl py-3 px-2">
            <p class="text-lg font-bold text-gray-700">{{ cop(stats.comparativa_equipo.promedio_ingresos) }}</p>
            <p class="text-xs text-gray-500 mt-0.5">Promedio del equipo</p>
          </div>
        </div>
        <p class="text-xs text-gray-400 mt-2 text-center">
          Equipo: {{ stats.comparativa_equipo.num_vendedores }} vendedores · Total: {{ cop(stats.comparativa_equipo.total_equipo) }}
        </p>
      </div>

      </div>
      <div class="columna">
      <!-- Gráfica tendencia -->
      <div class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-sm font-semibold text-gray-700 mb-3">Tendencia del período</p>
        <div class="h-48">
          <canvas ref="lineCanvas"></canvas>
        </div>
      </div>

      <!-- Top 5 productos -->
      <div v-if="stats.top_productos?.length" class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-sm font-semibold text-gray-700 mb-3">Top productos</p>
        <div :style="{ height: `${stats.top_productos.slice(0,5).length * 46 + 16}px` }">
          <canvas ref="barCanvas"></canvas>
        </div>
        <ul class="mt-4 space-y-2 border-t border-gray-100 pt-3">
          <li v-for="(p, i) in stats.top_productos.slice(0, 5)" :key="p.id"
            class="flex items-center gap-3 text-sm">
            <span class="w-5 h-5 rounded-full bg-blue-100 text-blue-700 text-xs font-bold flex items-center justify-center flex-shrink-0">
              {{ i + 1 }}
            </span>
            <span class="flex-1 text-gray-700 truncate">{{ p.nombre }}</span>
            <span class="text-xs text-gray-400 flex-shrink-0">x{{ p.cantidad }}</span>
            <MoneyDisplay :amount="p.valor_total" class="text-xs font-semibold flex-shrink-0" />
          </li>
        </ul>
      </div>

      <!-- Órdenes del período: las que suman "Total vendido" -->
      <div v-if="stats.ordenes_recientes?.length" class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-sm font-semibold text-gray-700">Órdenes del período</p>
        <p class="text-[11px] text-gray-400 mb-3">
          Las {{ stats.ordenes_creadas }} creadas en el rango. En las compartidas, a esta persona se le acredita la mitad.
        </p>
        <ul class="space-y-1">
          <li
            v-for="o in stats.ordenes_recientes" :key="o.id"
            @click="router.push({ name: 'orden-detalle', params: { id: o.id } })"
            class="flex items-center justify-between rounded-lg px-2 py-2.5 hover:bg-gray-50 cursor-pointer transition-colors -mx-2"
          >
            <div class="min-w-0">
              <p class="text-sm font-medium text-gray-800 truncate">{{ o.cliente }}</p>
              <p class="text-xs text-gray-400">
                {{ o.serie ? `${o.serie}-${o.serie_numero}` : `#${o.numero_orden ?? o.id}` }}
                <span v-if="o.es_compartida" class="text-indigo-500 font-medium">· compartida</span>
              </p>
            </div>
            <div class="flex items-center gap-2 ml-2 flex-shrink-0">
              <BadgeEstado :estado="o.estado" />
              <MoneyDisplay :amount="o.valor_total" class="text-xs" />
            </div>
          </li>
        </ul>
      </div>
      </div>
      </div>

      <EmptyState v-if="!stats.ordenes_creadas" message="No hay ventas en este período." />

    </template>
  </div>
</template>
