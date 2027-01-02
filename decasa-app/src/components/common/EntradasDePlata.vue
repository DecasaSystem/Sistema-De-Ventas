<script setup>
/**
 * Todo lo que entra, por medio de pago, y el registro de cada entrada (usuario,
 * 2027-01-02). La caja solo lleva el efectivo; aquí queda también lo que entra
 * por transferencia, tarjeta y Addi.
 *
 * Es la misma pantalla en Reportes y en Finanzas: cambia `ruta` (cada una con
 * su permiso) y las fechas que llegan en `params`. Las cifras salen hechas del
 * servidor (Services/EntradasDePlata).
 */
import { ref, computed, watch, onMounted } from 'vue'
import api from '@/api'
import { ArrowDownTrayIcon, ChevronDownIcon, PaperClipIcon } from '@heroicons/vue/24/outline'
import MoneyDisplay from '@/components/common/MoneyDisplay.vue'
import FilaDesliza from '@/components/common/FilaDesliza.vue'
import IconoS from '@/components/common/IconoS.vue'
import TarjetaPdf from '@/components/common/TarjetaPdf.vue'
import { cloudinaryOpt, esUrlDePdf } from '@/utils/cloudinary'
import { diaSinHora, fechaHoraBogota } from '@/utils/fechas'
import { exportarExcelHojas } from '@/utils/exportarExcel'
import { tono } from '@/utils/tonoGrafica'
import { useToast } from '@/composables/useToast'
import { useCargarAlFinal } from '@/composables/useCargarAlFinal'

const props = defineProps({
  ruta:   { type: String, required: true },          // '/reportes/entradas' | '/finanzas/entradas'
  params: { type: Object, default: () => ({}) },     // periodo | desde/hasta | mes, y tienda_id
  // Finanzas no tiene filtro de tienda arriba: se escoge aquí.
  elegirTienda: { type: Boolean, default: false },
})
const toast = useToast()

const MEDIOS = ['efectivo', 'transferencia', 'tarjeta', 'addi', 'otro']
const NOMBRE = { efectivo: 'Efectivo', transferencia: 'Transferencia', tarjeta: 'Tarjeta', addi: 'Addi', otro: 'Otro' }
const COLOR  = { efectivo: '#94a1b3', transferencia: '#2563eb', tarjeta: tono('#1f3153'), addi: '#479bdc', otro: '#c1ccda' }
const TIPO   = { anticipo: 'Anticipo', abono: 'Abono', saldo_final: 'Saldo final', reembolso: 'Devolución' }

const tiendas  = ref([])
const tienda   = ref('')
// Arranca sin el efectivo: ese ya tiene su registro en Caja.
const medio    = ref('sin_efectivo')
const resumen  = ref(null)
const filas    = ref([])
const pagina   = ref(1)
const hayMas   = ref(false)
const cargando = ref(true)       // totales y primera página
const cargandoLista = ref(false) // otro medio, u otra página
const fallo    = ref(false)
const abierta  = ref(null)
const exportando = ref(false)

const filtro = computed(() => ({ ...props.params, ...(tienda.value ? { tienda_id: tienda.value } : {}) }))

let pedido = 0   // al cambiar rápido de filtro, la respuesta vieja se bota
async function pedir({ pag = 1, soloRegistro = false } = {}) {
  const mio = ++pedido
  fallo.value = false
  if (pag === 1 && !soloRegistro) cargando.value = true
  else cargandoLista.value = true
  try {
    const { data } = await api.get(props.ruta, {
      params: { ...filtro.value, medio: medio.value, pagina: pag, ...(soloRegistro ? { solo_registro: 1 } : {}) },
    })
    if (mio !== pedido) return
    if (data.resumen) resumen.value = data.resumen
    filas.value  = pag === 1 ? data.registro.filas : [...filas.value, ...data.registro.filas]
    pagina.value = pag
    hayMas.value = data.registro.hay_mas
  } catch {
    if (mio !== pedido) return
    fallo.value = true
    hayMas.value = false   // que el final de la lista no lo siga pidiendo solo
  } finally {
    if (mio === pedido) { cargando.value = false; cargandoLista.value = false }
  }
}

