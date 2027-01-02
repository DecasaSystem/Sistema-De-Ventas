<script setup>
/**
 * De dónde sale cada peso de lo que se le va a pagar a alguien.
 *
 * Antes era un número grande y una lista de renglones. Se lee bien cuando ya
 * sabes la fórmula, pero no responde de un vistazo la pregunta que siempre se
 * hace: "¿y por qué me dio esto?". Dos barras lo cuentan:
 *
 *  1. La comisión, partida por su origen. Los segmentos SUMAN el total: es una
 *     composición, y por eso va apilada.
 *  2. Cómo se cobró lo vendido, que es otra magnitud (pesos vendidos, no
 *     comisión) y por eso va en su propia barra y no mezclada con la primera.
 *     Es lo que explica por qué la base no cuadra con lo vendido: de lo que
 *     entra por datáfono, la franquicia se queda un pedazo sobre el que nadie
 *     comisiona.
 *
 * Los colores salen de una paleta categórica validada para daltonismo, en
 * orden fijo (cada origen siempre el suyo, no por tamaño). Van con su cifra al
 * lado siempre: tres de estos tonos quedan por debajo de 3:1 contra el fondo
 * blanco, así que el color nunca es lo único que distingue una línea.
 *
 * Sin modo oscuro a propósito: la app es de fondo claro fijo, y meter los
 * tonos del modo oscuro sobre un fondo blanco los dejaría ilegibles.
 */
import { computed } from 'vue'
import { DEFECTO, num, mediosConFranquicia } from '@/utils/reglasComision'
import { tono } from '@/utils/tonoGrafica'

const props = defineProps({
  desglose: { type: Object, default: null },
  /** Lo que se le paga en total, ya redondeado por el servidor. */
  total:    { type: Number, default: 0 },
  /** Lo que vendió, para la barra de cómo se cobró. */
  ventas:   { type: Number, default: 0 },
  /** Las reglas de esta persona ese mes (utils/reglasComision), para los textos. */
  reglas:   { type: Object, default: () => DEFECTO },
})

const r = computed(() => props.reglas ?? DEFECTO)
const medios = computed(() => mediosConFranquicia(r.value))
const Medios = computed(() => medios.value.charAt(0).toUpperCase() + medios.value.slice(1))

/** Orden fijo: cada origen tiene su color, pase lo que pase. */
const ORIGENES = [
  { clave: 'pool',             label: 'Su parte de la bonificación de la tienda',     color: '#2563eb' },
  { clave: 'parte_equipo',     label: 'Su parte del equipo',   color: tono('#1f3153') },
  // Sin el "(5%)": en una tienda ese 5% se parte entre los que estaban, así
  // que lo que le queda a cada uno no es el 5% del valor.
  { clave: 'restauraciones',   label: 'Restauraciones',        color: '#479bdc' },
  { clave: 'de_independiente', label: 'De un independiente',   color: '#94a1b3' },
  { clave: 'individual',       label: 'Sus ventas',            color: tono('#114f83') },
  // Solo independientes: su parte del bolsón de restauraciones de todos.
  { clave: 'bolson',           label: 'Bolsón de restauraciones', color: '#479bdc' },
]

const COLOR_TARJETA  = tono('#1f3153')
const COLOR_EFECTIVO = '#94a1b3'

const cop = (n) => '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')

/** Solo lo que trae plata: un renglón en cero es ruido. */
const partes = computed(() => {
  const d = props.desglose
  if (!d) return []

  const filas = ORIGENES
    // "Sus ventas al 5%" con el porcentaje que rige para esta persona.
    // Un independiente trae su propia etiqueta desde el servidor.
    .map(o => d[o.clave]?.etiqueta ? { ...o, label: d[o.clave].etiqueta }
      : o.clave === 'individual' ? { ...o, label: `${o.label} al ${num(r.value.pct_individual)}%` } : o)
    .map(o => ({ ...o, monto: Number(d[o.clave]?.comision ?? 0), ordenes: d[o.clave]?.ordenes ?? 0, base: Number(d[o.clave]?.base ?? 0) }))
    .filter(f => f.monto > 0)

  const suma = filas.reduce((s, f) => s + f.monto, 0) || 1

  return filas.map(f => ({ ...f, pct: f.monto / suma * 100 }))
})

