/**
 * Lo que sugieren los buscadores mientras se escribe, y el "¿Quizás quisiste
 * decir?" (usuario, 2026-12-24).
 *
 * Los nombres se piden UNA vez al tocar el buscador (GET /buscador/{fuente}) y
 * se filtran aquí, en el aparato: ninguna petición por letra, así responde al
 * instante aunque la red esté lenta. Viven solo en la memoria de la pestaña y
 * por sesión: con otro perfil se vuelven a pedir.
 *
 * Los errores que se perdonan son los mismos del servidor
 * (App\Support\NombresParecidos): cambiar una regla aquí es cambiarla allá.
 */
import api from '@/api/index'

const DURA_MS = 10 * 60_000
const guardados = new Map()   // sesión|fuente → { promesa, hasta }

/** Los nombres de una fuente, ya listos para comparar. Nunca falla: sin red, sin sugerencias. */
export function nombresDe(fuente) {
  const llave = `${localStorage.getItem('token') ?? ''}|${fuente}`
  let g = guardados.get(llave)
  if (!g || g.hasta < Date.now()) {
    g = {
      hasta: Date.now() + DURA_MS,
      promesa: api.get(`/buscador/${fuente}`, { silencioso: true })
        .then(({ data }) => preparar(data))
        .catch(() => { guardados.delete(llave); return [] }),
    }
    guardados.set(llave, g)
  }
  return g.promesa
}

export function normalizar(texto) {
  return String(texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
}

const palabrasDe = (texto) => normalizar(texto).split(/[^a-z0-9]+/).filter(Boolean)

/** [nombre | [nombre, detalle] | {nombre, detalle}] → listos y sin repetir. */
export function preparar(lista) {
  const vistos = new Set()
  const listos = []
  for (const x of lista ?? []) {
    const nombre  = String((Array.isArray(x) ? x[0] : typeof x === 'object' ? x?.nombre : x) ?? '').trim()
    const detalle = (Array.isArray(x) ? x[1] : typeof x === 'object' ? x?.detalle : '') || ''
    const palabras = palabrasDe(nombre)
    const clave = palabras.join(' ')
    if (!clave || vistos.has(clave)) continue
    vistos.add(clave)
    listos.push({ nombre, detalle: String(detalle), palabras, clave })
  }
  return listos
}

/**
 * Lo que se sugiere para `texto`: `{ lista, parecidos }`.
 * Primero lo que lo contiene (las que empiezan así, antes); si nada lo tiene,
 * los que se le parecen, y `parecidos` dice que hubo que adivinar.
 */
export function sugerir(texto, listos, cuantos = 6) {
  const buscadas = palabrasDe(texto)
  if (!buscadas.length || !listos?.length) return { lista: [], parecidos: false }
  const entero = buscadas.join(' ')

  const directas = []
  for (const n of listos) {
    let puntos
    if (n.clave.startsWith(entero)) puntos = 0
    else if (buscadas.every(b => n.palabras.some(p => p.startsWith(b)))) puntos = 1
    else if (entero.length >= 3 && n.clave.includes(entero)) puntos = 2
    else continue
    directas.push({ n, puntos })
  }
  if (directas.length) {
    directas.sort((a, b) => a.puntos - b.puntos || a.n.clave.length - b.n.clave.length || a.n.clave.localeCompare(b.n.clave))
    return { lista: directas.slice(0, cuantos).map(d => d.n), parecidos: false }
  }
  return { lista: parecidosA(buscadas, listos, cuantos), parecidos: true }
}

function parecidosA(palabras, listos, cuantos) {
  const buscadas = palabras.filter(p => p.length >= 3)
  if (!buscadas.length) return []
  // Un número o una palabra corta ("produto 9") no alcanza para adivinar, pero sí para poner primero al que la tiene.
  const cortas = palabras.filter(p => p.length < 3)
  // Cada palabra distinta se compara una vez: "González" está en cientos de nombres.
  const memos = buscadas.map(() => new Map())
  const puntajes = []
  for (const n of listos) {
    let total = 0
    for (let i = 0; i < buscadas.length && total !== null; i++) {
      const b = buscadas[i]
      const tope = tolerancia(b)
      let mejor = Infinity
      for (const p of n.palabras) {
        let d = memos[i].get(p)
        if (d === undefined) memos[i].set(p, d = cercania(b, p, tope))
        if (d < mejor) mejor = d
        if (!mejor) break
      }
      total = mejor > tope ? null : total + mejor
    }
    if (total === null) continue
    const faltan = cortas.filter(c => !n.palabras.some(p => p.startsWith(c))).length
    const deMas  = Math.max(0, n.palabras.length - palabras.length)
    puntajes.push({ n, p: total + faltan + deMas * 0.1 })
  }
  puntajes.sort((a, b) => a.p - b.p || a.n.clave.localeCompare(b.n.clave))
  return puntajes.slice(0, cuantos).map(x => x.n)
}

const tolerancia = ({ length: l }) => (l <= 3 ? 0 : l <= 5 ? 1 : l <= 8 ? 2 : 3)

function cercania(b, n, tope) {
  if (n.startsWith(b)) return 0
  let mejor = tope + 1
  if (Math.abs(n.length - b.length) <= tope) mejor = distancia(b, n)
  if (n.length > b.length) mejor = Math.min(mejor, distancia(b, n.slice(0, b.length)))
  return mejor
}

/** Letras por tocar para pasar de una a otra; invertir dos seguidas cuenta una. */
function distancia(a, b) {
  let antes2 = null
  let antes = Array.from({ length: b.length + 1 }, (_, j) => j)
  for (let i = 1; i <= a.length; i++) {
    const fila = [i]
    for (let j = 1; j <= b.length; j++) {
      const costo = a[i - 1] === b[j - 1] ? 0 : 1
      fila[j] = Math.min(antes[j] + 1, fila[j - 1] + 1, antes[j - 1] + costo)
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) fila[j] = Math.min(fila[j], antes2[j - 2] + 1)
    }
    antes2 = antes
    antes = fila
  }
  return antes[b.length]
}

/**
 * Para las listas que se filtran en el aparato: ¿está lo buscado en alguno de
 * estos campos? Sin tildes ni mayúsculas y con las palabras en cualquier orden.
 */
export function coincide(buscado, ...campos) {
  const palabras = normalizar(buscado).split(/\s+/).filter(Boolean)
  if (!palabras.length) return true
  const donde = normalizar(campos.filter(Boolean).join(' '))
  return palabras.every(p => donde.includes(p))
}
