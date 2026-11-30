/**
 * Seleccionar texto dentro de un modal ya no lo cierra.
 *
 * Queja del usuario (2026-11-30): en Editar y en muchos sitios, al seleccionar
 * una palabra o un texto entero con el mouse (arrastrando, o doble clic y
 * moviéndose un poco) para copiarlo, el modal se cerraba "como si le diera
 * clic afuera".
 *
 * Por qué: los modales se cierran con `@click.self` en el fondo oscuro, que
 * envuelve al panel. El navegador manda el `click` al ancestro común de donde
 * se apretó y donde se soltó: si se aprieta dentro del panel (en un texto o un
 * campo) y se suelta un poco por fuera, el clic le llega al fondo y `.self`
 * lo toma como un clic afuera. Pasaba en los ~120 modales de la app.
 *
 * Arreglo para todos de una vez, sin tocar cada modal: si un clic cae en un
 * elemento grande (un fondo que tapa la pantalla) y no se apretó y soltó en
 * ese mismo elemento, no fue un clic afuera: fue un arrastre que terminó ahí,
 * y se descarta antes de que llegue a cualquier manejador. Un clic de verdad
 * en el fondo (apretar y soltar ahí) cierra como siempre. Los botones,
 * enlaces y campos nunca son "grandes", así que su clic no se toca.
 */

let apretadoEn = null
let soltadoEn = null

/** ¿Tapa casi toda la pantalla? Así son los fondos de los modales. */
function esFondo(el) {
  if (!(el instanceof Element)) return false
  const r = el.getBoundingClientRect()
  return r.width >= window.innerWidth * 0.9 && r.height >= window.innerHeight * 0.6
}

export function instalarClicSinArrastre() {
  window.addEventListener('pointerdown', (e) => { apretadoEn = e.target; soltadoEn = null }, true)
  window.addEventListener('pointerup', (e) => { soltadoEn = e.target }, true)
  window.addEventListener('click', (e) => {
    // Un clic por teclado (Enter) o hecho por código no tiene arrastre.
    if (!e.isTrusted || e.detail === 0 || !apretadoEn) return
    const objetivo = e.target
    const fueArrastre = apretadoEn !== objetivo || (soltadoEn && soltadoEn !== objetivo)
    if (fueArrastre && esFondo(objetivo)) {
      e.stopImmediatePropagation()
      e.preventDefault()
    }
  }, true)
}