/**
 * De qué son las órdenes: normales, restauraciones y FV2, vengan de donde
 * vengan (suyas, del pool o compartidas con un independiente). Mismos colores
 * que el desglose por tipo de Estadísticas, para que se lean igual.
 */
const TIPOS = [
  { clave: 'venta',        label: 'Normales',        color: '#2563eb' },
  { clave: 'restauracion', label: 'Restauraciones',  color: tono('#1f3153') },
  { clave: 'fv2',          label: 'FV2',             color: '#479bdc' },
]

const tipos = computed(() => {
  const t = props.desglose?.por_tipo
  if (!t) return []

  const filas = TIPOS
    .map(x => ({ ...x, monto: Number(t[x.clave]?.monto ?? 0), ordenes: t[x.clave]?.ordenes ?? 0, comision: Number(t[x.clave]?.comision ?? 0) }))
    .filter(f => f.ordenes > 0)

  const suma = filas.reduce((s, f) => s + f.monto, 0) || 1

  return filas.map(f => ({ ...f, pct: f.monto / suma * 100 }))
})

/** Cómo entró la plata de las ventas. Es otra escala: no suma la comisión. */
const cobro = computed(() => {
  const d = props.desglose
  if (!d || !(d.pagado_tarjeta > 0)) return null

  const tarjeta  = Number(d.pagado_tarjeta) || 0
  const efectivo = Number(d.sin_tarjeta) || 0
  const suma     = tarjeta + efectivo || 1

  return {
    tarjeta, efectivo,
    costo: Number(d.costo_datafono) || 0,
    pctTarjeta:  tarjeta / suma * 100,
    pctEfectivo: efectivo / suma * 100,
    // Con un solo modo de pago la barra sería un bloque entero: no compara
    // nada y las dos cifras lo dicen mejor.
    vaLaBarra: tarjeta > 0 && efectivo > 0,
  }
})
</script>

