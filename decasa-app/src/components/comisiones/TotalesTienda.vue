<script setup>
/**
 * Las cuentas de toda la tienda en el mes, no solo de esta persona.
 *
 * Cada tarjeta trae lo suyo y los del mismo equipo salen con cifras
 * distintas; para saber cuánto vendió la tienda, cuánto se llevó el datáfono
 * o por qué el pool dio lo que dio había que sumar las tarjetas a mano. El
 * servidor ya lo manda sumado sin repetir órdenes (ver resumirTienda).
 *
 * Va plegado: se repite en cada tarjeta del mismo equipo, y abierto en todas
 * la pantalla se vuelve larguísima.
 */
import { computed, ref } from 'vue'
import { DEFECTO, num, divisor, cuentaVenta } from '@/utils/reglasComision'

const props = defineProps({
  resumen: { type: Object, default: null },
  tienda:  { type: String, default: '' },
  /**
   * Las reglas que rigen para esta tienda ese mes (utils/reglasComision): los
   * textos decían "5%" y "÷ 1,19" a mano. En una trimestral el pool sale de
   * las reglas del último mes del trimestre: si alguien cambió una a mitad de
   * trimestre, el texto puede quedar un mes atrás; la cifra no.
   */
  reglas:  { type: Object, default: () => DEFECTO },
})

const r = computed(() => props.reglas ?? DEFECTO)
const pctMeta = computed(() => num(r.value.meta_req_pagado_pct) + '%')
const pctCobro = computed(() => num(r.value.req_pagado_pct) + '%')
const cuentaPool = computed(() => cuentaVenta(r.value, 'pct_pool'))

const cop = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')

const TIPOS = [
  { clave: 'venta',        label: 'Normales' },
  { clave: 'restauracion', label: 'Restauraciones' },
  { clave: 'fv2',          label: 'FV2' },
]

const tipos = computed(() =>
  TIPOS
    .map(t => ({ ...t, ...(props.resumen?.por_tipo?.[t.clave] ?? { monto: 0, ordenes: 0 }) }))
    .filter(t => t.ordenes > 0)
)

const p = computed(() => props.resumen?.pool ?? null)
// Cómo se repartió de verdad: lo dice el servidor (regla reparto_pool).
const iguales = computed(() => p.value?.reparto_modo === 'iguales')

// Pool por tramos o con bono (pieza 8): el servidor manda la cuenta renglón
// por renglón solo cuando la tienda los usa; si no, es la de siempre.
const cuentaEspecial = computed(() => p.value?.cuenta ?? null)
function textoLinea(l) {
  if (l.tipo === 'bono') return 'Bono por llegar a la meta'
  // A las FV2 no se les quita el IVA: se les devuelve lo que les quitó el ÷ de arriba.
  if (l.tipo === 'fv2') return `FV2 que cuentan: ${cop(l.base)}, sin quitarles el IVA`
  const tramo = l.tipo === 'tramo'
    ? (l.hasta ? `${num(l.desde)}–${num(l.hasta)} % de la meta` : `más del ${num(l.desde)} % de la meta`)
    : 'Lo que pasó de la meta'
  const iva = r.value.iva_en_venta ? ` ÷ ${divisor(r.value.iva_divisor)}` : ''
  return `${tramo}: ${cop(l.base)}${iva} × ${num(l.pct)}%`
}
const esTrimestral = computed(() => p.value?.periodicidad === 'trimestral')
const excedente = computed(() => p.value ? Math.max(0, p.value.ventas_cuentan - p.value.meta) : 0)
const faltaParaMeta = computed(() => p.value ? Math.max(0, p.value.meta - p.value.ventas_cuentan) : 0)

// ── Trimestre (Pereira y Circunvalar) ───────────────────────────────────────
const tri = computed(() => p.value?.trimestre ?? null)
const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']
const nombreMes = (ym) => {
  const [, m] = String(ym).split('-')
  const n = MESES[Number(m) - 1] ?? ym
  return n.charAt(0).toUpperCase() + n.slice(1)
}
const nombreTrimestre = (t) => {
  const [anio, q] = String(t).split('-Q')
  const inicio = (Number(q) - 1) * 3
  return `Trimestre ${nombreMes(`${anio}-${inicio + 1}`)}–${MESES[inicio + 2]} ${anio}`
}

