/**
 * Toda foto de la app se abre en grande al tocarla (pedido del usuario, 2026-12-05:
 * "poder abrir las fotos en todo lado donde hayan o donde se pongan").
 *
 * Antes solo abrían las que alguien había envuelto en un enlace o les había puesto
 * un @click a mano: muchas miniaturas (productos de la orden, entregas, surtidos,
 * telas, costos…) se veían chiquitas y no había cómo agrandarlas. Ahora App.vue
 * escucha los toques en toda la página y, si caen en una <img> que no tiene otra
 * tarea, la abre en el visor (VisorFoto.vue, con Descargar y Compartir).
 *
 * Una foto NO se abre sola cuando:
 *  - está dentro de algo que ya hace otra cosa al tocarlo: enlace, botón, label,
 *    campo, [role=button|link|tab|option] o un elemento con `cursor-pointer`
 *    (las tarjetas que abren una orden, los selectores de producto…). Ese
 *    elemento manda.
 *  - lleva `data-sin-visor` (ella o un ancestro): para excepciones a mano.
 *  - es un archivo de la propia app (logo, íconos): solo se abren fotos de
 *    afuera (Cloudinary) y las que se acaban de tomar (data:, blob:).
 *  - es muy chiquita (menos de 28 px: un ícono dentro de un campo).
 *  - otra parte de la pantalla ya abrió el visor con ese mismo toque.
 *
 * El cursor de lupa sale del mismo selector (main.css): si se cambia aquí, cambiarlo allá.
 */

export const NO_TOCABLE = 'a, button, label, input, select, textarea, summary, [role="button"], [role="link"], [role="tab"], [role="option"], [role="switch"], .cursor-pointer, [data-sin-visor]'

const TAMANO_MINIMO = 28

/** La dirección de la foto, si es de las que se abren; si no, null. */
export function fuenteAbrible(img) {
  const src = img.currentSrc || img.getAttribute('src') || ''
  if (!src) return null
  if (src.startsWith('data:image/') || src.startsWith('blob:')) return src
  try {
    const url = new URL(src, window.location.href)
    if (url.origin === window.location.origin) return null // logo, íconos de la app
    if (!/^https?:$/.test(url.protocol)) return null
  } catch {
    return null
  }
  return src
}

/** ¿Este <img> abre el visor al tocarlo? */
export function esFotoTocable(img) {
  if (!img || img.tagName !== 'IMG') return false
  if (img.closest(NO_TOCABLE)) return false
  const r = img.getBoundingClientRect()
  if (r.width < TAMANO_MINIMO || r.height < TAMANO_MINIMO) return false
  return !!fuenteAbrible(img)
}

/**
 * Las fotos que van juntas en el visor (para pasar de una a otra): las tocables del
 * mismo grupo. El grupo es el ancestro más cercano marcado `data-galeria`; si no hay,
 * el papá de la foto y, si ahí está sola, el abuelo (fila de miniaturas con cada foto
 * en su cajita). Nunca más arriba: juntaría fotos que no tienen que ver.
 */
export function fotosDelGrupo(img) {
  const propia = fuenteAbrible(img)
  const marcado = img.closest('[data-galeria]')
  const papa = img.parentElement
  const abuelo = papa?.parentElement
  // Siempre a la misma profundidad que la foto tocada: hermanas directas, o
  // primas (cada una en su cajita dentro del mismo abuelo). Una foto suelta
  // al lado de la cajita no es de la fila.
  const grupos = marcado
    ? [[...marcado.querySelectorAll('img')]]
    : [
        papa ? [...papa.querySelectorAll(':scope > img')] : [],
        abuelo ? [...abuelo.querySelectorAll(':scope > * > img')] : [],
      ]
  for (const imgs of grupos) {
    const fotos = [...new Set(imgs.filter(esFotoTocable).map(fuenteAbrible))]
    if (fotos.length > 1 && fotos.includes(propia)) return { fotos, indice: fotos.indexOf(propia) }
  }
  return { fotos: [propia], indice: 0 }
}
