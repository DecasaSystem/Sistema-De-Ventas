<script setup>
import QuisisteDecir from '@/components/common/QuisisteDecir.vue'
import { ref, computed, watch, nextTick } from 'vue'
import { XMarkIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import { producir } from '@/api/produccion'
import { getReservaInventario, getReservaInfo } from '@/api/reserva'
import { getVariantes } from '@/api/inventario'
import api from '@/api'
import { SPECS_TEMPLATES, resolverCategoria } from '@/constants/specsConfig'
import { useTiposProceso } from '@/composables/useTiposProceso'
import { useToast } from '@/composables/useToast'
import ComboInput from '@/components/common/ComboInput.vue'
import EscogerTela from '@/components/common/EscogerTela.vue'
import CampoOpciones from '@/components/common/CampoOpciones.vue'
import { useAjustesSistema } from '@/utils/ajustesSistema'
import { tipoDeMueble, pasosDePlantilla } from '@/utils/plantillasTaller'
import InputPesos from '@/components/common/InputPesos.vue'
import UsarPrefabricado from '@/components/produccion/UsarPrefabricado.vue'
import { quitarPasos, devolverPasos, datosPrefabricado } from '@/utils/pasosPrefabricado'

import AvisoDiaCerrado from '@/components/common/AvisoDiaCerrado.vue'
import AsignarPorPaso from '@/components/produccion/AsignarPorPaso.vue'
import { getProgramacionesAbiertas, getProgramacion } from '@/api/produccion'
import { hoyBogota } from '@/utils/fechas'
import { modoEspecificacion } from '@/utils/soloNumeros'

// inicial (opcional): abrir ya con el producto y el prefabricado escogidos,
// desde "A producción" de Prefabricados: { productos: [{id,nombre,categoria}], prefabricadoId, cantidad }
// programar (opcional, 2026-12-22): abrir ya en "Programar", con { programacionId } o { fecha }.
const props = defineProps({
  show: Boolean,
  inicial: { type: Object, default: null },
  programar: { type: Object, default: null },
})
const emit  = defineEmits(['close', 'creada'])

const toast = useToast()
// Las listas de material, patas… y los pasos de cada mueble salen de Gestión → Ajustes.
const ajustesSistema = useAjustesSistema()
const { tipos: tiposProceso, cargar: cargarTipos, nombre: nombreProceso, pasosPara } = useTiposProceso()
cargarTipos()

// Producir es siempre un mueble nuevo: los pasos de las categorías de
// "Muebles nuevos" (Procesos → Categorías, 2026-12-21), o todos si no hay.
// Los ya marcados (de la plantilla o del prefabricado) se siguen viendo.
const PROCESOS = computed(() => {
  const solo = pasosPara('nuevo')
  const marcados = new Set(pasosSel.value.map(p => p.tipo_proceso))
  return [...tiposProceso.value]
    .filter(t => t.activo && t.clave !== 'despacho' && (!solo || solo.has(t.clave) || marcados.has(t.clave)))
    .sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0))
    .map(t => ({ tipo: t.clave, label: t.nombre, desc: t.descripcion ?? '' }))
})

const fabricaId = ref(null)
getReservaInfo().then(({ data }) => { fabricaId.value = data.id }).catch(() => {})

// ── Estado del formulario ────────────────────────────────────────────────────
const modo = ref('catalogo')          // 'catalogo' | 'nuevo'
const guardando = ref(false)
const error = ref('')

// Catálogo
const busqueda   = ref('')
const resultados = ref([])
const buscando   = ref(false)
const productoSel = ref(null)         // fila de /reserva/inventario

// Nuevo producto
const nuevo = ref({ nombre: '', categoria: '', precio_base: '', es_tapizado: false, tiene_tallas: false })
const categorias = ref([])
api.get('/productos/categorias').then(({ data }) => { categorias.value = data.filter(Boolean) }).catch(() => {})

const cantidad = ref(1)
const fechaCompromiso = ref('')

// Variante de tela / talla
const variantesCat = ref([])          // telas ya registradas (catálogo)
const varianteSel  = ref('')          // '' | id | 'nueva'
const telaNueva    = ref({ marca: '', marca_tela: '', nombre_color: '', medida: '', precio_variante: '' })

// Medidas configurables (solo catálogo con variante-configs)
const configGrupos  = ref([])
const comboConfigId = ref(null)

// Especificaciones
const specs = ref({})
const specsNotas = ref('')

// Pasos
const pasosSel = ref([])              // [{ tipo_proceso, orden }]
const prefab   = ref(null)            // prefabricado que se usa (fase 2)

// Quién hace cada paso (2026-12-22): { clave: [usuario_id…] }. Opcional, ahora
// o programado. Al quitar un paso se va también su gente.
const asignados = ref({})
watch(pasosSel, (ps) => {
  const claves = new Set(ps.map(p => p.tipo_proceso))
  const limpio = Object.fromEntries(Object.entries(asignados.value).filter(([k]) => claves.has(k)))
  if (Object.keys(limpio).length !== Object.keys(asignados.value).length) asignados.value = limpio
}, { deep: true })

// ── Programar (2026-12-22) ───────────────────────────────────────────────────
// "Producir programado": el mismo formulario, pero la pieza va a una
// programación de un día o de una semana y arranca sola el día que le toca
// (con la tela apartada desde ya). Ver ProgramacionDelTaller en el servidor.
const cuando = ref('ahora')            // 'ahora' | 'programar'
const abiertas = ref([])               // programaciones que no han terminado
const progSel = ref('nueva')           // id | 'nueva'
const nuevaProg = ref({ tipo: 'semana', fecha: '', nombre: '', notas: '' })
const arrancaEl = ref('')
const yaProgramado = ref([])           // lo que ya tiene la programación escogida