watch(() => JSON.stringify(filtro.value), () => pedir())
watch(medio, () => { filas.value = []; abierta.value = null; pedir({ soloRegistro: !cargando.value }) })
onMounted(() => {
  pedir()
  if (props.elegirTienda) api.get('/tiendas').then(({ data }) => { tiendas.value = data }).catch(() => {})
})

const finLista = ref(null)
useCargarAlFinal(finLista, {
  hayMas: () => hayMas.value,
  cargando: () => cargando.value || cargandoLista.value,
  cargarMas: () => pedir({ pag: pagina.value + 1, soloRegistro: true }),
})

const medios = computed(() => resumen.value?.por_medio ?? [])
const usados = computed(() => medios.value.filter(m => m.entro || m.devuelto))
const conPlata = computed(() => usados.value.filter(m => m.neto > 0))
const sumaBarra = computed(() => conPlata.value.reduce((s, m) => s + m.neto, 0))
const efectivo = computed(() => medios.value.find(m => m.medio === 'efectivo')?.neto ?? 0)
const porciento = (n) => (sumaBarra.value ? Math.round((n / sumaBarra.value) * 100) : 0)

const filtros = computed(() => [
  { v: 'sin_efectivo', l: 'Sin efectivo' },
  ...MEDIOS.filter(m => usados.value.some(u => u.medio === m)).map(m => ({ v: m, l: NOMBRE[m] })),
  { v: 'todo', l: 'Todo' },
])
// Cambiar de mes puede dejar escogido un medio que ya no tiene nada.
watch(filtros, (f) => { if (!f.some(x => x.v === medio.value)) medio.value = 'sin_efectivo' })

const cuentaEnFiltro = (m) => medio.value === 'todo' || (medio.value === 'sin_efectivo' ? m !== 'efectivo' : m === medio.value)
// Lo de cada día completo lo dice el servidor: la lista va por páginas.
const totalDia = (dia) => MEDIOS.filter(cuentaEnFiltro).reduce((s, m) => s + Number(resumen.value?.por_dia?.[dia]?.[m] ?? 0), 0)
const totalFiltro = computed(() => medios.value.filter(m => cuentaEnFiltro(m.medio)).reduce((s, m) => s + m.neto, 0))

const dias = computed(() => {
  const grupos = []
  for (const f of filas.value) {
    if (grupos.at(-1)?.dia !== f.dia) grupos.push({ dia: f.dia, filas: [] })
    grupos.at(-1).filas.push(f)
  }
  return grupos
})
const nombreDia = (d) => diaSinHora(d).toLocaleDateString('es-CO', { weekday: 'long', day: 'numeric', month: 'long' })
const hora = (f) => new Date(f).toLocaleTimeString('es-CO', { timeZone: 'America/Bogota', hour: 'numeric', minute: '2-digit' })

