<script setup>
// Ayuda de Comisiones: cómo funciona el módulo en todos los casos, en
// palabras sencillas y con ejemplos con cifras.
//
// No trae datos ni NOMBRES de nadie (usuario, 2026-12-28): son las reglas
// generales, las que sean distintas para quien la lee, y ejemplos inventados
// con letras. Un ejemplo nuevo no nombra personas ni tiendas. La puede abrir cualquiera que haya iniciado sesión (los vendedores también
// quieren entender por qué les salió lo que les salió). Las reglas salen de
// ComisionController::enriquecer(), libroDelPool(), ComisionIndependientes y
// AnticiposComision: si cambia la forma de una regla allá, hay que cambiarla aquí.
//
// Las CIFRAS (el 5 %, el ÷ 1,19, el 50 %, el día 20…) y los ejemplos salen de
// las reglas que rigen hoy (Comisiones → Reglas, Fase 3 de
// docs/PROYECTO.md §6.10): con una regla cambiada la ayuda
// habría explicado una cuenta que ya no es. Sin conexión, las de siempre.
import BotonAtras from '@/components/common/BotonAtras.vue'
import { ref, computed, nextTick, onMounted } from 'vue'
import { useAuthStore } from '@/stores/auth'
import {
  DEFECTO, cargarReglasVigentes, num, divisor, cuentaVenta, cuandoSePaga, laParte, partePagada, mediosConFranquicia,
  poolDeSiempre, cuentaPool, bonoTexto,
} from '@/utils/reglasComision'
import {
  QuestionMarkCircleIcon, ChevronDownIcon, ChevronUpIcon,
  BuildingStorefrontIcon, UserIcon, UsersIcon, WrenchScrewdriverIcon, CreditCardIcon,
  CalendarDaysIcon, BanknotesIcon, ArrowsRightLeftIcon, ClockIcon, LightBulbIcon,
  ReceiptPercentIcon, ChartBarIcon, DocumentTextIcon, ExclamationTriangleIcon,
} from '@heroicons/vue/24/outline'


// ── Las reglas de hoy ─────────────────────────────────────────────────────────
const vigentes = ref(null)
onMounted(async () => { vigentes.value = await cargarReglasVigentes() })
const r = computed(() => ({ ...DEFECTO, ...(vigentes.value?.general ?? {}) }))
// De las reglas distintas, solo las de quien lee (la suya o la de su tienda):
// salían las de todos con nombre y apellido. Las demás se ven en Reglas.
const auth = useAuthStore()
const excepciones = computed(() => {
  const yo = auth.usuario
  const misTiendas = [yo?.tienda_default_id, yo?.tienda_ficha_id].filter(Boolean).map(Number)
  return (vigentes.value?.excepciones ?? []).filter(e =>
    e.alcance === 'tienda' ? misTiendas.includes(Number(e.alcance_id)) : Number(e.alcance_id) === Number(yo?.id))
})

const cop = (v) => '$' + Math.round(Number(v) || 0).toLocaleString('es-CO')
const pct = (clave) => `${num(r.value[clave])} %`
const cuenta = (clave) => cuentaVenta(r.value, clave, { espacio: true })
const div = computed(() => divisor(r.value.iva_divisor))
const conIva = computed(() => !!r.value.iva_en_venta)
const mitadCobro = computed(() => laParte(r.value.req_pagado_pct, { espacio: true }))
const mitadMeta = computed(() => laParte(r.value.meta_req_pagado_pct, { espacio: true }))
const pagadaMeta = computed(() => partePagada(r.value.meta_req_pagado_pct, { espacio: true }))
const pagadaCobro = computed(() => partePagada(r.value.req_pagado_pct, { espacio: true }))
const mismoPago = computed(() => Number(r.value.req_pagado_pct) === Number(r.value.meta_req_pagado_pct))
const cuando = computed(() => cuandoSePaga(r.value))
const dia = computed(() => r.value.dia_pago)
const porDias = computed(() => r.value.reparto_pool !== 'iguales')
const porVentas = computed(() => r.value.reparto_reemplazo === 'sus_ventas')
const medios = computed(() => mediosConFranquicia(r.value))

const sinIva = (v) => conIva.value ? v / r.value.iva_divisor : v
/** "→ ÷ 1,19 = $8.403.361 → × 5 % =", o "→ × 5 % =" sin IVA de por medio. */
const pasos = (v, clave) => conIva.value
  ? `→ ÷ ${div.value} = ${cop(sinIva(v))} → × ${pct(clave)} =`
  : `→ × ${pct(clave)} =`

/**
 * El pool mensual con las reglas de hoy, renglón por renglón: la misma cuenta
 * que ComisionController::desglosePool (tramos que suman + bono encima).
 */
function poolMensual(ventas, meta) {
  const R = r.value
  if (meta <= 0 || ventas < meta) return { lineas: [], total: 0 }
  const lineas = []
  if (R.formula_pool === 'tramos') {
    const tramos = R.tramos_pool ?? []
    tramos.forEach((t, i) => {
      const desde = meta * t.desde
      const hasta = tramos[i + 1] ? meta * tramos[i + 1].desde : null
      if (ventas <= desde) return
      const base = (hasta === null ? ventas : Math.min(ventas, hasta)) - desde
      lineas.push({ texto: `${cop(base)} ${hasta === null ? `por encima del ${num(t.desde)} %` : `entre el ${num(t.desde)} % y el ${num(tramos[i + 1].desde)} %`}${conIva.value ? ` ÷ ${div.value}` : ''} × ${num(t.pct)} %`, monto: sinIva(base) * t.pct })
    })
  } else {
    lineas.push({ texto: `${cop(ventas - meta)} ${pasos(ventas - meta, 'pct_pool').replace(/ =$/, '')}`, monto: sinIva(ventas - meta) * R.pct_pool })
  }
  if (Number(R.bono_meta) > 0) lineas.push({ texto: 'Bono por llegar a la meta', monto: Number(R.bono_meta) })
  return { lineas, total: lineas.reduce((s, l) => s + l.monto, 0) }
}

/** Los ejemplos, con las cifras de hoy. Los montos de entrada son siempre los mismos. */
const ej = computed(() => {
  const R = r.value
  // Meta $40 M y $45 M vendidos: con tramos o bono, la cuenta de esa forma.
  const ejPool   = poolMensual(45_000_000, 40_000_000)
  const pool5M   = ejPool.total
  const indiv10M = sinIva(10_000_000) * R.pct_individual
  const parteVend = R.compartida_parte_vendedor
  const restBase  = R.iva_en_restauracion ? 2_000_000 / R.iva_divisor : 2_000_000
  const rest2M    = restBase * R.pct_restauracion
  const indep10M  = sinIva(10_000_000) * R.indep_pct_venta
  const bolson    = 6_000_000 * R.indep_pct_bolson
  const bolsonCU  = R.bolson_modo === 'se_reparte' ? bolson / 2 : bolson
  const almacen   = sinIva(10_000_000) * R.almacen_pct
  // Desde el 50/50 (2026-11-12): cada lado cobra sobre su mitad.
  const indepMitad = sinIva(10_000_000 * (1 - R.almacen_fraccion_meta)) * R.indep_pct_venta
  const franquicia = 6_000_000 * R.franquicia_pct
  const baseTarjeta = 10_000_000 - franquicia
  return {
    pool5M, poolCU: pool5M / 3, ejPool,
    ejPool50: poolMensual(50_000_000, 40_000_000),
    indiv10M,
    parteVend, compartidaVend: 10_000_000 * parteVend, compartidaComp: 10_000_000 * (1 - parteVend),
    compVendCom: sinIva(10_000_000 * parteVend) * R.pct_individual,
    compCompCom: sinIva(10_000_000 * (1 - parteVend)) * R.pct_individual,
    rest2M,
    restAutor: rest2M * R.parte_autor_restauracion, restOtro: rest2M * (1 - R.parte_autor_restauracion),
    indep10M, bolson, bolsonCU, totalIndep: indep10M + bolsonCU,
    almacen, almacenCU: almacen / 3, indepMitad, almacenMeta: 10_000_000 * R.almacen_fraccion_meta,
    franquicia, baseTarjeta, tarjetaCom: sinIva(baseTarjeta) * R.pct_individual,
    fv2: 10_000_000 * R.pct_individual,
    tri10M: sinIva(10_000_000) * R.pct_pool,
    triDeuda: sinIva(5_000_000) * R.pct_pool,
    triSinDeuda: sinIva(20_000_000) * R.pct_pool,
    anticipoFalta: indiv10M - 200_000,
  }
})