// Fechas en texto 'YYYY-MM-DD', sin zonas: el día del negocio (Bogotá).
const aFecha = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d) }
const aTexto = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const sumar = (s, n) => { const d = aFecha(s); d.setDate(d.getDate() + n); return aTexto(d) }
const DIAS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb']
const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
const corto = (s) => { const d = aFecha(s); return `${DIAS[d.getDay()]} ${d.getDate()} ${MESES[d.getMonth()]}` }

// La semana va de lunes a sábado. Un domingo cuenta como la semana que empieza.
function semanaDe(s) {
  const d = aFecha(s)
  const lunes = d.getDay() === 0 ? sumar(s, 1) : sumar(s, 1 - d.getDay())
  return { desde: lunes, hasta: sumar(lunes, 5) }
}

const rangoNuevo = computed(() => {
  const f = nuevaProg.value.fecha
  if (!f) return null
  return nuevaProg.value.tipo === 'dia' ? { desde: f, hasta: f } : semanaDe(f)
})

const rango = computed(() => {
  if (progSel.value === 'nueva') return rangoNuevo.value
  const p = abiertas.value.find(x => x.id === progSel.value)
  return p ? { desde: p.desde, hasta: p.hasta } : null
})

// Los días en que puede arrancar: los del rango que no han pasado.
const diasDelRango = computed(() => {
  const r = rango.value
  if (!r) return []
  const hoy = hoyBogota()
  const out = []
  for (let s = r.desde; s <= r.hasta && out.length < 32; s = sumar(s, 1)) {
    if (s >= hoy) out.push({ fecha: s, label: corto(s), domingo: aFecha(s).getDay() === 0 })
  }
  return out
})
watch(diasDelRango, (dias) => {
  if (!dias.some(d => d.fecha === arrancaEl.value)) arrancaEl.value = dias.find(d => !d.domingo)?.fecha ?? dias[0]?.fecha ?? ''
})

// Atajos: hoy, mañana, esta semana, la próxima.
const ATAJOS = computed(() => {
  const hoy = hoyBogota()
  return [
    { id: 'hoy',     label: 'Hoy',             tipo: 'dia',    fecha: hoy },
    { id: 'manana',  label: 'Mañana',          tipo: 'dia',    fecha: sumar(hoy, 1) },
    { id: 'semana',  label: 'Esta semana',     tipo: 'semana', fecha: hoy },
    { id: 'proxima', label: 'La otra semana',  tipo: 'semana', fecha: sumar(semanaDe(hoy).desde, 7) },
  ]
})
const atajoActivo = (a) => nuevaProg.value.tipo === a.tipo
  && (a.tipo === 'dia' ? nuevaProg.value.fecha === a.fecha : semanaDe(nuevaProg.value.fecha || '1970-01-01').desde === semanaDe(a.fecha).desde)
function usarAtajo(a) { nuevaProg.value = { ...nuevaProg.value, tipo: a.tipo, fecha: a.fecha } }

const tituloRango = computed(() => {
  const r = rango.value
  if (!r) return ''
  return r.desde === r.hasta ? corto(r.desde) : `del ${corto(r.desde)} al ${corto(r.hasta)}`
})

async function cargarAbiertas() {
  try {
    const { data } = await getProgramacionesAbiertas()
    abiertas.value = data ?? []
  } catch { abiertas.value = [] }
}

async function cargarYaProgramado() {
  if (progSel.value === 'nueva') { yaProgramado.value = []; return }
  try {
    const { data } = await getProgramacion(progSel.value)
    yaProgramado.value = (data.piezas ?? []).filter(p => p.etapa !== 'cancelada')
  } catch { yaProgramado.value = [] }
}
watch(progSel, cargarYaProgramado)
watch(cuando, (v) => { if (v === 'programar' && !abiertas.value.length) cargarAbiertas() })

const listoParaProgramar = computed(() => cuando.value !== 'programar' || (!!rango.value && !!arrancaEl.value))

function datosProgramar() {
  if (cuando.value !== 'programar') return null
  if (progSel.value !== 'nueva') return { programacion_id: progSel.value, arranca_el: arrancaEl.value }
  return {
    ...rangoNuevo.value,
    nombre: nuevaProg.value.nombre.trim() || null,
    notas: nuevaProg.value.notas.trim() || null,
    arranca_el: arrancaEl.value,
  }
}

// ── Derivados ────────────────────────────────────────────────────────────────
const esTapizado = computed(() =>
  modo.value === 'nuevo' ? nuevo.value.es_tapizado : !!productoSel.value?.producto?.es_tapizado)
const tieneTallas = computed(() =>
  modo.value === 'nuevo' ? nuevo.value.tiene_tallas : !!productoSel.value?.producto?.tiene_tallas)

const nombreProd = computed(() =>
  modo.value === 'nuevo' ? nuevo.value.nombre : (productoSel.value?.producto?.nombre ?? ''))
const categoriaProd = computed(() =>
  modo.value === 'nuevo' ? nuevo.value.categoria : (productoSel.value?.producto?.categoria ?? ''))

const template = computed(() =>
  SPECS_TEMPLATES[resolverCategoria(nombreProd.value, categoriaProd.value)] ?? SPECS_TEMPLATES.generico)

