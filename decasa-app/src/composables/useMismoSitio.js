import { nextTick, onBeforeUnmount } from 'vue'

/**
 * Que una lista no se corra cuando algo cambia por encima de lo que se mira.
 *
 * Guardar la altura en píxeles no alcanza: si entra una orden nueva arriba, o a
 * las tarjetas les llega una marca que las hace más altas (mensajes sin leer),
 * esa misma altura ya cae en otra tarjeta y parece que la lista "se subió"
 * (usuario, 2026-12-23). Aquí se recuerda QUÉ tarjetas estaban a la vista y en
 * qué punto de la pantalla, y se devuelven ahí. Android compensa algo de esto
 * solo; el iPhone no.
 *
 * Cada tarjeta lleva `data-sitio="<id>"`, y la lista `[overflow-anchor:none]`
 * para que el navegador no corrija también por su lado.
 */
const EN_EL_TOPE = 20   // arriba del todo, lo nuevo sí tiene que verse

export function useMismoSitio(lista) {
  const tarjetas = () => [...(lista.value?.querySelectorAll('[data-sitio]') ?? [])]

  /** Las tarjetas a la vista: [{ id, top }]. Vacío si se está en el tope. */
  function mirar() {
    if (window.scrollY < EN_EL_TOPE) return []
    const vistas = []
    for (const el of tarjetas()) {
      const { top, bottom } = el.getBoundingClientRect()
      if (top > window.innerHeight) break
      if (bottom > 0) vistas.push({ id: el.dataset.sitio, top })
    }
    return vistas
  }

  /**
   * Vuelve a poner esas tarjetas donde estaban. Se toma el corrimiento de la
   * mitad de ellas: si justo una cambió de puesto (se canceló y se fue al
   * final), no se lleva la pantalla detrás.
   * @returns {boolean} false si ya no queda ninguna.
   */
  function volverA(vistas) {
    if (!vistas?.length) return false
    const porId = new Map(tarjetas().map(el => [el.dataset.sitio, el]))
    const corridas = vistas
      .filter(v => porId.has(v.id))
      .map(v => porId.get(v.id).getBoundingClientRect().top - v.top)
      .sort((a, b) => a - b)
    if (!corridas.length) return false
    const d = corridas[Math.floor(corridas.length / 2)]
    if (Math.abs(d) >= 1) window.scrollBy({ top: d, behavior: 'instant' })
    return true
  }

  /** Hace un cambio en la pantalla sin que se corra lo que se está mirando. */
  async function sinCorrerse(cambiar) {
    const vistas = mirar()
    cambiar()
    await nextTick()
    volverA(vistas)
  }

  // Recién vuelto, van llegando cosas que cambian alturas (tiendas, nombres de
  // los pasos, mensajes sin leer). Se sostiene el sitio hasta que la persona
  // toque o mueva algo: desde ahí manda ella.
  const MANOS = ['wheel', 'touchstart', 'pointerdown', 'keydown']
  let observador = null
  let reloj = null

  function soltar() {
    observador?.disconnect()
    observador = null
    clearTimeout(reloj)
    MANOS.forEach(e => window.removeEventListener(e, soltar))
  }

  function sostener(vistas, ms = 6000) {
    soltar()
    if (!lista.value || !vistas?.length) return
    volverA(vistas)
    observador = new ResizeObserver(() => volverA(vistas))
    observador.observe(lista.value)
    MANOS.forEach(e => window.addEventListener(e, soltar, { passive: true }))
    reloj = setTimeout(soltar, ms)
  }

  onBeforeUnmount(soltar)

  return { mirar, sinCorrerse, sostener }
}
