/**
 * `v-numero`: el campo abre el teclado que le toca en el celular y no deja
 * escribir ni pegar letras. No toca el v-model: solo limpia lo que entra.
 *
 *   <input v-model="x" type="number" v-numero="'entero'" />    cantidades, días, pesos
 *   <input v-model="x" type="number" v-numero="'decimal'" />   porcentajes, horas, medidas
 *   <input v-model="x" v-numero="'tel'" />                     +57 300 123-4567
 *   <input v-model="x" v-numero="'documento'" />               cédula (o pasaporte: AB123456)
 *   <input v-model="x" v-numero="'nit'" />                     900.623.208-1
 *   <input v-model="x" v-numero="'alfanumerico'" />            documento extranjero con letras
 *   <input v-model="x" v-numero="'cuenta'" />                  cuenta bancaria con guiones
 *   <input v-model="x" v-numero="'mmdd'" />                    06-30 (el guion se pone solo)
 *
 * Con `null` no hace nada (campos que según el caso son de texto).
 * `.negativo` deja el signo menos.
 *
 * La plata sigue yendo en InputPesos cuando se quiere ver con puntos.
 */
import { quitarCentavos } from './pesos'

// El teclado de cada uno. Sin entrada = el de letras.
const TECLADO = {
  entero: 'numeric', decimal: 'decimal', tel: 'tel',
  documento: 'numeric', nit: 'numeric', cuenta: 'numeric', mmdd: 'numeric',
}

