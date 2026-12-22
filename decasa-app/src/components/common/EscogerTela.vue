<script setup>
/**
 * Escoger la tela: Marca → Tipo → Color, un paso a la vez.
 *
 * Antes eran tres ComboInput con la lista colgando debajo del campo. Dentro de
 * una hoja inferior, en el celular, la lista salía por debajo de la pantalla y
 * no se veía nada (usuario, 2026-12-22: "en móvil aparece abajo y no se ve
 * nada"). Ahora cada paso es una lista con buscador (`ListaEscoger`); lo ya
 * escogido queda como un renglón con "Cambiar". Se usa en Reserva (nueva
 * variante), Surtir (especificaciones) y Producir (nueva tela).
 *
 * `form` es el objeto del padre y se cambia en sitio, así cada pantalla guarda
 * la tela donde ya la guardaba. `claves` dice cómo se llaman sus campos:
 *   - marca, tipo, color: lo escogido.
 *   - marcaManual, tipoManual, colorManual (opcionales): si vienen, "Otro…"
 *     deja 'Otro' en el campo y lo escrito va en el manual (Reserva). Si no
 *     vienen, lo escrito va directo en el mismo campo (Surtir, Producir).
 */
import { computed, reactive, ref, watch } from 'vue'
import ListaEscoger from '@/components/common/ListaEscoger.vue'
import { marcasOrdenadas, tiposTelaDeM, coloresDeTela } from '@/data/telasCatalogo'
import { useTelaFotos } from '@/composables/useTelaFotos'

const props = defineProps({
  form:   { type: Object, required: true },
  claves: {
    type: Object,
    default: () => ({
      marca: 'marca', tipo: 'marca_tela', color: 'nombre_color',
      marcaManual: 'marcaManual', tipoManual: 'telaManual', colorManual: 'colorManual',
    }),
  },
  // Texto chico (Surtir lo pinta dentro de una tarjeta de especificaciones).
  compacto: { type: Boolean, default: false },
  // De dónde salen las listas. Sin esto, del catálogo de telas. Nueva orden
  // pasa solo las telas con metros: { marcas(), tipos(marca), colores(marca, tipo) }.
  fuente:   { type: Object, default: null },
  // Línea gris bajo cada color (ej. '12 m libres'): (marca, tipo, color) => texto.
  detalleColor: { type: Function, default: null },
})

const { cargarFotosTela, fotoDeTela } = useTelaFotos()
cargarFotosTela()

const OTRO  = 'Otro'
const PASOS = ['marca', 'tipo', 'color']
const SIGUIENTES = { marca: ['tipo', 'color'], tipo: ['color'], color: [] }
const TITULOS = { marca: 'Marca fabricante', tipo: 'Tipo de tela', color: 'Color' }
const OTRO_TEXTO = { marca: 'Otra marca…', tipo: 'Otra tela…', color: 'Otro color…' }
const ESCRIBIR = { marca: 'Nombre de la marca…', tipo: 'Nombre de la tela…', color: 'Nombre del color…' }

// Qué paso se abrió con "Cambiar". null = el primero que falta.
const cambiando = ref(null)
// Pasos en que se escogió "Otro…" (solo cuando no hay campo manual).
const escrito = reactive({ marca: false, tipo: false, color: false })
// La hoja arma un formulario nuevo cada vez que se abre: arrancar desde el primer paso.
watch(() => props.form, () => {
  cambiando.value = null
  PASOS.forEach(p => { escrito[p] = false })
})

const val    = (p) => props.form[props.claves[p]] ?? ''
const poner  = (p, v) => { props.form[props.claves[p]] = v }
const manual = (p) => props.claves[`${p}Manual`]
const ponerManual = (p, v) => { if (manual(p)) props.form[manual(p)] = v }

// Lo que vale de cada paso para buscar el siguiente: solo si salió de la lista.
const delCatalogo = (p) => (enOtro(p) ? '' : val(p))

function opcionesDe(p) {
  const f = props.fuente
  // La marca no mira nada antes de ella: enOtro('marca') pide esta lista.
  if (p === 'marca') return f ? f.marcas() : marcasOrdenadas.value
  const m = delCatalogo('marca')
  if (p === 'tipo')  return m ? (f ? f.tipos(m) : tiposTelaDeM(m)) : []
  const t = delCatalogo('tipo')
  return m && t ? (f ? f.colores(m, t) : coloresDeTela(m, t)) : []
}
const conLista = (p) => opcionesDe(p).length > 0