// ── Tela contra inventario ───────────────────────────────────────────────────
// La tela con la que se va a producir: la variante elegida del catálogo o la
// nueva que se está escribiendo. Marca · tipo · color, como está en Telas.
const telaElegida = computed(() => {
  if (!esTapizado.value) return null
  let t = null
  if (varianteSel.value === 'nueva') {
    t = { marca: telaNueva.value.marca, tipo: telaNueva.value.marca_tela, color: telaNueva.value.nombre_color }
  } else if (varianteSel.value) {
    const v = variantesCat.value.find(x => x.id === varianteSel.value)
    if (v) t = { marca: v.marca, tipo: v.marca_tela, color: v.nombre_color }
  }
  if (!t || !t.marca || !t.tipo || !t.color || [t.marca, t.tipo, t.color].includes('Otro')) return null
  return t
})

// { metros_necesarios, metros, suficiente } o null si el servidor no sabe
// cuánto gasta el producto (función apagada, producto nuevo o sin metros).
const necesidadTela = ref(null)
let pedidoTela = 0

watch(
  () => [telaElegida.value, productoSel.value?.producto_id, comboConfigId.value, cantidad.value, modo.value],
  async () => {
    const t = telaElegida.value
    const productoId = modo.value === 'catalogo' ? productoSel.value?.producto_id : null
    if (!t || !productoId) { necesidadTela.value = null; return }
    const n = ++pedidoTela
    try {
      const { data } = await api.get('/inventario-telas/validar', {
        params: {
          marca: t.marca, tipo: t.tipo, color: t.color,
          producto_id: productoId, config_id: comboConfigId.value || undefined,
          cantidad: Math.max(1, Number(cantidad.value) || 1),
        },
      })
      if (n !== pedidoTela) return
      necesidadTela.value = data.metros_necesarios != null ? data : null
    } catch {
      if (n === pedidoTela) necesidadTela.value = null
    }
  },
  { deep: true },
)

const listoParaProducir = computed(() => {
  if (modo.value === 'catalogo' && !productoSel.value) return false
  if (modo.value === 'nuevo' && (!nuevo.value.nombre.trim() || nuevo.value.precio_base === '')) return false
  if (!cantidad.value || cantidad.value < 1) return false
  // Los pasos no son obligatorios: sin ellos la pieza queda pendiente y se
  // le arma el flujo después desde el tablero.
  return true
})

// ── Búsqueda de catálogo ─────────────────────────────────────────────────────
let buscarTimer
watch(busqueda, () => {
  clearTimeout(buscarTimer)
  buscarTimer = setTimeout(buscarCatalogo, 300)
})

async function buscarCatalogo() {
  const q = busqueda.value.trim()
  if (q.length < 2) { resultados.value = []; return }
  buscando.value = true
  try {
    const { data } = await getReservaInventario(q, 1, '')
    resultados.value = data.data ?? []
  } catch { resultados.value = [] }
  finally { buscando.value = false }
}

// Una fila armada solo con id y nombre no trae si lleva tela o tallas: se
// busca la de la Reserva, la misma que da el buscador.
async function completarFila(fila) {
  if (fila.producto?.es_tapizado !== undefined) return fila
  try {
    const { data } = await getReservaInventario(fila.producto?.nombre ?? '', 1, '')
    return (data.data ?? []).find(r => r.producto_id === fila.producto_id) ?? fila
  } catch { return fila }
}

async function elegirProducto(fila) {
  fila = await completarFila(fila)
  productoSel.value = fila
  resultados.value = []
  busqueda.value = fila.producto?.nombre ?? ''
  varianteSel.value = ''
  comboConfigId.value = null
  variantesCat.value = []
  configGrupos.value = []
  if (fila.producto?.es_tapizado || fila.producto?.tiene_tallas) {
    try {
      const { data } = await getVariantes(fila.producto_id, fabricaId.value, true)
      variantesCat.value = data ?? []
    } catch {}
  }
  try {
    const { data } = await api.get(`/productos/${fila.producto_id}/variante-configs`, {
      params: fabricaId.value ? { tienda_id: fabricaId.value } : {}, silencioso: true,
    })
    configGrupos.value = (data ?? []).filter(g => g.items?.length)
  } catch {}
}

function limpiarProducto() {
  productoSel.value = null
  busqueda.value = ''
  variantesCat.value = []
  configGrupos.value = []
  varianteSel.value = ''
  comboConfigId.value = null
}

// ── Pasos ────────────────────────────────────────────────────────────────────
function togglePaso(tipo) {
  const i = pasosSel.value.findIndex(p => p.tipo_proceso === tipo)
  if (i !== -1) {
    pasosSel.value.splice(i, 1)
    pasosSel.value = pasosSel.value.map((p, idx) => ({ ...p, orden: idx + 1 }))
  } else {
    pasosSel.value.push({ tipo_proceso: tipo, orden: pasosSel.value.length + 1 })
  }
}
const ordenDe = (tipo) => pasosSel.value.find(p => p.tipo_proceso === tipo)?.orden ?? null

// Los pasos de la plantilla del tipo de mueble (Gestión → Ajustes → Taller).
// Se ponen solos mientras la persona no haya tocado los pasos; si escoge otro
// producto, cambian a los de ese mueble.
const pasosDePlantillaDe = ref(null)
let ultimosDePlantilla = ''
watch(
  [() => tipoDeMueble(nombreProd.value, categoriaProd.value), () => ajustesSistema.value.plantillas_taller, () => tiposProceso.value.length],
  ([tipo]) => {
    const tocados = pasosSel.value.length && JSON.stringify(pasosSel.value) !== ultimosDePlantilla
    if (tocados) return
    const deP = pasosDePlantilla(ajustesSistema.value.plantillas_taller, tipo, tiposProceso.value, ['despacho'])
    pasosSel.value = deP ? deP.pasos : []
    pasosDePlantillaDe.value = deP?.titulo ?? null
    ultimosDePlantilla = JSON.stringify(pasosSel.value)
  },
  { immediate: true },
)
const labelProceso = (t) => nombreProceso(String(t)) ?? t

