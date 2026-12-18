import { watch, nextTick, onBeforeUnmount } from 'vue'

/**
 * Scroll infinito: pide la página siguiente cuando el marcador del final de la
 * lista (un <div ref="...">) se acerca a la pantalla. Es la misma forma de
 * Inventario (IntersectionObserver con 200 px de margen), sacada aquí para la
 * Reserva y Prefabricados (usuario, 2026-12-18: "que cargue solo al llegar al
 * final").
 *
 * Lo que arregla de paso:
 * - El marcador vive dentro de un v-if (pestañas, cargando): cuando se vuelve a
 *   crear, se observa el nuevo. Antes se seguía mirando el viejo y no cargaba.
 * - Si al terminar una página el marcador sigue a la vista (pantalla alta o
 *   lista corta), pide la siguiente sin esperar a que la persona mueva el dedo.
 * - Nunca pide mientras otra va en camino ni cuando ya no hay más.
 *
 * @param {import('vue').Ref<HTMLElement|null>} marcador
 * @param {{ hayMas: () => boolean, cargando: () => boolean, cargarMas: () => void, margen?: string }} op
 */
export function useCargarAlFinal(marcador, { hayMas, cargando, cargarMas, margen = '200px' }) {
  let visible = false
  const observer = typeof IntersectionObserver === 'undefined' ? null : new IntersectionObserver((entries) => {
    visible = entries.some(e => e.isIntersecting)
    pedirSiToca()
  }, { rootMargin: margen })

  function pedirSiToca() {
    if (visible && hayMas() && !cargando()) cargarMas()
  }

  // Volver a observar hace que el navegador diga otra vez si se ve.
  function revisar() {
    const el = marcador.value
    if (!observer || !el) return
    observer.unobserve(el)
    observer.observe(el)
  }

  watch(marcador, (el, viejo) => {
    if (!observer) return
    if (viejo) observer.unobserve(viejo)
    visible = false
    if (el) observer.observe(el)
  }, { flush: 'post' })

  // Terminó de cargar y queda más: si el marcador sigue a la vista, otra página.
  watch(() => [cargando(), hayMas()], ([c, m]) => {
    if (!c && m) nextTick(revisar)
  })

  onBeforeUnmount(() => observer?.disconnect())

  return { revisar }
}