// "Otro…": escrito a mano (o lo que ya traía el campo y no está en la lista).
function enOtro(p) {
  if (manual(p)) return val(p) === OTRO
  if (escrito[p]) return true
  return !!val(p) && conLista(p) && !opcionesDe(p).includes(val(p))
}
const conCampo = (p) => enOtro(p) || !conLista(p)
// Con campo manual, lo escrito vive ahí (por "Otro…" o porque no había lista).
const textoDe  = (p) => (manual(p) && (val(p) === OTRO || !conLista(p)) ? props.form[manual(p)] ?? '' : val(p))
const listo    = (p) => String(textoDe(p)).trim() !== '' && textoDe(p) !== OTRO

const visible = (p) => p === 'marca' || (p === 'tipo' ? (!!val('marca') || escrito.marca) : (listo('tipo') || (!!val('tipo') && val('tipo') !== OTRO)))

// El paso abierto: el que se pidió cambiar o el primero con lista sin escoger.
const pasoAbierto = computed(() => {
  if (cambiando.value) return cambiando.value
  return PASOS.find(p => visible(p) && conLista(p) && !enOtro(p) && !val(p)) ?? null
})

function opcionesLista(p) {
  const fotos = p === 'color'
  return [
    ...opcionesDe(p).map(n => ({ id: n, nombre: n, foto: fotos ? (fotoDeTela(delCatalogo('marca'), delCatalogo('tipo'), n, 0) || undefined) : undefined,
      detalle: fotos && props.detalleColor ? (props.detalleColor(delCatalogo('marca'), delCatalogo('tipo'), n) || undefined) : undefined })),
    { id: OTRO, nombre: OTRO_TEXTO[p], detalle: 'No está en la lista: escribirlo' },
  ]
}

function limpiarDesde(p) {
  for (const s of SIGUIENTES[p]) { poner(s, ''); ponerManual(s, ''); escrito[s] = false }
}

function escoger(p, v) {
  const antes = val(p)
  if (v === OTRO) {
    if (manual(p)) { poner(p, OTRO); ponerManual(p, '') }
    else { poner(p, ''); escrito[p] = true }
  } else {
    poner(p, v); ponerManual(p, ''); escrito[p] = false
  }
  if (v !== antes) limpiarDesde(p)
  cambiando.value = null
}

// Volver a la lista desde lo escrito a mano.
function verLista(p) {
  escrito[p] = false
  poner(p, ''); ponerManual(p, '')
  limpiarDesde(p)
  cambiando.value = p
}

function alEscribir(p, v) {
  if (manual(p)) ponerManual(p, v)
  else poner(p, v)
}

const fotoColor = computed(() => {
  const c = val('color')
  return c && !enOtro('color') ? fotoDeTela(delCatalogo('marca'), delCatalogo('tipo'), c, 80) : ''
})

const etiqueta = computed(() => props.compacto ? 'text-[11px] font-medium text-gray-500 mb-1' : 'text-sm font-medium text-gray-700 mb-1.5')
</script>

<template>
  <div class="space-y-3 min-w-0">
    <template v-for="(p, i) in PASOS" :key="p">
      <section v-if="visible(p)" class="min-w-0">
        <p :class="etiqueta">{{ i + 1 }}. {{ TITULOS[p] }}</p>

        <ListaEscoger v-if="pasoAbierto === p && conLista(p)" :model-value="val(p)" :opciones="opcionesLista(p)"
          :placeholder="`Buscar ${p === 'marca' ? 'marca' : p === 'tipo' ? 'tela' : 'color'}…`" :etiqueta="TITULOS[p]"
          @update:model-value="v => escoger(p, v)" />

        <button v-else-if="val(p) && !enOtro(p) && conLista(p)" type="button" @click="cambiando = p"
          class="w-full flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-left hover:bg-gray-50">
          <img v-if="p === 'color' && fotoColor" :src="fotoColor" alt="" data-sin-visor class="w-9 h-9 rounded-lg object-cover bg-gray-100 shrink-0" />
          <span class="flex-1 min-w-0 text-sm font-semibold text-gray-800 truncate">{{ val(p) }}</span>
          <span class="text-xs font-semibold text-blue-600 shrink-0">Cambiar</span>
        </button>

        <template v-if="conCampo(p) && pasoAbierto !== p">
          <input :value="textoDe(p) === OTRO ? '' : textoDe(p)" type="text" :placeholder="ESCRIBIR[p]"
            @input="e => alEscribir(p, e.target.value)"
            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-purple-500" />
          <button v-if="conLista(p)" type="button" @click="verLista(p)"
            class="mt-1 text-xs font-semibold text-blue-600">Escoger de la lista</button>
        </template>
      </section>
    </template>
  </div>
</template>