const SECCIONES = [
  { id: 'basico',        titulo: 'Lo básico',                          icono: LightBulbIcon },
  { id: 'cual',          titulo: '¿Cuál es mi caso?',                  icono: QuestionMarkCircleIcon },
  { id: 'meta',          titulo: 'Tienda con meta y equipo',           icono: BuildingStorefrontIcon },
  { id: 'individual',    titulo: 'Sin meta o tienda que no comparte',  icono: UserIcon },
  { id: 'compartida',    titulo: 'Venta compartida entre dos',         icono: UsersIcon },
  { id: 'restauracion',  titulo: 'Restauraciones',                     icono: WrenchScrewdriverIcon },
  { id: 'independiente', titulo: 'Independientes',                     icono: UserIcon },
  { id: 'almacen',       titulo: 'Venta compartida con otra tienda', icono: ArrowsRightLeftIcon },
  { id: 'tarjeta',       titulo: 'Pagos con tarjeta o Addi',           icono: CreditCardIcon },
  { id: 'fv2',           titulo: 'FV2 y "sin restar IVA"',             icono: DocumentTextIcon },
  { id: 'trimestral',    titulo: 'Tiendas trimestrales',               icono: ChartBarIcon },
  { id: 'equipo',        titulo: 'Equipo, reemplazos y traslados',     icono: ArrowsRightLeftIcon },
  { id: 'cuando',        titulo: '¿Cuándo queda lista para pagar?',    icono: CalendarDaysIcon },
  { id: 'pago',          titulo: 'Cómo se paga',                       icono: BanknotesIcon },
  { id: 'leer',          titulo: 'Cómo leer Listas y los Excel',       icono: DocumentTextIcon },
  { id: 'atrasados',     titulo: 'Si se atrasa el pago',               icono: ClockIcon },
  { id: 'anticipos',     titulo: 'Anticipos de bonificación',              icono: ReceiptPercentIcon },
  { id: 'abonos',        titulo: 'Abonos: pagar una parte',            icono: BanknotesIcon },
  { id: 'fuera',         titulo: 'Órdenes fuera de la bonificación de la tienda',             icono: ExclamationTriangleIcon },
  { id: 'preguntas',     titulo: 'Preguntas frecuentes',               icono: ExclamationTriangleIcon },
]

// Lo básico abierto de entrada: es lo que todos tienen que leer primero.
const abiertas = ref(new Set(['basico']))

function alternar(id) {
  const s = new Set(abiertas.value)
  s.has(id) ? s.delete(id) : s.add(id)
  abiertas.value = s
}

const todoAbierto = ref(false)
function alternarTodo() {
  todoAbierto.value = !todoAbierto.value
  abiertas.value = new Set(todoAbierto.value ? SECCIONES.map(s => s.id) : [])
}