// ── Las órdenes una por una ─────────────────────────────────────────────────
// Para cuadrar contra el módulo de Órdenes: el número por tipo no dice cuáles
// son, y la que entra por un camino raro solo se encuentra viéndola.
const verOrdenes = ref(false)
const filtroTipo = ref('')   // '' todas · venta · restauracion · fv2

const POR_QUE = {
  venta_tienda:     null,
  otra_tienda:      { text: 'orden de otra tienda', cls: 'bg-sky-100 text-sky-700' },
  de_independiente: { text: 'de un independiente',  cls: 'bg-amber-100 text-amber-700' },
  restauracion:     { text: 'restauración repartida', cls: 'bg-orange-100 text-orange-700' },
}

const ordenesFiltradas = computed(() =>
  (props.resumen?.detalle ?? []).filter(o => !filtroTipo.value || o.tipo === filtroTipo.value)
)

const fechaCorta = (s) => s
  ? new Date(String(s).slice(0, 10) + 'T00:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })
  : ''

/** El reemplazo que estaba vigente el día de esa venta, si hubo. */
function reemplazoDelDia(fecha) {
  const d = String(fecha ?? '').slice(0, 10)
  if (!d) return null
  return (p.value?.reemplazos ?? []).find(r => r.desde <= d && (!r.hasta || r.hasta >= d)) ?? null
}
const totalFiltrado = computed(() => ordenesFiltradas.value.reduce((s, o) => s + o.valor_real, 0))
</script>

<template>
  <details v-if="resumen" class="min-w-0 rounded-xl border border-gray-200 bg-white px-3 py-2 group">
    <summary class="flex items-center justify-between gap-2 cursor-pointer list-none text-[11px]">
      <span class="min-w-0 font-semibold text-indigo-700 uppercase tracking-wide">Toda la tienda · {{ tienda }}</span>
      <span class="shrink-0 text-indigo-600">
        <span class="font-bold">{{ cop(resumen.comision) }}</span>
        <span class="ml-1 group-open:hidden">▾</span><span class="ml-1 hidden group-open:inline">▴</span>
      </span>
    </summary>

    <div class="mt-2 space-y-2.5 text-[11px]">
      <!-- Lo vendido y lo que de verdad entró -->
      <div class="space-y-0.5">
        <div class="flex items-start justify-between gap-2">
          <span class="text-gray-600">Vendido ({{ resumen.ordenes }} {{ resumen.ordenes === 1 ? 'orden' : 'órdenes' }})</span>
          <span class="shrink-0 text-gray-700 tabular-nums">{{ cop(resumen.vendido) }}</span>
        </div>
        <div v-if="resumen.datafono > 0" class="flex items-start justify-between gap-2">
          <span class="text-gray-400">− Datáfono / Addi ({{ num(r.franquicia_pct) }}% de {{ cop(resumen.tarjeta) }})</span>
          <span class="shrink-0 text-gray-400 tabular-nums">− {{ cop(resumen.datafono) }}</span>
        </div>
        <div class="flex items-start justify-between gap-2 border-t border-indigo-100 pt-0.5">
          <span class="font-semibold text-gray-700">Valor real</span>
          <span class="shrink-0 font-semibold text-gray-800 tabular-nums">{{ cop(resumen.valor_real) }}</span>
        </div>
      </div>

      <!-- Por tipo de orden -->
      <div v-if="tipos.length" class="space-y-0.5">
        <p class="text-[11px] font-semibold text-gray-500 uppercase">Por tipo (valor real)</p>
        <div v-for="t in tipos" :key="t.clave" class="flex items-start justify-between gap-2">
          <span class="text-gray-600">{{ t.label }} · {{ t.ordenes }} {{ t.ordenes === 1 ? 'orden' : 'órdenes' }}</span>
          <span class="shrink-0 text-gray-700 tabular-nums">{{ cop(t.monto) }}</span>
        </div>
      </div>

      <!-- La cuenta del pool -->
      <div v-if="p" class="space-y-0.5">
        <p class="text-[11px] font-semibold text-gray-500 uppercase">
          Cuenta de la bonificación de la tienda{{ esTrimestral ? ' (va por trimestre)' : '' }}
        </p>
        <template v-if="!esTrimestral">
          <div class="flex items-start justify-between gap-2">
            <span class="text-gray-600">Ventas que cuentan (con el {{ pctMeta }} pagado)</span>
            <span class="shrink-0 text-gray-700 tabular-nums">{{ cop(p.ventas_cuentan) }}</span>
          </div>
          <div v-if="p.sin_mitad > 0" class="flex items-start justify-between gap-2">
            <span class="text-amber-700">Aún sin el {{ pctMeta }} · {{ p.ordenes_sin_mitad }} {{ p.ordenes_sin_mitad === 1 ? 'orden' : 'órdenes' }} (no cuentan)</span>
            <span class="shrink-0 text-amber-700 tabular-nums">{{ cop(p.sin_mitad) }}</span>
          </div>
          <div class="flex items-start justify-between gap-2">
            <span class="text-gray-600">− Meta</span>
            <span class="shrink-0 text-gray-700 tabular-nums">− {{ cop(p.meta) }}</span>
          </div>
          <div class="flex items-start justify-between gap-2 border-t border-indigo-100 pt-0.5">
            <span class="text-gray-600">{{ p.meta_cumplida ? 'Pasó la meta por' : 'Le falta para la meta' }}</span>
            <span :class="['shrink-0 tabular-nums font-semibold', p.meta_cumplida ? 'text-green-700' : 'text-red-600']">
              {{ cop(p.meta_cumplida ? excedente : faltaParaMeta) }}
            </span>
          </div>
          <template v-if="cuentaEspecial">
            <div v-for="(l, i) in cuentaEspecial.lineas" :key="i" class="flex items-start justify-between gap-2">
              <span class="text-gray-400">{{ textoLinea(l) }}</span>
              <span class="shrink-0 text-gray-700 tabular-nums">{{ cop(l.monto) }}</span>
            </div>
            <div class="flex items-start justify-between gap-2 border-t border-indigo-100 pt-0.5">
              <span class="font-semibold text-gray-700">Bonificación de la tienda</span>
              <span class="shrink-0 text-gray-700 tabular-nums font-semibold">{{ cop(p.pool) }}</span>
            </div>
            <p v-if="cuentaEspecial.siguiente" class="text-[11px] text-blue-700">
              Le faltan {{ cop(cuentaEspecial.siguiente.falta) }} para el tramo del {{ num(cuentaEspecial.siguiente.pct) }}%
              (desde el {{ num(cuentaEspecial.siguiente.desde) }} % de la meta).
            </p>
            <p v-if="!p.meta_cumplida && cuentaEspecial.bono > 0" class="text-[11px] text-gray-500">
              Al llegar a la meta, el equipo se lleva además un bono de {{ cop(cuentaEspecial.bono) }}.
            </p>
          </template>
          <div v-else class="flex items-start justify-between gap-2">
            <span class="text-gray-400">{{ cuentaPool }}</span>
            <span class="shrink-0 text-gray-700 tabular-nums font-semibold">{{ cop(p.pool) }}</span>
          </div>
        </template>
        <!-- Trimestral: la cuenta entera, mes a mes -->
        <template v-else-if="tri">
          <p class="text-[11px] text-gray-500">
            {{ nombreTrimestre(tri.trimestre) }}
            <span v-if="tri.cerrado" class="ml-1 px-1.5 rounded bg-gray-200 text-gray-700 font-semibold">liquidado: ya no cambia</span>
            <span v-else-if="tri.meses_restantes" class="ml-1 px-1.5 rounded bg-blue-100 text-blue-700 font-semibold">en curso · faltan {{ tri.meses_restantes }} {{ tri.meses_restantes === 1 ? 'mes' : 'meses' }}</span>
          </p>

          <!-- Mes a mes, con el saldo que se arrastra: lo que sobra un mes
               paga la deuda de otro; lo que falta se vuelve deuda. -->
          <div class="bg-white rounded-lg border border-indigo-100 overflow-hidden">
            <div v-if="tri.deuda_en_ventas > 0" class="px-2 py-1 flex items-start justify-between gap-2 tabular-nums">
              <span class="min-w-0 text-red-700">Deuda que trae del trimestre anterior</span>
              <span class="shrink-0 font-semibold text-red-600">−{{ cop(tri.deuda_en_ventas) }}</span>
            </div>
            <div v-for="m in tri.meses" :key="m.mes" class="px-2 py-1 border-t border-indigo-50">
              <!-- Cuenta y meta en su renglón: en cuatro columnas las cifras se montaban. -->
              <div class="flex items-start justify-between gap-2 tabular-nums">
                <span class="font-semibold text-gray-700">{{ nombreMes(m.mes) }}</span>
                <span v-if="!m.futuro" :class="['shrink-0 font-semibold', m.saldo >= 0 ? 'text-green-700' : 'text-red-600']">
                  Saldo {{ m.saldo >= 0 ? '+' : '−' }}{{ cop(Math.abs(m.saldo)) }}
                </span>
              </div>
              <p class="tabular-nums text-gray-500">
                <template v-if="!m.futuro">Cuenta <span class="text-gray-700">{{ cop(m.cuenta) }}</span> · </template>meta {{ cop(m.meta) }}
              </p>
              <p v-if="m.futuro" class="text-[11px] text-gray-400">No ha llegado.</p>
              <template v-else>
                <p class="text-[11px] text-gray-400">
                  Este mes {{ m.diferencia >= 0 ? 'le sobraron' : 'le faltaron' }} {{ cop(Math.abs(m.diferencia)) }}<template v-if="m.deuda > 0">; queda debiendo {{ cop(m.deuda) }} para los meses siguientes</template>.
                </p>
                <p v-if="m.sin_mitad > 0" class="text-[11px] text-amber-700">+ {{ cop(m.sin_mitad) }} vendido sin el {{ pctMeta }} pagado (todavía no cuenta)</p>
              </template>
            </div>
          </div>

          <!-- El resultado del trimestre -->
          <div class="space-y-0.5">
            <template v-if="!tri.en_curso">
              <div class="flex items-start justify-between gap-2">
                <span class="text-gray-600">Saldo al cerrar los 3 meses</span>
                <span :class="['shrink-0 tabular-nums font-semibold', tri.saldo_actual >= 0 ? 'text-green-700' : 'text-red-600']">
                  {{ tri.saldo_actual >= 0 ? '+' : '−' }}{{ cop(Math.abs(tri.saldo_actual)) }}
                </span>
              </div>
              <template v-if="tri.pool_pagado > 0">
                <div class="flex items-start justify-between gap-2 border-t border-indigo-100 pt-0.5">
                  <span class="font-semibold text-gray-700">Bonificación que se reparte <span class="font-normal text-gray-400">(saldo {{ cuentaPool }})</span></span>
                  <span class="shrink-0 font-semibold text-gray-800 tabular-nums">{{ cop(tri.pool_pagado) }}</span>
                </div>
              </template>
              <template v-else>
                <p class="text-[11px] text-red-800 bg-white border border-red-200 rounded-lg px-2 py-1.5">
                  No cubrió los 3 meses<template v-if="tri.deuda_en_ventas > 0"> y la deuda que traía</template>: este trimestre
                  no bonifica. Pasan <strong>{{ cop(tri.deuda_en_ventas_final) }}</strong> de deuda al siguiente trimestre.
                </p>
              </template>
            </template>
            <template v-else>
              <div class="flex items-start justify-between gap-2">
                <span class="text-gray-600">Saldo a hoy (con la deuda que traía)</span>
                <span :class="['shrink-0 tabular-nums font-semibold', tri.saldo_actual >= 0 ? 'text-green-700' : 'text-red-600']">
                  {{ tri.saldo_actual >= 0 ? '+' : '−' }}{{ cop(Math.abs(tri.saldo_actual)) }}
                </span>
              </div>
            </template>
            <p v-if="!tri.cerrado" class="text-[11px] text-gray-400">Se liquida el {{ tri.se_liquida_el }}: ese día queda fijo, cumpla o no.</p>
          </div>

          <!-- Lo que falta -->
          <p v-if="!tri.cerrado && tri.meses_restantes && tri.falta_para_cobrar > 0"
             class="text-[11px] text-blue-800 bg-white border border-blue-200 rounded-lg px-2 py-1.5">
            Para que el trimestre dé bonificación, en lo que queda hay que vender (con el {{ pctMeta }} pagado)
            <strong>{{ cop(tri.falta_para_cobrar) }}</strong>: las metas que faltan,
            lo que va por debajo<template v-if="tri.deficit_inicial > 0"> y la deuda que arrastra</template>.
          </p>
          <p v-else-if="!tri.cerrado && tri.meses_restantes && tri.pool_pagado > 0"
             class="text-[11px] text-green-800 bg-white border border-green-200 rounded-lg px-2 py-1.5">
            Va en positivo: lo que se venda de aquí en adelante agranda el pool.
          </p>
        </template>
        <div v-else class="flex items-start justify-between gap-2">
          <span class="text-gray-600">Bonificación del trimestre</span>
          <span class="shrink-0 text-gray-700 tabular-nums font-semibold">{{ cop(p.pool) }}</span>
        </div>
        <!-- El reparto real: por los días que estuvo cada quien -->
        <div v-if="p.reparto?.length" class="pt-1 space-y-0.5">
          <p class="text-[11px] font-semibold text-gray-500 uppercase">
            <template v-if="iguales">Reparto en partes iguales ({{ p.reparto.length }} personas)</template>
            <template v-else>Reparto por días ({{ p.dias_total }} días en total)</template>
          </p>
          <div v-for="r in p.reparto" :key="r.vendedor_id" class="flex items-start justify-between gap-2">
            <span class="text-gray-600">
              {{ r.nombre }} <span class="text-gray-400">· {{ r.dias }} {{ r.dias === 1 ? 'día' : 'días' }}</span>
            </span>
            <span class="shrink-0 text-gray-700 tabular-nums">{{ cop(r.parte) }}</span>
          </div>
          <p class="text-[11px] text-gray-400">{{ iguales ? 'Bonificación ÷ los del equipo: lo mismo para todos, sin mirar los días.' : 'Bonificación × días de cada uno ÷ días de todos.' }}</p>
        </div>
        <div v-else-if="p.integrantes > 0" class="flex items-start justify-between gap-2">
          <span class="text-gray-400">÷ {{ p.integrantes }} integrantes{{ iguales ? '' : ' (por días si hubo reemplazos)' }}</span>
          <span class="shrink-0 text-gray-700 tabular-nums">{{ cop(p.pool / p.integrantes) }} c/u</span>
        </div>

        <!-- Quién cubrió a quién -->
        <div v-if="p.reemplazos?.length" class="pt-1 space-y-0.5">
          <p class="text-[11px] font-semibold text-gray-500 uppercase">Reemplazos del mes</p>
          <p v-for="(r, k) in p.reemplazos" :key="k" class="text-[11px] text-violet-800 bg-white border border-violet-200 rounded px-2 py-1">
            <strong>{{ r.quien }}</strong>
            <template v-if="r.reemplaza"> cubrió a {{ r.reemplaza }}</template>
            <template v-else> llegó a la tienda</template>
            · {{ fechaCorta(r.desde) }}<template v-if="r.hasta"> al {{ fechaCorta(r.hasta) }}</template><template v-else> en adelante</template>
          </p>
        </div>
      </div>

      <!-- Las órdenes una por una, filtrables por tipo -->
      <div v-if="resumen.detalle?.length">
        <button
          type="button"
          @click="verOrdenes = !verOrdenes"
          class="w-full text-left text-[11px] font-semibold text-indigo-700 hover:underline"
        >
          {{ verOrdenes ? '▴ Ocultar las órdenes' : `▾ Ver las ${resumen.detalle.length} órdenes` }}
        </button>

        <div v-if="verOrdenes" class="mt-1.5 space-y-1.5">
          <div class="flex flex-wrap gap-1">
            <button
              v-for="f in [{ clave: '', label: 'Todas' }, ...TIPOS]"
              :key="f.clave"
              type="button"
              @click="filtroTipo = f.clave"
              :class="['px-2 py-0.5 rounded-full border text-[11px] font-semibold',
                filtroTipo === f.clave ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-indigo-700 border-indigo-200']"
            >{{ f.label }}</button>
          </div>

          <p class="text-[11px] text-gray-500">
            {{ ordenesFiltradas.length }} {{ ordenesFiltradas.length === 1 ? 'orden' : 'órdenes' }} ·
            valor real {{ cop(totalFiltrado) }}
          </p>

          <div class="bg-white rounded-lg border border-indigo-100 divide-y divide-indigo-50">
            <RouterLink
              v-for="o in ordenesFiltradas"
              :key="o.orden_id"
              :to="{ name: 'orden-detalle', params: { id: o.orden_id } }"
              class="block px-2 py-1.5 min-w-0 break-words hover:bg-indigo-50/60"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="font-semibold text-gray-800">{{ o.referencia ?? ('#' + o.orden_id) }}</span>
                <span class="tabular-nums text-gray-700">{{ cop(o.valor_real) }}</span>
              </div>
              <p class="text-gray-600 leading-snug line-clamp-2" :title="o.cliente">{{ o.cliente ?? 'Sin cliente' }}</p>
              <div class="flex flex-wrap items-start justify-between gap-x-2 text-[11px] text-gray-500">
                <span class="min-w-0">{{ o.vendedores.join(', ') }}</span>
                <span
                  :class="['shrink-0 font-semibold', o.cuenta ? 'text-green-700' : 'text-amber-700']"
                  :title="o.cuenta ? `Ya tiene el ${pctCobro} pagado` : `Todavía no tiene el ${pctCobro} pagado`"
                >{{ o.pct_pagado }}% pagado{{ o.cuenta ? '' : ' · no cuenta' }}</span>
              </div>
              <div v-if="POR_QUE[o.por_que] || o.valor_real !== o.valor_orden || reemplazoDelDia(o.fecha)" class="flex flex-wrap gap-1 mt-0.5">
                <span v-if="reemplazoDelDia(o.fecha)" class="px-1.5 rounded text-[11px] bg-violet-100 text-violet-700">
                  {{ fechaCorta(o.fecha) }} · estaba {{ reemplazoDelDia(o.fecha).quien }}<template v-if="reemplazoDelDia(o.fecha).reemplaza"> por {{ reemplazoDelDia(o.fecha).reemplaza }}</template>
                </span>
                <span v-if="POR_QUE[o.por_que]" :class="['px-1.5 rounded text-[11px]', POR_QUE[o.por_que].cls]">
                  {{ POR_QUE[o.por_que].text }}
                </span>
                <span v-if="o.valor_real !== o.valor_orden" class="px-1.5 rounded text-[11px] bg-gray-100 text-gray-600">
                  orden de {{ cop(o.valor_orden) }}
                </span>
              </div>
            </RouterLink>
          </div>
        </div>
      </div>

      <!-- Lo que se paga en total -->
      <div class="flex items-start justify-between gap-2 border-t border-indigo-100 pt-1.5">
        <span class="font-semibold text-gray-700">Bonificación de toda la tienda</span>
        <span class="shrink-0 font-bold text-green-700 tabular-nums">{{ cop(resumen.comision) }}</span>
      </div>
      <div v-if="resumen.comision_lista > 0" class="flex items-start justify-between gap-2 -mt-2">
        <span class="text-gray-400">Lista para pagar</span>
        <span class="shrink-0 text-gray-500 tabular-nums">{{ cop(resumen.comision_lista) }}</span>
      </div>
      <p class="text-[11px] text-gray-400 leading-snug">
        Suma de todos los de la tienda: bonificación de la tienda, restauraciones y lo que abonan los independientes.
        Cada orden se cuenta una sola vez.
      </p>
    </div>
  </details>
</template>