<template>
  <div v-if="partes.length" class="rounded-xl bg-gray-50 border border-gray-100 px-3 py-2.5">
    <!-- ── De dónde sale la bonificación ───────────────────────────────────── -->
    <div class="flex flex-wrap items-baseline justify-between gap-x-2 mb-1.5">
      <p class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide">De dónde sale</p>
      <p class="text-xs font-bold text-gray-700">{{ cop(total) }}</p>
    </div>

    <!-- Barra apilada: los segmentos suman el total. El hueco de 2px es del
         color del fondo, no un borde: separa sin ensuciar el color.
         Con una sola fuente no se pinta: un bloque de un color entero no
         compara nada, y el renglón de abajo ya lo dice. -->
    <div v-if="partes.length > 1" class="flex h-2.5 rounded overflow-hidden" style="gap: 2px">
      <div
        v-for="p in partes"
        :key="p.clave"
        :style="{ flex: `${p.pct} 0 0`, background: p.color, minWidth: '3px' }"
        :title="`${p.label}: ${cop(p.monto)}`"
      />
    </div>

    <!-- La cifra al lado del color: el color solo nunca alcanza. -->
    <div class="mt-1.5 space-y-0.5">
      <div v-for="p in partes" :key="p.clave" class="flex items-start gap-1.5 text-[11px]">
        <span class="mt-1 w-2 h-2 rounded-sm shrink-0" :style="{ background: p.color }" />
        <span class="text-gray-600 flex-1 min-w-0">
          {{ p.label }}
          <span v-if="p.base > 0" class="block text-gray-400">
            {{ p.ordenes }} {{ p.ordenes === 1 ? 'orden' : 'órdenes' }} sobre {{ cop(p.base) }}
          </span>
        </span>
        <!-- El porcentaje solo cuando hay con qué compararlo. -->
        <span v-if="partes.length > 1" class="text-gray-400 tabular-nums">{{ Math.round(p.pct) }}%</span>
        <span class="font-semibold text-gray-700 tabular-nums shrink-0 min-w-20 text-right">{{ cop(p.monto) }}</span>
      </div>
    </div>

    <!-- ── De qué son las órdenes ──────────────────────────────────────── -->
    <div v-if="tipos.length" class="mt-2.5 pt-2.5 border-t border-gray-200">
      <div class="flex flex-wrap items-baseline justify-between gap-x-2 mb-1.5">
        <p class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide">Por tipo de orden</p>
        <p class="text-[11px] text-gray-400">de {{ cop(ventas) }} vendidos</p>
      </div>

      <div v-if="tipos.length > 1" class="flex h-2.5 rounded overflow-hidden" style="gap: 2px">
        <div
          v-for="t in tipos"
          :key="t.clave"
          :style="{ flex: `${t.pct} 0 0`, background: t.color, minWidth: '3px' }"
          :title="`${t.label}: ${cop(t.monto)}`"
        />
      </div>

      <div class="mt-1.5 space-y-0.5">
        <div v-for="t in tipos" :key="t.clave" class="flex items-start gap-1.5 text-[11px]">
          <span class="mt-1 w-2 h-2 rounded-sm shrink-0" :style="{ background: t.color }" />
          <span class="text-gray-600 flex-1 min-w-0">
            {{ t.label }}
            <span class="block text-gray-400">{{ t.ordenes }} {{ t.ordenes === 1 ? 'orden' : 'órdenes' }} sobre {{ cop(t.monto) }}</span>
          </span>
          <span class="font-semibold text-gray-700 tabular-nums shrink-0 min-w-20 text-right" title="Lo que bonifica por estas órdenes">{{ cop(t.comision) }}</span>
        </div>
      </div>
    </div>

    <!-- ── Cómo se cobró lo vendido ────────────────────────────────────── -->
    <div v-if="cobro" class="mt-2.5 pt-2.5 border-t border-gray-200">
      <div class="flex flex-wrap items-baseline justify-between gap-x-2 mb-1.5">
        <p class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide">Cómo se cobró</p>
        <p class="text-[11px] text-gray-400">de {{ cop(ventas) }} vendidos</p>
      </div>

      <div v-if="cobro.vaLaBarra" class="flex h-2.5 rounded overflow-hidden" style="gap: 2px">
        <div :style="{ flex: `${cobro.pctEfectivo} 0 0`, background: COLOR_EFECTIVO, minWidth: '3px' }" title="Efectivo o transferencia" />
        <div :style="{ flex: `${cobro.pctTarjeta} 0 0`, background: COLOR_TARJETA, minWidth: '3px' }" :title="Medios" />
      </div>

      <div class="mt-1.5 space-y-0.5 text-[11px]">
        <div class="flex items-center gap-1.5">
          <span class="w-2 h-2 rounded-sm shrink-0" :style="{ background: COLOR_EFECTIVO }" />
          <span class="text-gray-600 flex-1 min-w-0">Efectivo o transferencia</span>
          <span class="text-gray-700 tabular-nums shrink-0">{{ cop(cobro.efectivo) }}</span>
        </div>
        <div class="flex items-center gap-1.5">
          <span class="w-2 h-2 rounded-sm shrink-0" :style="{ background: COLOR_TARJETA }" />
          <span class="text-gray-600 flex-1 min-w-0">Con {{ medios }}</span>
          <span class="text-gray-700 tabular-nums shrink-0">{{ cop(cobro.tarjeta) }}</span>
        </div>
        <div class="flex items-center gap-1.5 pt-0.5">
          <span class="w-2 h-2 shrink-0" />
          <span class="text-gray-400 flex-1 min-w-0">Se lo llevó la franquicia ({{ num(r.franquicia_pct) }}%)</span>
          <span class="text-gray-400 tabular-nums shrink-0">− {{ cop(cobro.costo) }}</span>
        </div>
      </div>

      <p class="text-[11px] text-gray-400 leading-snug mt-1">
        Sobre lo que se lleva la franquicia no bonifica nadie: por eso la base
        de la bonificación no es igual a lo vendido.
      </p>
    </div>
  </div>
</template>