// ── Etiqueta legible de la variante elegida ──────────────────────────────────
function detalleVariante() {
  const partes = []
  if (varianteSel.value === 'nueva') {
    partes.push(telaNueva.value.marca, telaNueva.value.marca_tela, telaNueva.value.nombre_color, telaNueva.value.medida)
  } else if (varianteSel.value) {
    const v = variantesCat.value.find(x => x.id === varianteSel.value)
    if (v) partes.push(v.marca, v.marca_tela, v.nombre_color, v.medida)
  }
  if (comboConfigId.value) {
    for (const g of configGrupos.value) {
      const it = g.items.find(i => i.id === comboConfigId.value)
      if (it) { partes.push(it.opcion_nombre); break }
    }
  }
  return partes.filter(Boolean).join(' · ') || null
}

// ── Enviar ───────────────────────────────────────────────────────────────────
// seguir = "Programar y agregar otro": queda abierto en la misma programación.
async function enviar(seguir = false) {
  error.value = ''
  if (!listoParaProducir.value) { error.value = 'Completa el producto y la cantidad.'; return }
  if (!listoParaProgramar.value) { error.value = 'Escoge para cuándo y qué día arranca.'; return }

  const specsLimpias = {}
  for (const [k, v] of Object.entries(specs.value)) {
    if (v !== null && v !== undefined && String(v).trim() !== '') specsLimpias[k] = v
  }
  if (specsNotas.value.trim()) specsLimpias.notas = specsNotas.value.trim()

  const payload = {
    modo: modo.value,
    cantidad: cantidad.value,
    fecha_compromiso: fechaCompromiso.value || null,
    pasos: pasosSel.value,
    specs: Object.keys(specsLimpias).length ? specsLimpias : null,
    variante_detalle: detalleVariante(),
    ...(modo.value === 'catalogo' ? datosPrefabricado(prefab.value, pasosSel.value) : {}),
    ...(reponer.value ? { para_prefabricado_id: reponer.value.id } : {}),
    ...(Object.keys(asignados.value).length ? { asignados: asignados.value } : {}),
    ...(cuando.value === 'programar' ? { programar: datosProgramar() } : {}),
  }

  if (modo.value === 'catalogo') {
    payload.producto_id = productoSel.value.producto_id
  } else {
    payload.nuevo = {
      nombre: nuevo.value.nombre.trim(),
      categoria: nuevo.value.categoria?.trim() || null,
      precio_base: Number(nuevo.value.precio_base) || 0,
      es_tapizado: nuevo.value.es_tapizado,
      tiene_tallas: nuevo.value.tiene_tallas,
    }
  }

  if (varianteSel.value === 'nueva') {
    const t = telaNueva.value
    if ((t.marca_tela && t.nombre_color) || t.medida) {
      payload.variante_nueva = {
        marca: t.marca || null,
        marca_tela: t.marca_tela || null,
        nombre_color: t.nombre_color || null,
        medida: t.medida || null,
        precio_variante: t.precio_variante || null,
      }
    }
  } else if (varianteSel.value) {
    payload.variante_id = varianteSel.value
  }
  if (comboConfigId.value) payload.combo_config_id = comboConfigId.value

  guardando.value = true
  try {
    const { data } = await producir(payload)
    if (cuando.value === 'programar') {
      const nombre = nombreProd.value || 'El producto'
      toast.success(data.estado === 'pendiente' && data.programada_para
        ? `${nombre} x${cantidad.value} quedó programado: arranca el ${corto(arrancaEl.value)}.`
        : `${nombre} x${cantidad.value} quedó en la programación y arrancó hoy en el taller.`)
    } else {
      toast.success(pasosSel.value.length
        ? 'Fabricación creada y arrancada en el taller.'
        : 'Fabricación creada. Queda pendiente: asígnale los pasos desde "Cambiar estado".')
    }
    emit('creada', data)
    if (seguir && data.programacion_id) {
      // Misma programación y mismo día; el producto, de cero.
      const dia = arrancaEl.value
      limpiarParaOtro()
      await cargarAbiertas()
      progSel.value = data.programacion_id
      await nextTick()
      arrancaEl.value = dia
      await cargarYaProgramado()
      return
    }
    cerrar()
  } catch (e) {
    // "Ese día no se abre" lo pregunta api/index.js; si dijo que no, se queda aquí.
    if (e.diaCerradoCancelado) return
    error.value = e.response?.data?.message ?? 'No se pudo crear la producción.'
  } finally {
    guardando.value = false
  }
}

// Lo del producto de cero, sin tocar a qué programación va ni cuándo.
function limpiarParaOtro() {
  const c = cuando.value, p = progSel.value, n = { ...nuevaProg.value }
  resetear()
  cuando.value = c
  progSel.value = p
  nuevaProg.value = n
}

function resetear() {
  cuando.value = 'ahora'
  progSel.value = 'nueva'
  nuevaProg.value = { tipo: 'semana', fecha: '', nombre: '', notas: '' }
  arrancaEl.value = ''
  yaProgramado.value = []
  asignados.value = {}
  modo.value = 'catalogo'
  busqueda.value = ''
  resultados.value = []
  productoSel.value = null
  nuevo.value = { nombre: '', categoria: '', precio_base: '', es_tapizado: false, tiene_tallas: false }
  cantidad.value = 1
  fechaCompromiso.value = ''
  variantesCat.value = []
  varianteSel.value = ''
  telaNueva.value = { marca: '', marca_tela: '', nombre_color: '', medida: '', precio_variante: '' }
  configGrupos.value = []
  comboConfigId.value = null
  specs.value = {}
  specsNotas.value = ''
  pasosSel.value = []
  prefab.value = null
  reponer.value = null
  error.value = ''
}