async function excel() {
  if (exportando.value) return
  exportando.value = true
  try {
    const { data } = await api.get(props.ruta, { params: { ...filtro.value, medio: medio.value, todas: 1 } })
    const r = resumen.value
    await exportarExcelHojas([
      { nombre: 'Entradas', filas: data.filas.map(f => ({
        'Fecha': fechaHoraBogota(f.fecha).replace('T', ' '), 'Medio': NOMBRE[f.medio], 'Monto': f.monto, 'Qué es': TIPO[f.tipo] ?? f.tipo ?? '',
        'Orden': f.orden + (f.cancelada ? ' (cancelada)' : ''), 'Cliente': f.cliente ?? '', 'Tienda que recibió': f.tienda ?? '', 'Cuenta': f.cuenta ?? '',
        'Referencia': f.referencia ?? '', 'Vendió': f.vendedor ?? '', 'Registró': f.registro ?? '',
      })) },
      { nombre: 'Por medio', filas: [
        ...r.por_medio.map(m => ({ 'Medio': m.nombre, 'Entró': m.entro, 'Devuelto': m.devuelto, 'Queda': m.neto, 'Pagos': m.pagos })),
        { 'Medio': 'TOTAL', 'Entró': r.total + r.devuelto, 'Devuelto': r.devuelto, 'Queda': r.total, 'Pagos': r.por_medio.reduce((s, m) => s + m.pagos, 0) },
      ] },
      { nombre: 'Por tienda', filas: r.por_tienda.map(t => ({
        'Tienda': t.tienda, ...Object.fromEntries(MEDIOS.map(m => [NOMBRE[m], t.medios[m]])), 'Total': t.total,
      })) },
    ], { nombreArchivo: `entradas_${r.desde}_a_${r.hasta}` })
  } catch {
    toast.error('No se pudo armar el Excel. Inténtalo otra vez.')
  } finally {
    exportando.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <select v-if="elegirTienda && tiendas.length" v-model="tienda" class="w-full px-3 py-2 text-sm" aria-label="Tienda">
      <option value="">Todas las tiendas</option>
      <option v-for="t in tiendas" :key="t.id" :value="t.id">{{ t.nombre }}</option>
    </select>

    <div v-if="cargando && !resumen" class="flex justify-center py-16"><AppSpinner /></div>

    <div v-else-if="fallo && !resumen" class="bg-white rounded-xl shadow-sm p-6 text-center">
      <p class="text-sm text-gray-500">No se pudieron cargar las entradas.</p>
      <button @click="pedir()" class="mt-2 text-sm font-semibold text-blue-600">Intentar otra vez</button>
    </div>

    <div v-else-if="resumen" class="space-y-4" :class="cargando && 'opacity-60'">
      <!-- Lo que entró y por dónde -->
      <div class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-xs text-gray-500">Entró en total</p>
        <p class="text-2xl font-bold text-gray-800"><MoneyDisplay :amount="resumen.total" bold /></p>
        <p v-if="resumen.devuelto" class="text-xs text-gray-500 mt-0.5">Ya se restaron <MoneyDisplay :amount="resumen.devuelto" /> que se devolvieron a clientes.</p>

        <div class="grid grid-cols-2 gap-3 mt-3 pt-3 border-t border-gray-100">
          <div>
            <p class="text-xs text-gray-500">Sin efectivo</p>
            <p class="text-lg font-bold text-blue-600 leading-tight"><MoneyDisplay :amount="resumen.sin_efectivo" bold /></p>
            <p class="text-[11px] text-gray-400">Transferencia, tarjeta, Addi y otros</p>
          </div>
          <div>
            <p class="text-xs text-gray-500">Efectivo</p>
            <p class="text-lg font-bold text-gray-800 leading-tight"><MoneyDisplay :amount="efectivo" bold /></p>
            <p v-if="resumen.efectivo_al_entregar" class="text-[11px] text-gray-400">
              <MoneyDisplay :amount="resumen.efectivo_al_entregar" /> se cobró al entregar y no pasó por la caja
            </p>
          </div>
        </div>

        <template v-if="usados.length">
          <div v-if="sumaBarra" class="flex h-2.5 rounded-full overflow-hidden gap-0.5 mt-4" aria-hidden="true">
            <span v-for="m in conPlata" :key="m.medio" :style="{ width: (m.neto / sumaBarra) * 100 + '%', background: COLOR[m.medio] }" />
          </div>
          <ul class="mt-3 space-y-2">
            <li v-for="m in usados" :key="m.medio" class="flex items-center gap-2 text-sm">
              <span class="w-2.5 h-2.5 rounded-sm shrink-0" :style="{ background: COLOR[m.medio] }" />
              <span class="text-gray-700">{{ m.nombre }}</span>
              <span class="text-xs text-gray-400">{{ m.pagos }} {{ m.pagos === 1 ? 'pago' : 'pagos' }}<template v-if="m.neto > 0"> · {{ porciento(m.neto) }} %</template></span>
              <span class="ml-auto font-semibold text-gray-800 shrink-0"><MoneyDisplay :amount="m.neto" /></span>
            </li>
          </ul>
        </template>

        <p v-if="resumen.saldo_pasado" class="text-[11px] text-gray-400 mt-3">
          No se cuentan <MoneyDisplay :amount="resumen.saldo_pasado" /> de saldo a favor pasado entre órdenes de distintas tiendas: esa plata ya se contó el día que entró.
        </p>
      </div>

      <!-- En qué tienda -->
      <div v-if="resumen.por_tienda.length > 1" class="bg-white rounded-xl shadow-sm p-4">
        <p class="text-sm font-semibold text-gray-800 mb-2">En qué tienda entró</p>
        <FilaDesliza tabla class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead>
              <tr class="text-xs text-gray-500">
                <th class="text-left font-semibold py-1.5 pr-3">Tienda</th>
                <th class="text-right font-semibold py-1.5 px-2">Total</th>
                <th v-for="m in usados" :key="m.medio" class="text-right font-semibold py-1.5 px-2">{{ m.nombre }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="t in resumen.por_tienda" :key="t.tienda_id ?? 0" class="border-t border-gray-100">
                <td class="py-2 pr-3 text-gray-700 whitespace-nowrap">{{ t.tienda }}</td>
                <td class="py-2 px-2 text-right font-semibold text-gray-800 whitespace-nowrap"><MoneyDisplay :amount="t.total" bold /></td>
                <td v-for="m in usados" :key="m.medio" class="py-2 px-2 text-right text-gray-500 whitespace-nowrap"><MoneyDisplay :amount="t.medios[m.medio]" /></td>
              </tr>
            </tbody>
          </table>
        </FilaDesliza>
      </div>

      <!-- El registro -->
      <div>
        <div class="flex items-center justify-between gap-2 mb-2">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-gray-800">Registro de entradas</p>
            <p class="text-xs text-gray-500"><MoneyDisplay :amount="totalFiltro" /> en lo que está escogido</p>
          </div>
          <button v-if="filas.length" @click="excel" :disabled="exportando"
            class="shrink-0 flex items-center gap-1.5 bg-blue-600 text-white text-xs font-semibold rounded-lg px-3 py-2 hover:bg-blue-700 disabled:opacity-50">
            <IconoS v-if="exportando" class="w-4 h-4" /><ArrowDownTrayIcon v-else class="w-4 h-4" /> Excel
          </button>
        </div>

        <FilaDesliza class="flex gap-2 overflow-x-auto pb-1 mb-2">
          <button v-for="f in filtros" :key="f.v" @click="medio = f.v" :aria-pressed="medio === f.v"
            :class="['shrink-0 rounded-full px-3 py-1.5 text-xs font-semibold whitespace-nowrap transition-colors',
              medio === f.v ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 shadow-sm hover:bg-gray-50']">
            {{ f.l }}
          </button>
        </FilaDesliza>

        <div v-if="!filas.length && cargandoLista" class="flex justify-center py-10"><AppSpinner /></div>
        <p v-else-if="!filas.length && !fallo" class="bg-white rounded-xl shadow-sm p-6 text-center text-sm text-gray-400">
          No hay entradas {{ medio === 'sin_efectivo' ? 'sin efectivo' : medio === 'todo' ? '' : `por ${NOMBRE[medio]}` }} en estas fechas.
        </p>

        <section v-for="g in dias" :key="g.dia" class="mb-3">
          <div class="flex items-baseline justify-between gap-2 px-1 mb-1.5">
            <p class="text-xs font-semibold text-gray-500 first-letter:uppercase">{{ nombreDia(g.dia) }}</p>
            <p class="text-xs font-semibold text-gray-700"><MoneyDisplay :amount="totalDia(g.dia)" bold /></p>
          </div>
          <ul class="bg-white rounded-xl shadow-sm divide-y divide-gray-100 overflow-hidden">
            <li v-for="f in g.filas" :key="f.id">
              <button type="button" @click="abierta = abierta === f.id ? null : f.id" :aria-expanded="abierta === f.id"
                class="w-full flex items-center gap-3 px-4 py-3 text-left hover:bg-gray-50 transition-colors">
                <span class="w-2.5 h-2.5 rounded-sm shrink-0" :style="{ background: COLOR[f.medio] }" aria-hidden="true" />
                <span class="flex-1 min-w-0">
                  <span class="block text-sm font-medium text-gray-800 truncate">{{ f.cliente || 'Sin cliente' }} · {{ f.orden }}</span>
                  <span class="block text-xs text-gray-500 truncate">
                    {{ NOMBRE[f.medio] }}<template v-if="f.cuenta"> a {{ f.cuenta }}</template> · {{ f.tienda || 'Sin tienda' }} · {{ hora(f.fecha) }}
                  </span>
                </span>
                <PaperClipIcon v-if="f.fotos.length" class="w-4 h-4 text-gray-400 shrink-0" title="Tiene comprobante" />
                <span class="text-right shrink-0">
                  <span :class="['block text-sm font-bold', f.monto < 0 ? 'text-red-600' : 'text-gray-800']">
                    <template v-if="f.monto < 0">−</template><MoneyDisplay :amount="Math.abs(f.monto)" bold />
                  </span>
                  <span v-if="f.monto < 0" class="block text-[11px] text-red-600">Devolución</span>
                </span>
                <ChevronDownIcon :class="['w-4 h-4 text-gray-400 shrink-0 transition-transform', abierta === f.id && 'rotate-180']" />
              </button>

              <div v-if="abierta === f.id" class="px-4 pb-4 pt-1 space-y-3">
                <dl class="grid grid-cols-2 lg:grid-cols-4 gap-x-4 gap-y-2 text-sm">
                  <div><dt class="text-[11px] text-gray-400">Qué es</dt><dd class="text-gray-700">{{ TIPO[f.tipo] ?? 'Pago' }}{{ f.al_entregar ? ', cobrado al entregar' : '' }}</dd></div>
                  <div><dt class="text-[11px] text-gray-400">Referencia</dt><dd class="text-gray-700 break-words">{{ f.referencia || 'Sin referencia' }}</dd></div>
                  <div><dt class="text-[11px] text-gray-400">Lo registró</dt><dd class="text-gray-700">{{ f.registro || 'No se sabe' }}</dd></div>
                  <div><dt class="text-[11px] text-gray-400">Vendió</dt><dd class="text-gray-700">{{ f.vendedor || 'No se sabe' }}</dd></div>
                </dl>
                <p v-if="f.cancelada" class="text-xs text-gray-500">La orden está cancelada. Esta plata se cuenta el día que entró y, si se devuelve, se resta el día que sale.</p>
                <div v-if="f.fotos.length" class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                  <template v-for="u in f.fotos" :key="u">
                    <TarjetaPdf v-if="esUrlDePdf(u)" :href="u" nombre="Comprobante" compacta />
                    <img v-else :src="cloudinaryOpt(u, 400)" alt="Comprobante" loading="lazy" class="w-full h-32 object-cover rounded-xl border border-gray-200" />
                  </template>
                </div>
                <router-link :to="{ name: 'orden-detalle', params: { id: f.orden_id } }" class="inline-block text-xs font-semibold text-blue-600">Ver la orden</router-link>
              </div>
            </li>
          </ul>
        </section>

        <div v-if="fallo" class="text-center py-3">
          <button @click="pedir({ pag: filas.length ? pagina + 1 : 1, soloRegistro: true })" class="text-sm font-semibold text-blue-600">No cargó. Intentar otra vez</button>
        </div>
        <div v-if="hayMas" ref="finLista" class="flex justify-center py-4"><IconoS v-if="cargandoLista" class="w-6 h-6" /></div>
      </div>
    </div>
  </div>
</template>