/** Lo que queda de un texto escrito en un campo de texto. */
export function limpiar(modo, texto, negativo = false) {
  const t = String(texto ?? '')
  const signo = negativo && t.trimStart().startsWith('-') ? '-' : ''

  switch (modo) {
    case 'entero':
      return signo + t.replace(/\D/g, '')

    // Un solo separador, coma o punto: el que escribió la persona.
    case 'decimal': {
      let visto = false
      return signo + t.replace(/[^\d.,]/g, '').replace(/[.,]/g, (s) => {
        if (visto) return ''
        visto = true
        return s
      })
    }

    case 'tel':
      return t.replace(/[^\d+\-() /.,;*#]/g, '')

    // La cédula es de números. Un documento extranjero empieza con pocas
    // letras (AB123456, V-12345678): se dejan hasta tres, y solo al principio.
    case 'documento': {
      const limpio = t.replace(/[^0-9A-Za-z.\- ]/g, '')
      const letras = limpio.match(/^[A-Za-z]{0,3}/)[0]
      return letras + limpio.slice(letras.length).replace(/[A-Za-z]/g, '')
    }

    case 'nit':
      return t.replace(/[^\d.\- ]/g, '')

    case 'alfanumerico':
      return t.replace(/[^0-9A-Za-zÑñ.\- ]/g, '')

    case 'cuenta':
      return t.replace(/[^\d\- ]/g, '')

    case 'mmdd': {
      const d = t.replace(/\D/g, '').slice(0, 4)
      return d.length > 2 ? `${d.slice(0, 2)}-${d.slice(2)}` : d
    }

    default:
      return t
  }
}

/**
 * Lo pegado en un campo de cantidad puede venir con puntos de miles, signo de
 * pesos o centavos: "$ 1.500.000,00" es 1500000, no 150000000.
 * `punto`: el campo es type="number", que solo entiende el punto decimal.
 */
export function limpiarPegado(modo, texto, { negativo = false, punto = false } = {}) {
  const t = String(texto ?? '').trim()
  if (modo === 'entero') return limpiar('entero', quitarCentavos(t), negativo)
  if (modo !== 'decimal') return limpiar(modo, t, negativo)

  const signo = negativo && t.startsWith('-') ? '-' : ''
  let n = t.replace(/[^\d.,]/g, '').replace(/^[.,]+|[.,]+$/g, '')
  const ultimo = Math.max(n.lastIndexOf('.'), n.lastIndexOf(','))
  if (ultimo >= 0) {
    const sep = n[ultimo]
    const otro = sep === '.' ? ',' : '.'
    // "1.234.567": el mismo separador repetido son miles, no decimales.
    const sonMiles = n.indexOf(sep) !== ultimo && !n.includes(otro)
    const entera = n.slice(0, sonMiles ? n.length : ultimo).replace(/[.,]/g, '')
    n = sonMiles ? entera : entera + (punto ? '.' : sep) + n.slice(ultimo + 1)
  }
  return signo + n
}

/** Lo que un type="number" no debe recibir (el navegador deja la "e" y los signos). */
function sobra(modo, data, negativo) {
  const permitido = modo === 'entero' ? '0-9' : '0-9.,'
  return new RegExp(`[^${permitido}${negativo ? '\\-' : ''}]`).test(data)
}

function alEscribir(e) {
  const el = e.target
  const { modo, negativo } = el._numero
  // De un type="number" no se puede leer lo que se escribió mal: ahí se frena antes.
  if (!modo || el.type === 'number') return

  const limpio = limpiar(modo, el.value, negativo)
  if (limpio === el.value) return

  // El cursor se queda detrás de lo mismo que tenía a la izquierda.
  const cursor = el.selectionStart ?? el.value.length
  const alFinal = cursor >= el.value.length
  const antes = limpiar(modo, el.value.slice(0, cursor), negativo).length
  el.value = limpio
  const p = alFinal ? limpio.length : Math.min(antes, limpio.length)
  el.setSelectionRange?.(p, p)
}

function antesDeEscribir(e) {
  const el = e.target
  const { modo, negativo } = el._numero
  if (!modo || el.type !== 'number' || !e.data) return
  // Lo pegado lo atiende alPegar.
  if (!e.inputType?.startsWith('insert') || !sobra(modo, e.data, negativo)) return

  e.preventDefault()
  // Un teclado con sugerencias puede meter varias letras y números de un golpe:
  // los números sí entran.
  // (en el turno siguiente: dentro de este evento el navegador no deja insertar)
  if (e.data.length > 1) setTimeout(() => insertar(el, limpiarPegado(modo, e.data, { negativo, punto: true })))
}

function insertar(el, texto) {
  if (texto === '') return
  if (!document.execCommand('insertText', false, texto)) {
    el.value = texto
    el.dispatchEvent(new Event('input', { bubbles: true }))
  }
}

function alPegar(e) {
  const el = e.target
  const { modo, negativo } = el._numero
  const esNumber = el.type === 'number'
  // En los de texto, solo las cantidades necesitan leer el pegado entero.
  if (!modo || (!esNumber && modo !== 'entero' && modo !== 'decimal')) return

  const pegado = e.clipboardData?.getData('text') ?? ''
  const limpio = limpiarPegado(modo, pegado, { negativo, punto: esNumber })
  if (limpio === pegado) return

  e.preventDefault()
  insertar(el, limpio)
}

function poner(el, { value, modifiers }) {
  const modo = value || null
  const puesto = el._numero?.puesto
  el._numero = { modo, negativo: !!modifiers.negativo, puesto: false }
  // Con signo menos se deja el teclado que traiga el campo: el numérico del
  // iPhone no tiene esa tecla.
  const teclado = el._numero.negativo ? null : TECLADO[modo]
  if (teclado) {
    el.setAttribute('inputmode', teclado)
    el._numero.puesto = true
  } else if (puesto) el.removeAttribute('inputmode')
}

export const vNumero = {
  created(el, binding) {
    poner(el, binding)
    // En captura: así se limpia antes de que v-model (y el @input) lean el valor.
    el.addEventListener('input', alEscribir, true)
    el.addEventListener('beforeinput', antesDeEscribir)
    el.addEventListener('paste', alPegar)
  },
  // Después de que Vue repinte el elemento (un :inputmode no debe ganarle).
  mounted: poner,
  updated: poner,
}

/** Modo para un documento según su tipo (CC, NIT, pasaporte…). */
export function modoDocumento(tipo) {
  if (tipo === 'NIT') return 'nit'
  if (['PP', 'DIE', 'PEP', 'FOREIGN_NIT'].includes(tipo)) return 'alfanumerico'
  return 'documento'
}

/** Campos de las plantillas de especificaciones: con unidad (cm) son medidas; sin ella, conteos. */
export function modoEspecificacion(campo) {
  if (campo?.type !== 'number') return null
  return campo.unit ? 'decimal' : 'entero'
}