/** Abre una sección y la trae a la vista (desde el índice o un enlace interno). */
async function ir(id) {
  abiertas.value = new Set([...abiertas.value, id])
  await nextTick()
  document.getElementById(`ayuda-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const titulo = id => SECCIONES.find(s => s.id === id)?.titulo
</script>

<template>
  <div class="ayuda-comisiones p-4 pantalla-media space-y-4 pb-24">
    <div class="flex items-center gap-2">
      <BotonAtras />
      <h2 class="text-lg font-bold text-gray-800 flex items-center gap-2">
        <QuestionMarkCircleIcon class="w-6 h-6 text-green-600" />
        Cómo funcionan las bonificaciones
      </h2>
    </div>

    <!-- En 30 segundos -->
    <div class="bg-white rounded-xl shadow-sm p-4 space-y-3">
      <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">En 30 segundos</p>
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
        <div class="rounded-lg border border-gray-100 p-3">
          <p class="text-xs font-semibold text-gray-800">Cómo se gana</p>
          <p class="text-[11px] text-gray-500 mt-1 leading-snug">
            En una tienda con meta, el equipo se reparte {{ r.formula_pool === 'tramos' ? 'un porcentaje por tramos' : `el ${pct('pct_pool')}` }} de lo que la tienda vende <b>por encima de la meta</b><template v-if="conIva"> (sin IVA)</template><template v-if="Number(r.bono_meta) > 0">, más un bono de {{ bonoTexto(r) }}</template>.
            Sin meta, cada uno cobra el {{ pct('pct_individual') }} de lo suyo.
          </p>
        </div>
        <div class="rounded-lg border border-gray-100 p-3">
          <p class="text-xs font-semibold text-gray-800">Cuándo se cobra</p>
          <p class="text-[11px] text-gray-500 mt-1 leading-snug">
            <b>{{ cuando.replace(/^el /, 'El ') }}</b> a la venta, si el cliente ya pagó <b>{{ mitadCobro }}</b> de la orden<template v-if="r.req_pagado_restauracion">
            (también en las restauraciones)</template>.
          </p>
        </div>
        <div class="rounded-lg border border-gray-100 p-3">
          <p class="text-xs font-semibold text-gray-800">Cómo se paga</p>
          <p class="text-[11px] text-gray-500 mt-1 leading-snug">
            Todo junto por persona, desde <b>Bonificaciones → Listas</b>. Si se juntan meses, primero el más viejo.
          </p>
        </div>
      </div>
    </div>

    <!-- Reglas distintas para una tienda o una persona: la ayuda explica la
         regla general, y sin esto alguien de esa tienda leería una cuenta que
         no es la suya. Solo le llegan a quien tiene Bonificaciones. -->
    <div v-if="excepciones.length" class="bg-white rounded-xl shadow-sm p-4 space-y-1.5">
      <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Este mes, para ti es distinto</p>
      <p v-for="(e, i) in excepciones" :key="i" class="text-[12px] text-gray-600">
        <b class="text-gray-800">{{ e.alcance === 'tienda' ? 'En tu tienda' : 'En tu caso' }}</b> · {{ e.regla }}: <b class="text-gray-800">{{ e.valor_texto }}</b>
      </p>
      <p class="nota">Lo de abajo es la regla general.</p>
    </div>

    <!-- Índice -->
    <div class="bg-white rounded-xl shadow-sm p-4">
      <div class="flex items-center justify-between mb-2">
        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Temas</p>
        <button type="button" @click="alternarTodo" class="text-[11px] font-semibold text-blue-600">
          {{ todoAbierto ? 'Cerrar todo' : 'Abrir todo' }}
        </button>
      </div>
      <div class="flex flex-wrap gap-1.5">
        <button
          v-for="s in SECCIONES" :key="s.id" type="button" @click="ir(s.id)"
          class="text-[11px] font-semibold rounded-full px-2.5 py-1 bg-gray-100 text-gray-600 hover:bg-gray-200"
        >{{ s.titulo }}</button>
      </div>
    </div>

    <!-- Secciones -->
    <section
      v-for="s in SECCIONES" :key="s.id" :id="`ayuda-${s.id}`"
      class="bg-white rounded-xl shadow-sm overflow-hidden scroll-mt-4"
    >
      <button type="button" @click="alternar(s.id)" class="w-full flex items-center justify-between gap-2 px-4 py-3 text-left">
        <span class="flex items-center gap-2 min-w-0">
          <component :is="s.icono" class="w-5 h-5 text-green-600 shrink-0" />
          <span class="text-sm font-semibold text-gray-800">{{ s.titulo }}</span>
        </span>
        <ChevronUpIcon v-if="abiertas.has(s.id)" class="w-4 h-4 text-gray-400 shrink-0" />
        <ChevronDownIcon v-else class="w-4 h-4 text-gray-400 shrink-0" />
      </button>

      <div v-if="abiertas.has(s.id)" class="ayuda px-4 pb-4 space-y-3 text-[13px] text-gray-600 leading-relaxed">

        <!-- ── Lo básico ─────────────────────────────────────────────── -->
        <template v-if="s.id === 'basico'">
          <p>Palabras que salen en toda la pantalla de Bonificaciones:</p>
          <dl class="space-y-2">
            <div><dt>Meta</dt><dd>Lo que una tienda tiene que vender en el mes. Se pone en Bonificaciones → Metas.</dd></div>
            <div><dt>Bonificación de la tienda</dt><dd>La plata que gana el equipo de una tienda cuando pasa la meta: {{ r.formula_pool === 'tramos' ? 'un porcentaje por tramos' : `el ${pct('pct_pool')}` }} de lo vendido por encima de la meta<template v-if="conIva">, sin IVA</template><template v-if="Number(r.bono_meta) > 0">, más un bono de {{ bonoTexto(r) }}</template>.</dd></div>
            <div v-if="conIva"><dt>÷ {{ div }}</dt><dd>Los precios traen IVA. Antes de sacar el porcentaje de una <b>venta</b> se le quita el IVA (se divide entre {{ div }}). A una restauración {{ r.iva_en_restauracion ? 'también' : 'no' }} se le quita.</dd></div>
            <div v-if="mismoPago"><dt>El {{ pct('req_pagado_pct') }}</dt><dd>Una venta solo cuenta (para la meta y para cobrar) cuando el cliente ya pagó al menos {{ mitadCobro }} de la orden.</dd></div>
            <div v-else><dt>Lo pagado</dt><dd>Una venta suma a la meta cuando el cliente pagó {{ mitadMeta }} de la orden, y se cobra cuando pagó {{ mitadCobro }}.</dd></div>
            <div><dt>Mes de venta</dt><dd>El mes en que se confirmó la orden, en hora de Colombia. Una cotización es venta del mes en que el cliente la aceptó.</dd></div>
            <div><dt>Día de pago</dt><dd>{{ cuando.replace(/^el /, 'El ') }} a la venta<template v-if="r.meses_espera === 1"> (venta de julio → {{ dia }} de agosto)</template>. En tiendas trimestrales, contando desde el cierre del trimestre.</dd></div>
          </dl>
          <p>Cada bonificación pasa por tres estados:</p>
          <div class="flex flex-wrap gap-1.5">
            <span class="chip bg-orange-100 text-orange-700">Pendiente: le falta algo</span>
            <span class="chip bg-green-100 text-green-700">Lista: se puede pagar</span>
            <span class="chip bg-gray-100 text-gray-600">Pagada: ya se entregó</span>
          </div>
          <p class="nota">Lo pagado queda congelado con el monto que se pagó. Lo que no se ha pagado se vuelve a calcular cada mañana (6:30) por si un cliente abonó, se canceló una orden o cambió un precio.</p>
          <p class="nota">Las órdenes <b>canceladas</b>, las cotizaciones y los borradores no cuentan para nada.</p>
        </template>

        <!-- ── ¿Cuál es mi caso? ────────────────────────────────────────── -->
        <template v-else-if="s.id === 'cual'">
          <p>Busca tu caso y abre su tema para ver el detalle:</p>
          <div class="space-y-2">
            <button v-for="c in [
                { caso: 'Trabajo en una tienda con meta y equipo (comparten)', como: porDias ? 'Parte de la bonificación de la tienda, igual para todos (por días)' : 'Parte de la bonificación de la tienda, en partes iguales', ir: 'meta' },
                { caso: 'Mi tienda no tiene meta o no comparte, o vendo sin estar en un equipo', como: `${pct('pct_individual')} de lo mío${conIva ? ', sin IVA' : ''}`, ir: 'individual' },
                { caso: 'Vendí con un compañero', como: ej.parteVend === 0.5 ? 'Cada uno sobre la mitad' : 'Cada uno sobre su parte', ir: 'compartida' },
                { caso: 'Hice una restauración', como: `${pct('pct_restauracion')} del valor${r.iva_en_restauracion ? ', sin IVA' : ', sin quitar IVA'}`, ir: 'restauracion' },
                { caso: 'Soy independiente', como: `${pct('indep_pct_venta')} de mis ventas + el bolsón de restauraciones`, ir: 'independiente' },
                { caso: 'Compartí una venta con otra tienda', como: 'La mitad para cada una, en meta y bonificación', ir: 'almacen' },
                { caso: 'El cliente pagó con tarjeta o Addi', como: `Se descuenta la franquicia (${pct('franquicia_pct')})`, ir: 'tarjeta' },
                { caso: 'Mi tienda es trimestral', como: 'Se mide y se paga cada 3 meses', ir: 'trimestral' },
              ]" :key="c.ir + c.caso" type="button" @click="ir(c.ir)"
              class="w-full text-left rounded-lg border border-gray-100 px-3 py-2 hover:bg-gray-50">
              <p class="text-xs font-semibold text-gray-800">{{ c.caso }}</p>
              <p class="text-[11px] text-gray-500">{{ c.como }} · <span class="text-blue-600 font-semibold">Ver {{ titulo(c.ir) }}</span></p>
            </button>
          </div>
        </template>

        <!-- ── Tienda con meta ──────────────────────────────────────────── -->
        <template v-else-if="s.id === 'meta'">
          <p>En una tienda con meta que <b>comparte</b> la bonificación, la bonificación no es de cada venta sino de la <b>tienda</b>: el equipo se reparte lo que la tienda vende por encima de la meta.</p>
          <div class="formula">Pool = (ventas de la tienda − meta) {{ cuentaPool(r, { espacio: true }) }}</div>
          <p v-if="r.formula_pool === 'tramos'">Por tramos: cada tramo paga su porcentaje solo sobre lo que se vendió dentro de él. Pasar a un tramo más alto no cambia lo que ya se ganó en los de abajo.</p>
          <p v-if="Number(r.bono_meta) > 0">El mes que la tienda llega a la meta, el equipo se lleva además un <b>bono de {{ bonoTexto(r) }}</b>, que se reparte igual que el pool.</p>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Meta $40.000.000. La tienda vendió $45.000.000 (con {{ pagadaMeta }}).</p>
            <p v-if="poolDeSiempre(r)">Por encima de la meta: $5.000.000 {{ pasos(5_000_000, 'pct_pool') }} <b>{{ cop(ej.pool5M) }}</b> de pool.</p>
            <template v-else>
              <p v-for="(l, i) in ej.ejPool.lineas" :key="i">{{ l.texto }} = {{ cop(l.monto) }}</p>
              <p>Bonificación de la tienda: <b>{{ cop(ej.pool5M) }}</b>.<template v-if="r.formula_pool === 'tramos'"> Con $50.000.000 serían {{ cop(ej.ejPool50.total) }}.</template></p>
            </template>
            <p>Tres personas en el equipo todo el mes: <b>{{ cop(ej.poolCU) }}</b> cada una.</p>
          </div>
          <p v-if="!poolDeSiempre(r)" class="nota">Los tramos y el bono son solo de las tiendas que liquidan cada mes. En las trimestrales la bonificación de la tienda es {{ cuenta('pct_pool') }} sobre lo que pasa de la meta.</p>
          <p><b>Todos cobran lo mismo</b> ({{ porDias ? 'según los días que estuvieron' : 'en partes iguales, sin mirar los días' }}), venda cada uno mucho, poco o nada. Quien no vendió nada ese mes también cobra su parte: sale en un renglón "parte del equipo".</p>
          <p><b>Lo pagado se mira en la tienda, no en cada persona.</b> Para la meta y para la bonificación de la tienda solo cuentan las ventas cuyo cliente ya pagó {{ mitadMeta }}, las venda quien las venda.</p>
          <div v-if="r.meta_req_pagado_pct === 0.5" class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Una tienda vendió $49 millones, pero con el 50 % pagado solo $39 millones. La meta era $40 millones: <b>no llegó y la bonificación de la tienda es $0</b>, aunque "vendió más que la meta".</p>
            <p>Si después un cliente paga la mitad y la tienda pasa la meta, la bonificación de la tienda aparece. Si alguien ya había cobrado, solo sale <b>la diferencia</b>.</p>
          </div>
          <p>Si la tienda no llega a la meta ese mes, la bonificación de la tienda es <b>$0</b> y no hay nada que repartir (en las mensuales no se arrastra deuda; en las trimestrales sí, ver <a @click.prevent="ir('trimestral')" href="#">Tiendas trimestrales</a>).</p>
          <p class="nota">A la meta le suma el valor que bonifica cada venta: sin lo que se llevó la franquicia de la tarjeta, y solo su parte si la venta es compartida. Las restauraciones no le suman (salvo en una tienda donde se cambió esa regla). {{ laParte(r.almacen_fraccion_meta, { espacio: true }).replace(/^./, c => c.toUpperCase()) }} de lo que comparte un independiente sí (ver <a @click.prevent="ir('almacen')" href="#">Independiente que comparte</a>).</p>
          <p class="nota">Quien vende en la tienda sin estar en su equipo (ni cubriendo a nadie) cobra el {{ pct('pct_individual') }} de lo suyo por fuera del pool. Sus ventas sí empujan la meta de la tienda.</p>
        </template>

        <!-- ── Individual ───────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'individual'">
          <p>Cada quien cobra sobre lo que vendió, sin bonificación de la tienda ni reparto, cuando:</p>
          <ul>
            <li>Su tienda <b>no tiene meta</b> ese mes.</li>
            <li>Su tienda está marcada para que <b>cada quien cobre lo suyo</b> (no comparte), aunque tenga meta.</li>
            <li>Vende en una tienda con meta sin ser de su equipo ni estar cubriendo a nadie.</li>
          </ul>
          <div class="formula">Bonificación = valor de la venta {{ cuenta('pct_individual') }}</div>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Venta de $10.000.000 {{ pasos(10_000_000, 'pct_individual') }} <b>{{ cop(ej.indiv10M) }}</b>.</p>
          </div>
          <p>No depende de ninguna meta: queda lista {{ cuando }} si el cliente pagó {{ mitadCobro }}.</p>
          <p class="nota">Lo que decide si es individual es la tienda de la persona (la de su perfil), no la tienda que se escogió en la orden.</p>
        </template>

        <!-- ── Compartida ───────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'compartida'">
          <p v-if="ej.parteVend === 0.5">Cuando dos asesores hacen la venta juntos, la orden se parte <b>por la mitad</b>: cada uno bonifica sobre la mitad, con las reglas de su propia tienda.</p>
          <p v-else>Cuando dos asesores hacen la venta juntos, quien la registró bonifica sobre el <b>{{ pct('compartida_parte_vendedor') }}</b> y el compañero sobre el resto, cada uno con las reglas de su propia tienda.</p>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p v-if="ej.parteVend === 0.5">Venta compartida de $10.000.000: a cada uno le cuentan $5.000.000.</p>
            <p v-else>Venta compartida de $10.000.000: a quien la registró le cuentan {{ cop(ej.compartidaVend) }} y al compañero {{ cop(ej.compartidaComp) }}.</p>
            <p v-if="ej.parteVend === 0.5">Si los dos cobran el {{ pct('pct_individual') }} directo: $5.000.000 {{ cuenta('pct_individual') }} = <b>{{ cop(ej.compVendCom) }}</b> cada uno.</p>
            <p v-else>Si los dos cobran el {{ pct('pct_individual') }} directo: <b>{{ cop(ej.compVendCom) }}</b> y <b>{{ cop(ej.compCompCom) }}</b>.</p>
            <p>Si uno está en una tienda con meta, su parte suma a la meta de su tienda y cobra por la bonificación de la tienda.</p>
          </div>
          <p class="nota">Lo pagado se mide contra la orden entera, no contra la parte de cada uno: el cliente tiene que haber pagado {{ mitadCobro }} de los $10.000.000.</p>
          <p class="nota">La parte de cada uno puede ser otra en algunas tiendas o para algunas personas (Bonificaciones → Reglas).</p>
          <p><b>Con alguien que no es de ventas</b> (un conductor o alguien del taller que ayudó a cerrarla, marcado en Trabajadores como "Apto para compartir ventas"): esa persona no es de ninguna tienda, así que cobra el {{ pct('pct_individual') }} directo sobre su parte y <b>su parte no suma a la meta de nadie</b>. La parte de quien la registró va a su tienda como siempre. Igual si la vende sola ("Apto para ventas"): cobra el {{ pct('pct_individual') }} de la venta y no suma a la meta de la tienda donde se hizo.</p>
        </template>

        <!-- ── Restauraciones ───────────────────────────────────────────── -->
        <template v-else-if="s.id === 'restauracion'">
          <p>Una restauración se paga distinto a una venta:</p>
          <ul>
            <li v-if="r.iva_en_restauracion"><b>{{ pct('pct_restauracion') }} del valor sin IVA.</b></li>
            <li v-else><b>{{ pct('pct_restauracion') }} del valor, sin quitar el IVA</b> (es mano de obra).</li>
            <li v-if="r.req_pagado_restauracion"><b>Espera el pago, igual que una venta:</b> queda lista {{ cuando }} si el cliente ya pagó {{ mitadCobro }} de la restauración. Si todavía no, queda pendiente hasta que lo pague.</li>
            <li v-else><b>No espera el pago del cliente:</b> queda lista {{ cuando }}.</li>
            <template v-if="r.restauracion_ayuda_meta">
              <li><b>Si las ventas solas llegan a la meta:</b> la restauración va aparte, con su {{ pct('pct_restauracion') }} sin quitarle el IVA, y la bonificación de la tienda sale solo de las ventas.</li>
              <li><b>Si las ventas no llegan pero con las restauraciones sí:</b> ese mes las restauraciones cuentan como ventas: entran a la bonificación de la tienda con el IVA quitado y no se pagan aparte.</li>
              <li><b>Si ni con ellas se llega:</b> no se paga nada, tampoco las restauraciones.</li>
            </template>
            <li v-else><b>No suma a la meta ni entra al pool.</b></li>
            <li v-if="!r.restauracion_espera_meta && !r.restauracion_ayuda_meta"><b>Se paga aunque la tienda no llegue a la meta:</b> la meta frena la bonificación de la tienda, no la restauración.</li>
            <li v-else-if="r.restauracion_espera_meta"><b>Espera la meta:</b> solo se paga si la tienda llegó a la meta de ese mes (o del trimestre).</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Restauración de $2.000.000<template v-if="r.iva_en_restauracion"> ÷ {{ div }}</template> → {{ pct('pct_restauracion') }} = <b>{{ cop(ej.rest2M) }}</b>.</p>
            <p v-if="r.reparto_restauracion === 'autor_primero'">En una tienda que comparte, quien la hizo se lleva el {{ pct('parte_autor_restauracion') }} de eso ({{ cop(ej.restAutor) }}) y el resto ({{ cop(ej.restOtro) }}) se reparte entre los demás que estaban en la tienda <b>ese día</b>.</p>
            <p v-else>En una tienda que comparte, ese {{ pct('pct_restauracion') }} es del equipo que estaba en la tienda <b>ese día</b>: con dos personas, {{ cop(ej.rest2M / 2) }} cada una.</p>
            <p>Quien trabaja por su cuenta (tienda que no comparte, sin meta) cobra los {{ cop(ej.rest2M) }} completos.</p>
          </div>
          <p class="nota">Toda restauración también le suma al bolsón de los independientes (ver <a @click.prevent="ir('independiente')" href="#">Independientes</a>). Eso no le quita nada a la tienda: la tienda cobra su {{ pct('pct_restauracion') }} por su lado.</p>
          <p class="nota">En una tienda donde se encendió "Las restauraciones cuentan como ventas", la restauración suma a la meta y entra a la bonificación de la tienda como una venta más, y ya no se paga aparte.</p>
          <p class="nota">Una orden cuenta como restauración cuando todos sus productos son restauración. Si mezcla venta y restauración, va como venta.</p>
        </template>

        <!-- ── Independientes ───────────────────────────────────────────── -->
        <template v-else-if="s.id === 'independiente'">
          <p>Los independientes no tienen meta ni pool. Cobran un porcentaje fijo:</p>
          <ul>
            <li><b>Sus ventas:</b> {{ pct('indep_pct_venta') }} de lo suyo<template v-if="conIva">, sin IVA</template>, solo para quien vendió.</li>
            <li v-if="r.bolson_modo === 'se_reparte'"><b>Restauraciones (bolsón):</b> se suman todas las restauraciones del mes, de cualquier independiente<template v-if="r.bolson_incluye_almacenes"> y también las de los almacenes</template>. El {{ pct('indep_pct_bolson') }} de ese bolsón <b>se reparte en partes iguales</b> entre los independientes que entran al bolsón.</li>
            <li v-else><b>Restauraciones (bolsón):</b> se suman todas las restauraciones del mes, de cualquier independiente<template v-if="r.bolson_incluye_almacenes"> y también las de los almacenes</template>. <b>Cada</b> independiente del bolsón cobra el {{ pct('indep_pct_bolson') }} de ese bolsón <b>completo</b> (no la mitad).</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Un independiente vendió $10.000.000 → cobra <b>{{ cop(ej.indep10M) }}</b> de sus ventas.</p>
            <p v-if="r.bolson_modo === 'se_reparte'">En el mes hubo $6.000.000 en restauraciones (de todos) → bolsón al {{ pct('indep_pct_bolson') }} = {{ cop(ej.bolson) }}, entre dos: cada uno cobra <b>{{ cop(ej.bolsonCU) }}</b>.</p>
            <p v-else>En el mes hubo $6.000.000 en restauraciones (de todos) → bolsón al {{ pct('indep_pct_bolson') }} = {{ cop(ej.bolson) }}. Cada independiente del bolsón cobra <b>{{ cop(ej.bolsonCU) }}</b>.</p>
            <p>Total de quien hizo la venta: {{ cop(ej.totalIndep) }}.</p>
          </div>
          <p>Se pagan <b>el mes completo desde su tarjeta</b>, no orden por orden. Las ventas y las restauraciones esperan {{ pagadaCobro }} y el día {{ dia }}. Al bolsón solo entran las restauraciones con {{ pagadaCobro }}.</p>
          <p class="nota">Si comparte la venta con una tienda, desde el 12 de noviembre de 2026 el independiente cobra el {{ pct('indep_pct_venta') }} sobre <b>su mitad</b> y la tienda sobre la otra (siguiente tema). Lo vendido antes de esa fecha sigue como se vendió: el {{ pct('indep_pct_venta') }} sobre la venta entera.</p>
          <p v-if="r.restauracion_compartida_persona === 'cinco_cada_uno'" class="nota">Si comparte una <b>restauración con otra persona</b> (un vendedor o un supervisor, no una tienda), la restauración entra <b>entera</b> al bolsón y esa persona cobra su propio {{ pct('pct_restauracion_compartida_persona') }} de la restauración entera, solo para ella: no se reparte con su tienda ni le suma a la meta. Ejemplo: un independiente comparte una restauración de $2.000.000 con un supervisor → cada independiente del bolsón cobra {{ cop(2000000 * r.indep_pct_bolson) }} y el supervisor {{ cop(2000000 * r.pct_restauracion_compartida_persona) }}. Si la comparte con otro independiente que ya cobra del bolsón, no se le paga dos veces.</p>
          <p v-else class="nota">Si comparte una <b>restauración con otra persona</b> (no con una tienda), se parte por la mitad como una venta: al bolsón entra la mitad y la otra persona cobra sobre la otra mitad.</p>
          <p class="nota">A un independiente se le puede sacar del bolsón, o darle otro porcentaje, en Bonificaciones → Reglas.</p>
        </template>

        <!-- ── Independiente + almacén ──────────────────────────────────── -->
        <template v-else-if="s.id === 'almacen'">
          <p>Cualquiera puede compartir una venta con otra tienda (la tienda le pasó el cliente o lo atendió): un independiente, un vendedor de tienda o un supervisor. Desde el 12 de noviembre de 2026 es <b>{{ laParte(r.almacen_fraccion_meta) }} para cada lado</b>, en la meta y en la bonificación; nada se paga dos veces:</p>
          <ul>
            <li>A la <b>meta y a las ventas de la otra tienda le suma {{ laParte(r.almacen_fraccion_meta, { espacio: true }) }}</b> de la venta. Si la tienda tiene meta, esa mitad la paga su bonificación de la tienda, como cualquier venta suya.</li>
            <li>Si la tienda no tiene meta, o es una <b>restauración</b> (que no suma a la meta) de alguien de tienda, la tienda cobra el {{ pct('almacen_pct') }} sobre su mitad<template v-if="conIva"> (a la venta se le quita el IVA; a la restauración {{ r.iva_en_restauracion ? 'también' : 'no' }})</template>, repartido entre el equipo de ese día.</li>
            <li>Quien vendió cobra sobre <b>la otra mitad</b>: el independiente con su {{ pct('indep_pct_venta') }}; el de tienda, en su tienda como cualquier venta suya.</li>
            <li><b>Restauración de un independiente: caso aparte, no va 50/50.</b> Entra entera al bolsón (cada independiente cobra su {{ pct('indep_pct_bolson') }} del bolsón) y el almacén cobra su {{ pct('almacen_pct') }} de la restauración entera, repartido entre su equipo.</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Un independiente vende $10.000.000 compartido con una tienda.</p>
            <p>A la meta y a las ventas de esa tienda le suman {{ cop(ej.almacenMeta) }}: los paga su bonificación de la tienda si pasa la meta. El independiente: {{ pct('indep_pct_venta') }} de su mitad<template v-if="conIva"> ÷ {{ div }}</template> = <b>{{ cop(ej.indepMitad) }}</b>.</p>
          </div>
          <p class="nota">Lo que un independiente compartió antes del 12 de noviembre de 2026 sigue con la regla de entonces: el almacén cobraba su {{ pct('almacen_pct') }} sobre la venta entera (en el ejemplo, {{ cop(ej.almacen) }}) además de la mitad en la meta, y el independiente su {{ pct('indep_pct_venta') }} sobre la venta entera.</p>
        </template>

        <!-- ── Tarjeta ──────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'tarjeta'">
          <p>De cada peso que se cobra con <b>{{ medios }}</b>, la franquicia se queda el <b>{{ pct('franquicia_pct') }}</b>. Esa plata nunca llega a la caja, así que nadie bonifica sobre ella.</p>
          <div class="formula">Base = valor de la orden − (pagado con {{ medios }} × {{ pct('franquicia_pct') }})</div>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo (pago mixto)</p>
            <p>Orden de $10.000.000: el cliente pagó $4.000.000 en efectivo y $6.000.000 con tarjeta.</p>
            <p>Franquicia: $6.000.000 × {{ pct('franquicia_pct') }} = {{ cop(ej.franquicia) }} → base {{ cop(ej.baseTarjeta) }}.</p>
            <p>Con el {{ pct('pct_individual') }} directo: {{ cop(ej.baseTarjeta) }} {{ cuenta('pct_individual') }} = <b>{{ cop(ej.tarjetaCom) }}</b> (en vez de {{ cop(ej.indiv10M) }}).</p>
          </div>
          <p>Solo se descuenta lo que de verdad se pagó con tarjeta. Si el cliente todavía no ha pagado con tarjeta, no se descuenta nada; el día que lo haga, la bonificación se ajusta sola.</p>
          <p class="nota">Esto también baja lo que la venta le suma a la meta de la tienda. Y aplica igual a independientes y a tiendas.</p>
          <p class="nota">Aparte de la bonificación: pagar con tarjeta, Addi u "otro" hace perder el descuento condicionado de la orden (ese descuento solo vale en efectivo o transferencia). Eso cambia el total de la orden, y con él la bonificación.</p>
        </template>

        <!-- ── FV2 ──────────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'fv2'">
          <p>Las FV2 (órdenes con descuento especial) llevan su propia numeración, pero bonifican con las mismas reglas que cualquier venta.</p>
          <template v-if="!r.iva_en_fv2 && conIva">
            <p>A <b>ninguna FV2</b> se le quita el IVA: el porcentaje se saca del valor <b>entero</b>, para quien la vendió, para quien la comparte y para el almacén que ayudó.</p>
            <div class="ejemplo">
              <p class="ej-titulo">Ejemplo</p>
              <p>FV2 de $10.000.000 → {{ pct('pct_individual') }} = <b>{{ cop(ej.fv2) }}</b> (en vez de {{ cop(ej.indiv10M) }}).</p>
            </div>
            <p>En una tienda con meta, la FV2 suma a la meta con lo que vale, como cualquier venta. En la bonificación de la tienda, a las ventas normales se les quita el IVA y a la FV2 no.</p>
            <p class="nota">Así desde octubre de 2026. Lo que ya se había pagado antes se queda como se pagó.</p>
          </template>
          <template v-else>
            <p>Si una FV2 está marcada <b>"sin restar IVA"</b> y quien la vendió cobra el {{ pct('pct_individual') }} directo, el porcentaje se saca del valor <b>entero</b>:</p>
            <div class="ejemplo">
              <p class="ej-titulo">Ejemplo</p>
              <p>FV2 de $10.000.000 sin restar IVA → {{ pct('pct_individual') }} = <b>{{ cop(ej.fv2) }}</b> (en vez de {{ cop(ej.indiv10M) }}).</p>
            </div>
            <p class="nota">La marca solo le sirve a quien vendió la orden y solo en el porcentaje directo. Si la venta va por la bonificación de una tienda, se mezcla con las demás y no cambia nada. Al covendedor o al almacén que ayudó se les paga con la regla de siempre.</p>
          </template>
        </template>

        <!-- ── Trimestral ───────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'trimestral'">
          <p>Algunas tiendas no se miden cada mes sino cada <b>trimestre</b>: ene–mar, abr–jun, jul–sep, oct–dic. Se marca en Metas → "Se liquida" o, con fecha, en Reglas → "Cada cuánto se liquida" (solo puede empezar el primer mes de un trimestre, para que ninguno quede partido).</p>
          <ul>
            <li>La meta es la misma cada mes y hay que cumplir <b>los 3 meses</b>.</li>
            <li>Lo que le sobra a un mes paga lo que le falta a otro del mismo trimestre.</li>
            <li v-if="r.arrastra_deuda_trimestre">Si el trimestre entero no llega, no bonifica y <b>la deuda pasa al trimestre siguiente</b>.</li>
            <li v-else>Si el trimestre entero no llega, no bonifica. <b>La deuda no pasa</b>: cada trimestre arranca de cero.</li>
            <li>Se cobra {{ cuando }} al cierre<template v-if="r.meses_espera === 1">: lo de jul–sep, el {{ dia }} de octubre</template>. Solo cuentan las ventas hechas dentro del trimestre; las de octubre son del trimestre nuevo.</li>
            <li>Si el trimestre <b>llegó a la meta</b>, hasta el día en que se paga siguen contando los abonos que completen {{ mitadMeta }} de una venta del trimestre, igual que en las tiendas mensuales. En cuanto se le paga a alguien, queda fijo.</li>
            <li>Si <b>no llegó a la meta</b>, el día de pago queda fijo<template v-if="r.arrastra_deuda_trimestre">: esa deuda pasa tal cual al trimestre siguiente</template>.</li>
            <li>La bonificación del trimestre se reparte {{ porDias ? 'por los días que estuvo cada quien en los 3 meses' : 'en partes iguales entre el equipo' }}.</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo (meta $40 millones)</p>
            <p>Julio $60 M (sobran 20), agosto $20 M (faltan 20, los paga julio), septiembre $50 M (sobran 10).</p>
            <p>Bonifica lo que sobra al final: $10.000.000 {{ cuenta('pct_pool') }} = <b>{{ cop(ej.tri10M) }}</b>.</p>
          </div>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo con deuda</p>
            <template v-if="r.arrastra_deuda_trimestre">
              <p>Jul–sep: $105 M contra $120 M → faltan $15 M → no bonifica; pasan $15 M de deuda.</p>
              <p>Oct–dic: $140 M contra $120 M → sobran $20 M − $15 M de deuda = $5 M → <b>{{ cop(ej.triDeuda) }}</b>.</p>
            </template>
            <template v-else>
              <p>Jul–sep: $105 M contra $120 M → faltan $15 M → no bonifica. La deuda no pasa.</p>
              <p>Oct–dic: $140 M contra $120 M → sobran $20 M → <b>{{ cop(ej.triSinDeuda) }}</b>.</p>
            </template>
          </div>
          <p class="nota">Solo cuentan las ventas con {{ pagadaMeta }}. Los anticipos de los 3 meses se descuentan juntos al pagar el trimestre.</p>
        </template>

        <!-- ── Equipo ───────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'equipo'">
          <p>Entre quiénes se reparte lo de una tienda lo dice el <b>equipo</b> de cada tienda, en Bonificaciones → Metas. Se arrastra de mes a mes hasta que alguien lo cambie. Tener la tienda como sede en el perfil no mete a nadie en el reparto.</p>
          <template v-if="porVentas">
            <p><b>Reemplazos:</b> cuando alguien se va unos días (vacaciones, incapacidad) y otro lo cubre, el que llega <b>no entra a la bonificación de la tienda</b>: cobra el {{ pct('pct_reemplazo') }} de lo que vendió en esa tienda esos días{{ conIva ? `, sin IVA (÷ ${div})` : '' }}, con el mismo pago del cliente y el mismo día de pago. Esas ventas no suman a la meta ni a la bonificación de la tienda, para no pagarlas dos veces.</p>
            <p>El cubierto pierde esos días y su parte se reparte entre los que sí estaban.</p>
            <div class="ejemplo">
              <p class="ej-titulo">Ejemplo</p>
              <p>Bonificación de la tienda de {{ cop(ej.pool5M) }} en una tienda. Equipo: A, B y C. D cubre a C del 16 al 30 de septiembre y vende {{ cop(10000000) }} esos días.</p>
              <p v-if="porDias">Días: A 30, B 30, C 15 (total 75). A y B: <b>{{ cop(ej.pool5M * 30 / 75) }}</b> cada uno; C: <b>{{ cop(ej.pool5M * 15 / 75) }}</b>.</p>
              <p v-else>Son 3 en el reparto: <b>{{ cop(ej.pool5M / 3) }}</b> cada uno.</p>
              <p>D: {{ cop(10000000) }} {{ pasos(10000000, 'pct_reemplazo') }} <b>{{ cop(sinIva(10000000) * r.pct_reemplazo) }}</b>.</p>
            </div>
          </template>
          <p v-else-if="porDias"><b>Reemplazos:</b> cuando alguien se va unos días (vacaciones, incapacidad) y otro lo cubre, el que llega ocupa su puesto. La bonificación de la tienda se reparte por días: el que cubre pesa los días que cubrió y el cubierto pierde esos mismos días.</p>
          <p v-else><b>Reemplazos:</b> cuando alguien se va unos días (vacaciones, incapacidad) y otro lo cubre, el que llega entra al reparto. La bonificación de la tienda va en partes iguales: cada uno de los que estuvieron ese mes se lleva lo mismo, sin mirar los días.</p>
          <div v-if="!porVentas" class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Bonificación de la tienda de {{ cop(ej.pool5M) }} en una tienda. Equipo: A, B y C. D cubre a C del 16 al 30 de septiembre.</p>
            <template v-if="porDias">
              <p>Días: A 30, B 30, C 15, D 15 (total 90).</p>
              <p>A y B: <b>{{ cop(ej.pool5M * 30 / 90) }}</b> cada uno. C y D: <b>{{ cop(ej.pool5M * 15 / 90) }}</b> cada uno.</p>
            </template>
            <p v-else>Son 4 en el mes: <b>{{ cop(ej.pool5M / 4) }}</b> cada uno.</p>
          </div>
          <p><b>Traslados:</b> si alguien se cambia de tienda para quedarse, no cubre a nadie: desde ese día es uno más del equipo nuevo. Se hace solo al cambiarle la tienda en Usuarios. Para cubrir unos días no se cambia la tienda del perfil: se registra el reemplazo.</p>
          <p><b>Ventas digitales:</b> lo que se cierra por WhatsApp, Instagram, Facebook o la página cuenta para la tienda <b>de quien la cerró</b>. Lo del mostrador cuenta para la tienda de la orden.</p>
          <p class="nota">Al registrar o corregir un reemplazo, o al cambiar el equipo, los repartos sin pagar de ese mes se rehacen solos. Lo pagado no se toca.</p>
          <p class="nota">Cuando una tienda se cierra, desde el mes siguiente deja de arrastrar meta y equipo.</p>
        </template>

        <!-- ── Cuándo ───────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'cuando'">
          <p>Una bonificación pasa a <b>Lista</b> cuando se cumple todo lo de su caso:</p>
          <div class="space-y-2">
            <div v-for="c in [
                { caso: 'Venta en tienda con meta (pool)', req: [`El cliente pagó ${mitadCobro}`, `Llegó el ${dia}`, 'La tienda llegó a la meta'] },
                { caso: 'Parte del equipo (no vendió)', req: [`Llegó el ${dia}`, 'La tienda llegó a la meta'] },
                { caso: `Venta al ${pct('pct_individual')} directo`, req: [`El cliente pagó ${mitadCobro}`, `Llegó el ${dia}`] },
                { caso: 'Restauración', req: r.req_pagado_restauracion ? [`El cliente pagó ${mitadCobro}`, `Llegó el ${dia}`] : [`Llegó el ${dia}`] },
                { caso: 'Venta de independiente', req: [`El cliente pagó ${mitadCobro}`, `Llegó el ${dia}`] },
                { caso: 'Tienda trimestral', req: [`El cliente pagó ${mitadCobro}`, `Llegó el ${dia} después del cierre`, r.arrastra_deuda_trimestre ? 'El trimestre cubrió la meta y la deuda' : 'El trimestre cubrió la meta'] },
              ]" :key="c.caso" class="rounded-lg border border-gray-100 px-3 py-2">
              <p class="text-xs font-semibold text-gray-800">{{ c.caso }}</p>
              <div class="flex flex-wrap gap-1 mt-1">
                <span v-for="r in c.req" :key="r" class="chip bg-gray-100 text-gray-600">{{ r }}</span>
              </div>
            </div>
          </div>
          <p class="nota">Estas tres condiciones de la bonificación de la tienda (el pago del cliente, el día de pago y la meta) son reglas del negocio y no cambian.</p>
        </template>

        <!-- ── Pago ─────────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'pago'">
          <ul>
            <li>El <b>{{ dia }}</b> llega un aviso a los supervisores con acceso a bonificaciones: cuántas personas, el total, lo que se descuenta de anticipos y lo que hay que entregar.</li>
            <li>En <b>Bonificaciones → Listas</b> sale una tarjeta por persona con todo lo que tiene listo. Se paga <b>todo junto por persona</b>, no orden por orden.</li>
            <li>Al pagar, el sistema le descuenta los anticipos que deba y muestra un <b>recibo</b>: bonificación, anticipo y lo que se entrega.</li>
            <li>El botón <b>Comprobante para firmar</b> (en la tarjeta de la persona) muestra la hoja como sale en papel: se marcan los meses que se van a pagar, se <b>imprime</b> o se guarda en PDF, y la firman quien paga y quien recibe. Dice cada mes, lo que se descuenta, el total y lo que queda pendiente. Verlo o imprimirlo no marca nada como pagado.</li>
            <li>El de algo <b>ya pagado</b> sale en el recibo y, después, en <b>Pagadas → Comprobante</b>: trae todo lo que se le pagó ese día.</li>
            <li>Un pago marcado por error se puede <b>deshacer</b> desde la bonificación pagada (pide motivo). Lo descontado de anticipos vuelve a deberse.</li>
            <li>Todo queda en el <b>historial</b>: quién pagó, quién deshizo, quién cambió metas, equipos o reemplazos.</li>
          </ul>
          <p class="nota"><b>Recalcular</b> pone al día los montos guardados (tarda unos minutos; el botón dice en qué va). El sistema lo hace solo cada mañana a las 6:30, y si un recálculo se corta a mitad (por ejemplo, porque el servidor se reinició) lo vuelve a correr solo.</p>
          <p class="nota">Listas no espera al recálculo: calcula al abrirse, así que lo que dice es lo que se paga.</p>
        </template>

        <!-- ── Leer Listas y los Excel ──────────────────────────────────── -->
        <template v-else-if="s.id === 'leer'">
          <p>En <b>Listas</b>, cada mes de cada persona se abre y dice <b>de dónde sale</b> lo que se le paga:</p>
          <ul>
            <li>La bonificación de la tienda con su cuenta, su parte por los días que estuvo, y si es poco, por qué (pocos días, un traslado, un reemplazo).</li>
            <li><b>Todas las órdenes de la tienda</b> que ya cuentan, las haya vendido quien las haya vendido: cada una dice si es suya o de qué compañero y cuánto le da. Sumadas dan su parte de la bonificación de la tienda. Las restauraciones y lo que se paga por otro camino van debajo, aparte.</li>
            <li>En una tienda trimestral, cada mes del trimestre con lo que pasó o le faltó a la meta, y por qué un mes cobra aunque solo no haya llegado.</li>
            <li>Por qué cobra individual (la tienda no reparte, no tiene meta o no era de su equipo), restauraciones, lo sacado de la bonificación de la tienda y su motivo.</li>
            <li>Cada orden que todavía no entra y cuánto le falta para {{ mitadCobro }}, o si ya pagó pero la tienda no llegó a la meta.</li>
            <li>Lo que vendió en una tienda donde no hubo bonificación, con el porqué; abajo, todas las <b>tiendas sin bonificación</b> en ese pago.</li>
          </ul>
          <p>El botón <b>Excel</b> deja escoger:</p>
          <ul>
            <li><b>Lo que se va a pagar</b>: lo mismo de Listas, con una hoja de <b>Comprobantes</b> (una persona por página, para imprimir, entregar y firmar, con cada anticipo y abono que se le descuenta), <b>Por cobrar</b> (lo que falta cobrar a los clientes para que esas ventas entren) y <b>Sin bonificación</b>.</li>
            <li><b>Pagos pendientes</b>: el estado de cuenta de cada persona. Mes por mes, cuánto le toca, cuánto ya se le dio en abonos y anticipos (con la fecha), cuánto falta entregarle y desde cuándo está atrasado. También lo que todavía no se puede pagar y por qué. Sirve cuando se juntan meses atrasados o se dieron abonos y falta una parte. Para mandárselo a alguien, en "Una tienda o un independiente" o en "Una persona" se escoge <b>Pagos pendientes</b> y sale solo lo de esa tienda o esa persona.</li>
            <li><b>Un mes completo</b>: cualquier mes, entero, con cada orden y su cuenta.</li>
            <li><b>Una tienda o un independiente, para mandárselo</b>: una tienda en un mes, para mandárselo al equipo. Una hoja por persona con lo que se le paga, si ya está listo, si ya se pagó o si no se paga, y por qué: sus días, quién la cubrió, las órdenes sin {{ mitadCobro }}, la tarjeta y la cuenta del pool. Cada independiente sale solo (no es de ninguna tienda): sus ventas, el bolsón de restauraciones con cada una y si ya entra.</li>
            <li><b>Una persona, para mandárselo</b>: solo lo de una persona en el mes. Si estuvo en dos tiendas (cubrió a alguien en otra), un resumen con el total y una hoja por tienda. En el Excel de cada tienda sigue saliendo igual.</li>
            <li><b>Cómo va el mes</b>: el mes en curso, <b>estimado</b> (en ámbar): cuánto le falta a cada tienda y qué hay por cobrar.</li>
          </ul>
          <p class="nota">Los textos de Listas y de los Excel salen de las mismas reglas que el cálculo: si se cambia una regla, dicen lo nuevo.</p>
        </template>

        <!-- ── Atrasados ────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'atrasados'">
          <p>Si un día de pago no se pagó, el mes siguiente se juntan dos meses. Listas los muestra juntos y separados:</p>
          <ul>
            <li>Arriba sale un aviso rojo con cuánto quedó sin pagar y desde qué fecha.</li>
            <li>Cada persona tiene un <b>bloque por mes</b>: "Atrasada · tocaba el {{ dia }} oct" o "Toca el {{ dia }} nov".</li>
            <li>Un botón paga todo, <b>siempre del mes más viejo al más nuevo</b>, y deja un recibo por mes.</li>
            <li>Si se quiere pagar <b>un mes y después el otro</b>, el botón <b>"Pagar solo (el mes más viejo)"</b> paga únicamente ese mes; lo demás sigue en Listas.</li>
            <li>No se puede pagar un mes si hay uno más viejo listo sin pagar.</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">¿Por qué en orden?</p>
            <p>Los anticipos se descuentan "hasta el mes que se paga". Con $200.000 de anticipo al mes: pagando septiembre y luego octubre, cada mes descuenta su anticipo. Pagando octubre primero, a octubre se le descontaban los dos y lo entregado ese día cambiaba.</p>
          </div>
          <p class="nota">El aviso del día de pago también dice lo que quedó sin pagar de meses anteriores.</p>
        </template>

        <!-- ── Anticipos ────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'anticipos'">
          <p>Algunos vendedores se llevan cada mes una parte de la bonificación por adelantado. Se configura por persona en Bonificaciones → Metas → Anticipos: cuánto cada mes y desde qué mes.</p>
          <ul>
            <li>Al pagar la bonificación se resta lo que debe de anticipos <b>hasta el mes de esa bonificación</b>. El anticipo de octubre es de la bonificación de octubre, no de la de septiembre.</li>
            <li>Si la bonificación no alcanza (o no hubo bonificación), se descuenta lo que haya y el resto lo sigue debiendo para el pago siguiente.</li>
            <li>Si un mes se llevó otra cantidad, se corrige ese mes. Cambiar el monto vale desde el mes que se escoja en adelante.</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo trimestral</p>
            <p>$200.000 de anticipo al mes. Al pagar jul–sep se descuentan los tres: <b>$600.000</b>.</p>
          </div>
          <p class="nota">La bonificación queda registrada completa; el descuento va aparte, para poder ver las dos cosas.</p>
        </template>

        <!-- ── Abonos ───────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'abonos'">
          <p>A veces, cuando ya pasó el día de pago, a alguien se le da <b>una parte</b> de lo que tiene listo y el resto después. No es todos los meses: se anota el día que se da.</p>
          <ul>
            <li>En <b>Bonificaciones → Listas</b>, en la tarjeta de la persona, pulsa <b>Registrar abono</b> (solo supervisores).</li>
            <li>Escoge de qué mes es (si tiene varios), escribe cuánto se le dio y, si quieres, una nota.</li>
            <li>Listas sigue mostrando la bonificación completa y, aparte, "abono ya dado". El botón de pagar dice <b>lo que falta por entregar</b>.</li>
            <li>Cuando se le paga el resto, el recibo muestra la bonificación completa menos anticipos y abonos.</li>
            <li>No puede ser más de lo que falta por entregarle de ese mes.</li>
            <li>Si se anotó por error, se quita en <b>Metas → Anticipos de bonificación</b> (botón Quitar), mientras ese mes no se haya pagado.</li>
          </ul>
          <div class="ejemplo">
            <p class="ej-titulo">Ejemplo</p>
            <p>Agosto: bonificación de {{ cop(ej.indiv10M) }} y anticipo de $200.000 → faltan {{ cop(ej.anticipoFalta) }}. Se le dan $100.000 de abono → en Listas quedan <b>{{ cop(ej.anticipoFalta - 100_000) }}</b> por entregar. Al pagar: {{ cop(ej.indiv10M) }} − $200.000 − $100.000 = {{ cop(ej.anticipoFalta - 100_000) }}.</p>
          </div>
          <p class="nota">El abono no cambia cuánto gana nadie: la bonificación del mes, la bonificación de la tienda y la parte de cada compañero se calculan igual. Solo cambia lo que se entrega el día del pago. En Finanzas cuenta como plata que salió el día en que se dio.</p>
        </template>

        <!-- ── Fuera del pool ───────────────────────────────────────────── -->
        <template v-else-if="s.id === 'fuera'">
          <p>A veces una venta hecha en la tienda no debe armar la bonificación del equipo: por ejemplo, la vendió alguien de fuera del equipo y ya se le pagó aparte, o es una FV2 de la gerencia.</p>
          <ul>
            <li>En el <b>detalle de la orden</b>, en el recuadro <b>Bonificación</b>, un supervisor con acceso a bonificaciones pulsa <b>No sumar a la bonificación de la tienda</b> y escribe el motivo.</li>
            <li>Esa orden <b>no cuenta para la meta</b>, <b>no entra a la bonificación de la tienda</b> y <b>no paga bonificación</b> a nadie (ni a quien la vendió, ni al reparto del equipo).</li>
            <li>Sigue siendo una venta para todo lo demás: reportes, caja, cartera, inventario y entrega.</li>
            <li>Como la bonificación es de toda la tienda, cambia lo de todos los del mes: el sistema recalcula solo en unos minutos.</li>
            <li>Se puede deshacer con <b>Volver a sumarla a la bonificación de la tienda</b>. Si alguna bonificación de esa orden ya se pagó, no se puede cambiar: primero se deshace ese pago.</li>
            <li>Queda en el historial de Bonificaciones quién lo hizo y por qué.</li>
          </ul>
          <p class="nota">Es por orden, no una regla de la tienda: las demás ventas y las demás tiendas se calculan igual que siempre.</p>
        </template>

        <!-- ── Preguntas ────────────────────────────────────────────────── -->
        <template v-else-if="s.id === 'preguntas'">
          <dl class="space-y-3">
            <div>
              <dt>Vendí más que la meta y me salió $0. ¿Por qué?</dt>
              <dd>Porque para la meta solo cuentan las ventas con {{ pagadaMeta }}. Revisa cuánto de lo vendido ya lo tiene: la pantalla lo muestra aparte ("vendido sin el {{ pct('meta_req_pagado_pct') }} pagado").</dd>
            </div>
            <div>
              <dt>¿Por qué mi compañero cobra lo mismo si vendió menos?</dt>
              <dd>En una tienda que comparte, la bonificación es del equipo: se reparte igual {{ porDias ? 'por los días trabajados' : 'entre todos' }}. Si tu tienda prefiere que cada uno cobre lo suyo, se cambia en Metas (no comparte).</dd>
            </div>
            <div>
              <dt>Ya pasó el {{ dia }} y mi bonificación sigue pendiente.</dt>
              <dd>Le falta otra condición: que el cliente pague {{ mitadCobro }} o que la tienda llegue a la meta. El detalle de la bonificación dice cuál.</dd>
            </div>
            <div>
              <dt>El cliente pagó {{ mitadCobro }} después del {{ dia }}. ¿Pierdo la bonificación?</dt>
              <dd>No. Queda lista apenas pague y se cobra en el siguiente pago. En las tiendas trimestrales, el trimestre queda fijo el día que se liquida.</dd>
            </div>
            <div>
              <dt>Se canceló una orden que ya me pagaron.</dt>
              <dd>Lo pagado no se borra, pero lo que se cobró de más se descuenta del próximo pago, como un anticipo. En una tienda con meta esa venta ayudó a armar la bonificación de todo el equipo: se rehace la cuenta del mes sin ella y a cada uno se le descuenta lo que cobró de más según sus días (si sin ella no se llegaba a la meta, es la bonificación de la tienda entero). En el 5 % directo es lo que se pagó por esa orden. Si el próximo pago no alcanza, sigue debiendo el resto; nunca queda un pago negativo. Te llega un aviso y queda escrito en la orden. Lo mismo si la orden no se cancela pero baja de valor (se quitó o se cambió un producto): la meta cuenta lo que vale hoy y se descuenta la diferencia. Si sube, la diferencia se paga aparte en el próximo pago (en una tienda con meta, a todo el equipo, porque la bonificación de la tienda creció; a un independiente, su porcentaje de lo que subió). En Listas y en el Excel sale cada descuento con su motivo. En las tiendas trimestrales no aplica: el trimestre queda fijo al pagarse.</dd>
            </div>
            <div>
              <dt>Mi mes todavía no se ha pagado y a un cliente le devolvieron plata o le cancelaron la orden.</dt>
              <dd>Mientras el mes no se pague, la cuenta se rehace sola. Si la orden se cancela, deja de contar para la meta y el pool. Si se le devuelve plata y ya no tiene la mitad pagada, también sale de la meta hasta que vuelva a tenerla. Se miran todos los pagos de la orden, de cualquier fecha.</dd>
            </div>
            <div>
              <dt>¿Por qué me descontaron algo si el cliente pagó todo?</dt>
              <dd>Si pagó con {{ medios }}, se descuenta el {{ pct('franquicia_pct') }} de la franquicia sobre lo pagado así. O puede ser un anticipo que ya te habías llevado, o una bonificación que se te pagó por una venta que después se canceló.</dd>
            </div>
            <div>
              <dt>¿Qué mes es una cotización que el cliente aceptó después?</dt>
              <dd>El mes en que la aceptó. Cotizada en julio y aceptada en agosto es venta de agosto<template v-if="r.meses_espera === 1">, y se cobra el {{ dia }} de septiembre</template>.</dd>
            </div>
          </dl>
        </template>
      </div>
    </section>
  </div>
</template>

<style scoped>
.ayuda b { font-weight: 600; color: rgb(31 41 55); }
.ayuda ul { list-style: disc; padding-left: 1.1rem; display: grid; gap: 0.35rem; }
.ayuda dt { font-size: 12px; font-weight: 600; color: rgb(31 41 55); }
.ayuda dd { font-size: 12px; color: rgb(107 114 128); margin-top: 1px; }
.ayuda a { color: rgb(37 99 235); font-weight: 600; cursor: pointer; }
.chip { font-size: 10px; font-weight: 600; border-radius: 9999px; padding: 2px 8px; }
.formula {
  font-size: 12px; font-weight: 600; color: rgb(31 41 55);
  border: 1px solid rgb(229 231 235); border-radius: 0.5rem; padding: 0.5rem 0.75rem; text-align: center;
}
.ejemplo {
  border-left: 3px solid rgb(34 197 94); border-radius: 0; padding: 0.25rem 0 0.25rem 0.75rem;
  font-size: 12px; display: grid; gap: 0.2rem;
}
.ej-titulo { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: rgb(22 163 74); }
.nota { font-size: 11px; color: rgb(107 114 128); }
</style>

<style>
/* Modo oscuro (sin scoped: `:global(html.dark) .x` en un bloque scoped deja
   solo `html.dark` y se pierde el resto). Los mismos tonos que main.css. */
html.dark .ayuda-comisiones .ayuda b,
html.dark .ayuda-comisiones .ayuda dt,
html.dark .ayuda-comisiones .formula { color: #e7e7ea; }
html.dark .ayuda-comisiones .ayuda dd,
html.dark .ayuda-comisiones .nota { color: #b6b6be; }
html.dark .ayuda-comisiones .formula { border-color: #303137; }
html.dark .ayuda-comisiones .ayuda a { color: #60a5fa; }
html.dark .ayuda-comisiones .ej-titulo { color: #4ade80; }
</style>