// "Reponer" desde Prefabricados (2026-12-14): la fila a la que vuelve la pieza
// y los pasos solo hasta donde se guarda (ej. hasta Esqueletería).
const reponer = ref(null)   // { id, medida, hastaEtapa }
function pasosHasta(etapa) {
  const base = pasosSel.value.length
    ? pasosSel.value.map(p => p.tipo_proceso)
    : [...tiposProceso.value].filter(t => t.clave !== 'despacho' && t.activo !== false)
        .sort((a, b) => (a.orden ?? 0) - (b.orden ?? 0)).map(t => t.clave)
  const i = base.indexOf(etapa)
  const hasta = i >= 0 ? base.slice(0, i + 1) : (pasosSel.value.length ? base : [etapa])
  return hasta.map((clave, idx) => ({ tipo_proceso: clave, orden: idx + 1 }))
}

function cerrar() {
  emit('close')
  setTimeout(resetear, 200)
}

watch(() => props.show, (v) => {
  if (!v) return
  resetear()
  // Desde la Programación: "Agregar producto" a una que ya existe, o "Programar" un día.
  if (props.programar) {
    cuando.value = 'programar'
    cargarAbiertas().then(() => {
      if (props.programar.programacionId && abiertas.value.some(a => a.id === props.programar.programacionId)) {
        progSel.value = props.programar.programacionId
      } else if (props.programar.fecha) {
        nuevaProg.value = { ...nuevaProg.value, tipo: props.programar.tipo ?? 'semana', fecha: props.programar.fecha }
      }
    })
  }
  const ini = props.inicial
  if (!ini?.productos?.length) return
  cantidad.value = ini.cantidad || 1
  const filas = ini.productos.map(p => ({ producto_id: p.id, producto: { id: p.id, nombre: p.nombre, categoria: p.categoria } }))
  // Un solo producto: queda escogido. Varios: se ofrecen para escoger.
  if (filas.length === 1) {
    const listo = elegirProducto(filas[0])
    if (ini.paraPrefabricadoId) {
      reponer.value = { id: ini.paraPrefabricadoId, medida: ini.medidaTexto ?? null, hastaEtapa: ini.hastaEtapa ?? null }
      Promise.resolve(listo).then(async () => {
        await cargarTipos()
        await nextTick()
        if (ini.hastaEtapa) pasosSel.value = pasosHasta(ini.hastaEtapa)
      })
    }
  } else resultados.value = filas
})
</script>

<template>
  <Transition name="fade">
    <div v-if="show" class="fixed inset-0 z-50 flex items-end sm:items-center justify-center" @click.self="cerrar">
      <div class="absolute inset-0 bg-black/40" />
      <div class="relative bg-white rounded-t-2xl sm:rounded-2xl w-full sm:max-w-lg p-5 space-y-4 max-h-[92vh] overflow-y-auto pb-8">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="text-lg font-bold text-gray-800">{{ cuando === 'programar' ? 'Programar producción' : 'Producir' }}</h3>
            <p class="text-xs text-gray-500">
              <template v-if="cuando === 'programar'">Lo mismo que Producir, pero arranca solo el día que le toca. La tela se aparta desde ya.</template>
              <template v-else>Fabricación interna, sin orden. Al terminar el último paso se elige si va a la Reserva de Fábrica o a despacho.</template>
            </p>
          </div>
          <button @click="cerrar" class="text-gray-400 text-2xl leading-none">&times;</button>
        </div>

        <!-- ¿Ya o programado? (2026-12-22) -->
        <div class="flex bg-gray-100 rounded-xl p-1 text-sm font-semibold">
          <button type="button" @click="cuando = 'ahora'"
            :class="['flex-1 py-1.5 rounded-lg transition-colors', cuando === 'ahora' ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            Producir ya
          </button>
          <button type="button" @click="cuando = 'programar'"
            :class="['flex-1 py-1.5 rounded-lg transition-colors', cuando === 'programar' ? 'bg-white shadow-sm text-gray-800' : 'text-gray-500']">
            Programar
          </button>
        </div>

        <!-- Programación: a cuál va y qué día arranca -->
        <div v-if="cuando === 'programar'" class="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50 p-3">
          <div>
            <p class="text-sm font-semibold text-gray-800 mb-1.5">¿En qué programación?</p>
            <div class="flex flex-wrap gap-1.5">
              <button v-for="a in abiertas" :key="a.id" type="button" @click="progSel = a.id"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold border text-left',
                  progSel === a.id ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-gray-300 text-gray-700']">
                {{ a.titulo }} · {{ a.productos }} prod.
              </button>
              <button type="button" @click="progSel = 'nueva'"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold border',
                  progSel === 'nueva' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-gray-300 text-gray-700']">
                + Nueva
              </button>
            </div>
          </div>

          <!-- Nueva: un día o una semana -->
          <div v-if="progSel === 'nueva'" class="space-y-2">
            <div class="flex flex-wrap gap-1.5">
              <button v-for="a in ATAJOS" :key="a.id" type="button" @click="usarAtajo(a)"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold border',
                  atajoActivo(a) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white border-gray-300 text-gray-700']">
                {{ a.label }}
              </button>
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div class="flex bg-white rounded-lg border border-gray-200 p-0.5 text-xs font-semibold">
                <button type="button" @click="nuevaProg.tipo = 'dia'"
                  :class="['flex-1 py-1.5 rounded-md', nuevaProg.tipo === 'dia' ? 'bg-gray-100 text-gray-800' : 'text-gray-500']">Un día</button>
                <button type="button" @click="nuevaProg.tipo = 'semana'"
                  :class="['flex-1 py-1.5 rounded-md', nuevaProg.tipo === 'semana' ? 'bg-gray-100 text-gray-800' : 'text-gray-500']">Una semana</button>
              </div>
              <input v-model="nuevaProg.fecha" type="date" :min="hoyBogota()" aria-label="Fecha de la programación"
                class="w-full rounded-lg border border-gray-300 px-3 py-1.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <p v-if="rangoNuevo" class="text-xs text-indigo-800">
              {{ nuevaProg.tipo === 'dia' ? 'Para el' : 'Semana' }} {{ tituloRango }}
            </p>
            <input v-model="nuevaProg.nombre" maxlength="120" placeholder="Nombre (opcional). Ej: Pedido de camas Unicentro"
              class="w-full rounded-lg border border-gray-300 px-3 py-1.5 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-blue-500" />
            <textarea v-model="nuevaProg.notas" rows="2" maxlength="1000" placeholder="Notas para el taller (opcional)"
              class="w-full rounded-lg border border-gray-300 px-3 py-1.5 text-sm bg-white resize-none focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>

          <!-- Qué día arranca este producto -->
          <div v-if="diasDelRango.length > 1">
            <p class="text-xs font-semibold text-gray-600 mb-1">¿Qué día arranca?</p>
            <div class="flex flex-wrap gap-1.5">
              <button v-for="d in diasDelRango" :key="d.fecha" type="button" @click="arrancaEl = d.fecha"
                :class="['px-2.5 py-1 rounded-full text-xs font-semibold border',
                  arrancaEl === d.fecha ? 'bg-indigo-600 text-white border-indigo-600'
                    : d.domingo ? 'bg-white border-gray-200 text-gray-400' : 'bg-white border-gray-300 text-gray-700']">
                {{ d.label }}
              </button>
            </div>
          </div>
          <AvisoDiaCerrado v-if="arrancaEl" :fecha="arrancaEl" que="Ese día" @usar="f => arrancaEl = f" />
          <p v-else-if="rango && !diasDelRango.length" class="text-xs text-red-700">Esa programación ya pasó: escoge otra fecha.</p>
          <p v-if="arrancaEl === hoyBogota()" class="text-xs text-indigo-800">Arranca hoy: entra al taller apenas lo programes.</p>

          <!-- Lo que ya va en esta programación -->
          <div v-if="yaProgramado.length" class="rounded-lg bg-white border border-indigo-100 px-2.5 py-2">
            <p class="text-xs font-semibold text-gray-600 mb-1">Ya en esta programación ({{ yaProgramado.length }})</p>
            <ul class="space-y-0.5">
              <li v-for="p in yaProgramado" :key="p.id" class="text-xs text-gray-700 flex gap-2">
                <span class="flex-1 min-w-0 truncate">{{ p.producto }} <span class="text-gray-400">x{{ p.cantidad }}</span></span>
                <span class="text-gray-500 shrink-0">{{ p.arranca_el ? corto(p.arranca_el) : '' }}</span>
              </li>
            </ul>
          </div>
        </div>

        <!-- Modo: catálogo / nuevo -->
        <div class="flex rounded-lg border border-gray-200 overflow-hidden text-sm font-medium">
          <button @click="modo = 'catalogo'; limpiarProducto()"
            :class="['flex-1 py-2 transition-colors', modo === 'catalogo' ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
            Del catálogo
          </button>
          <button @click="modo = 'nuevo'; limpiarProducto()"
            :class="['flex-1 py-2 transition-colors', modo === 'nuevo' ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50']">
            Producto nuevo
          </button>
        </div>

        <!-- Catálogo -->
        <div v-if="modo === 'catalogo'" class="space-y-2">
          <div v-if="!productoSel">
            <div class="relative">
            <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400" />
            <input v-model="busqueda" placeholder="Buscar producto por nombre o categoría..."
              class="w-full rounded-lg border border-gray-300 pl-10 pr-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div v-if="buscando" class="text-xs text-gray-400 mt-1">Buscando...</div>
            <QuisisteDecir v-else-if="!resultados.length" class="mt-2" :texto="busqueda" fuente="reserva" @usar="busqueda = $event" />
            <ul v-if="resultados.length" class="mt-1 border border-gray-200 rounded-lg divide-y max-h-56 overflow-y-auto">
              <li v-for="r in resultados" :key="r.producto_id">
                <button @click="elegirProducto(r)" class="w-full text-left px-3 py-2 hover:bg-blue-50 text-sm">
                  <span class="font-medium text-gray-800">{{ r.producto?.nombre }}</span>
                  <span class="text-gray-400"> · {{ r.producto?.categoria || 'sin categoría' }}</span>
                  <span v-if="r.producto?.es_tapizado" class="ml-1 text-[11px] text-purple-600">tapizado</span>
                  <span v-if="r.producto?.tiene_tallas" class="ml-1 text-[11px] text-amber-600">tallas</span>
                </button>
              </li>
            </ul>
          </div>
          <div v-else class="flex items-center justify-between bg-blue-50 rounded-lg px-3 py-2">
            <div class="text-sm">
              <p class="font-semibold text-blue-800">{{ productoSel.producto?.nombre }}</p>
              <p class="text-xs text-blue-600">{{ productoSel.producto?.categoria }}</p>
            </div>
            <button @click="limpiarProducto" class="text-xs text-blue-700 underline">Cambiar</button>
          </div>
        </div>

        <!-- Nuevo -->
        <div v-else class="space-y-2">
          <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Nombre del producto *</label>
            <input v-model="nuevo.nombre" placeholder="Ej: SOFA MONACO 3 puestos"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <label class="block text-xs font-medium text-gray-500 mb-1">Categoría</label>
              <ComboInput :model-value="nuevo.categoria" :options="categorias" placeholder="Elige o escribe..."
                @update:model-value="v => nuevo.categoria = v" />
            </div>
            <div>
              <label class="block text-xs font-medium text-gray-500 mb-1">Precio base *</label>
              <InputPesos v-model="nuevo.precio_base" placeholder="Ej: 1.200.000"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
          </div>
          <div class="flex gap-4 text-sm">
            <label class="flex items-center gap-1.5"><input type="checkbox" v-model="nuevo.es_tapizado" /> Lleva tela</label>
            <label class="flex items-center gap-1.5"><input type="checkbox" v-model="nuevo.tiene_tallas" /> Tiene tallas / medidas</label>
          </div>
        </div>

        <!-- Cantidad + fecha -->
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Cantidad *</label>
            <input v-numero="'entero'" v-model.number="cantidad" type="number" min="1"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>
          <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Fecha objetivo (opcional)</label>
            <input v-model="fechaCompromiso" type="date"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" />
          </div>
        </div>

        <!-- Tela / talla -->
        <div v-if="esTapizado || tieneTallas" class="space-y-2 border-t border-gray-100 pt-3">
          <p class="text-sm font-semibold text-gray-800">{{ esTapizado ? 'Tela / color' : 'Talla / medida' }}</p>

          <!-- Telas del catálogo ya registradas -->
          <div v-if="modo === 'catalogo' && variantesCat.length" class="flex flex-wrap gap-1.5">
            <button v-for="v in variantesCat" :key="v.id"
              @click="varianteSel = (varianteSel === v.id ? '' : v.id)"
              :class="['px-2.5 py-1 rounded-full text-xs font-medium border',
                varianteSel === v.id ? 'bg-blue-600 text-white border-blue-600' : 'bg-white border-gray-300 text-gray-600']">
              {{ [v.marca_tela, v.nombre_color, v.medida].filter(Boolean).join(' · ') || 'variante' }}
            </button>
          </div>

          <button @click="varianteSel = (varianteSel === 'nueva' ? '' : 'nueva')"
            :class="['text-xs font-medium', varianteSel === 'nueva' ? 'text-blue-700' : 'text-blue-600 hover:text-blue-800']">
            {{ varianteSel === 'nueva' ? '− Cancelar nueva' : '+ Nueva ' + (esTapizado ? 'tela' : 'talla') }}
          </button>

          <div v-if="varianteSel === 'nueva'" class="space-y-2 bg-gray-50 rounded-lg p-3">
            <template v-if="esTapizado">
              <EscogerTela :form="telaNueva" :claves="{ marca: 'marca', tipo: 'marca_tela', color: 'nombre_color' }" />
            </template>
            <template v-if="tieneTallas">
              <input v-model="telaNueva.medida" placeholder="Talla / medida (ej: 1.40 x 1.90)"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm" />
              <InputPesos v-model="telaNueva.precio_variante" placeholder="Precio de esta talla (opcional)"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm" />
            </template>
          </div>

          <!-- Medidas configurables (catálogo) -->
          <template v-if="modo === 'catalogo' && configGrupos.length">
            <div v-for="g in configGrupos" :key="g.tipo_variante_id">
              <p class="text-xs font-medium text-gray-500 mb-1 mt-1">{{ g.tipo?.nombre }}</p>
              <div class="flex flex-wrap gap-1.5">
                <button v-for="opt in g.items" :key="opt.id"
                  @click="comboConfigId = (comboConfigId === opt.id ? null : opt.id)"
                  :class="['px-2.5 py-1 rounded-full text-xs font-medium border',
                    comboConfigId === opt.id ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-gray-300 text-gray-600']">
                  {{ opt.opcion_nombre }}
                </button>
              </div>
            </div>
          </template>

          <!-- Cuánta tela gasta contra lo que hay (solo con el descuento
               automático encendido en Telas y el consumo del producto cargado).
               Se dice aquí, al elegir, no cuando el servidor rechace producir. -->
          <p
            v-if="necesidadTela"
            :class="['text-xs font-semibold rounded-lg px-2.5 py-1.5 border', necesidadTela.suficiente
              ? 'bg-green-50 border-green-200 text-green-700'
              : 'bg-red-50 border-red-200 text-red-700']"
          >
            <template v-if="necesidadTela.suficiente">
              ✓ Necesita {{ necesidadTela.metros_necesarios }} m y hay {{ necesidadTela.metros }} m libres.
            </template>
            <template v-else>
              ✕ No alcanza la tela: necesita {{ necesidadTela.metros_necesarios }} m y solo hay {{ necesidadTela.metros }} m libres.
              Elige otra tela o recarga el inventario de telas.
            </template>
          </p>

          <p class="text-[11px] text-gray-400">
            Si no eliges tela/medida, las unidades entran solo al stock base y el supervisor las reparte luego en Reserva.
          </p>
        </div>

        <!-- Especificaciones -->
        <div class="space-y-2 border-t border-gray-100 pt-3">
          <p class="text-sm font-semibold text-gray-800">Especificaciones <span class="text-gray-400 font-normal">— {{ template.titulo }}</span></p>
          <div class="grid grid-cols-2 gap-x-2 gap-y-3">
            <template v-for="campo in template.campos" :key="campo.key">
              <div :class="campo.type === 'text' || campo.type === 'select' ? 'col-span-2' : ''">
                <label class="block text-xs font-semibold text-gray-600 mb-1">{{ campo.label }}</label>
                <!-- Opciones de Gestión, o "Otro…" y escribir la que sea -->
                <CampoOpciones v-if="campo.type === 'select'" :model-value="specs[campo.key] ?? ''" :options="campo.options ?? []"
                  :etiqueta="campo.label" @update:model-value="v => specs[campo.key] = v" />
                <div v-else class="relative">
                  <input v-numero="modoEspecificacion(campo)" v-model="specs[campo.key]" :type="campo.type" :placeholder="campo.placeholder"
                    :class="['w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500', campo.unit ? 'pr-10' : '']" />
                  <span v-if="campo.unit" class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-gray-400">{{ campo.unit }}</span>
                </div>
              </div>
            </template>
          </div>
          <textarea v-model="specsNotas" rows="2" placeholder="Notas adicionales (opcional)"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm resize-none focus:outline-none focus:ring-2 focus:ring-blue-500" />
        </div>

        <!-- ¿Usar un prefabricado? (esqueleto ya hecho) -->
        <UsarPrefabricado
          v-if="modo === 'catalogo' && productoSel && !reponer"
          v-model="prefab"
          :producto-id="productoSel.producto_id"
          :preferido="inicial?.prefabricadoId ?? null"
          :cantidad-max="Number(cantidad) || 1"
          @elegido="e => pasosSel = quitarPasos(pasosSel, e.sugeridos)"
          @quitado="e => pasosSel = devolverPasos(pasosSel, e.sugeridos)"
        />

        <!-- Pasos -->
        <div class="space-y-2 border-t border-gray-100 pt-3">
          <p class="text-sm font-semibold text-gray-800">Pasos de producción <span class="text-gray-400 font-normal">(opcional)</span></p>
          <p v-if="reponer" class="text-xs text-amber-800 bg-amber-50 rounded-lg px-3 py-2">
            Para reponer Prefabricados<template v-if="reponer.medida"> ({{ reponer.medida }})</template>: al terminar el último paso entra sola ahí.
            <template v-if="reponer.hastaEtapa"> Los pasos van hasta {{ nombreProceso(reponer.hastaEtapa) }}.</template>
          </p>
          <p v-if="pasosDePlantillaDe && pasosSel.length" class="text-xs text-blue-700 bg-blue-50 rounded-lg px-3 py-2">
            Vienen marcados los pasos de {{ pasosDePlantillaDe }} (Gestión → Ajustes → Taller). Cámbialos si hace falta.
          </p>
          <p class="text-xs text-gray-400">
            Toca los procesos en el orden en que se hacen. Si no eliges ninguno, la pieza queda
            <strong>pendiente</strong> y le asignas los pasos después desde "Cambiar estado → En proceso".
          </p>
          <div class="rejilla">
            <button v-for="proc in PROCESOS" :key="proc.tipo" type="button" @click="togglePaso(proc.tipo)"
              :class="['w-full flex items-center gap-3 px-3 py-2.5 rounded-xl border-2 transition-all text-left',
                ordenDe(proc.tipo) ? 'border-blue-500 bg-blue-50' : 'border-gray-200 bg-white hover:border-gray-300']">
              <span :class="['w-7 h-7 rounded-full flex items-center justify-center text-sm font-bold flex-shrink-0',
                ordenDe(proc.tipo) ? 'bg-blue-500 text-white' : 'bg-gray-100 text-gray-400']">
                {{ ordenDe(proc.tipo) ?? '+' }}
              </span>
              <div>
                <p class="text-sm font-semibold text-gray-800">{{ proc.label }}</p>
                <p class="text-xs text-gray-500">{{ proc.desc }}</p>
              </div>
            </button>
          </div>
          <p v-if="pasosSel.length" class="text-xs text-blue-600">
            {{ pasosSel.map(p => labelProceso(p.tipo_proceso)).join(' → ') }}
          </p>
          <p v-else-if="cuando === 'programar'" class="text-xs text-amber-600">Sin pasos: el día que le toca queda pendiente y hay que armárselos desde el tablero.</p>
          <p v-else class="text-xs text-amber-600">Sin pasos: se crea pendiente, sin arrancar el taller.</p>
        </div>

        <!-- Quién hace cada paso (opcional, ahora o programado) -->
        <div v-if="pasosSel.length" class="border-t border-gray-100 pt-3">
          <AsignarPorPaso v-model="asignados" :pasos="pasosSel" :nombre-paso="labelProceso" />
        </div>

        <p v-if="error" class="text-xs text-red-600">{{ error }}</p>

        <div v-if="cuando === 'programar'" class="space-y-2">
          <button @click="enviar(true)" :disabled="guardando || !listoParaProducir || !listoParaProgramar"
            class="w-full bg-white border border-indigo-300 text-indigo-700 rounded-lg py-2.5 text-sm font-semibold hover:bg-indigo-50 disabled:opacity-50">
            Programar y agregar otro producto
          </button>
          <div class="flex gap-3">
            <button @click="cerrar" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">
              {{ yaProgramado.length ? 'Terminar' : 'Cancelar' }}
            </button>
            <button @click="enviar(false)" :disabled="guardando || !listoParaProducir || !listoParaProgramar"
              class="flex-1 bg-indigo-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-indigo-700 disabled:opacity-50">
              {{ guardando ? 'Programando...' : 'Programar' }}
            </button>
          </div>
        </div>
        <div v-else class="flex gap-3">
          <button @click="cerrar" class="flex-1 bg-gray-100 text-gray-700 rounded-lg py-2.5 text-sm font-semibold">Cancelar</button>
          <button @click="enviar(false)" :disabled="guardando || !listoParaProducir"
            class="flex-1 bg-blue-600 text-white rounded-lg py-2.5 text-sm font-semibold hover:bg-blue-700 disabled:opacity-50">
            {{ guardando ? 'Creando...' : (pasosSel.length ? 'Producir' : 'Crear pendiente') }}
          </button>
        </div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
