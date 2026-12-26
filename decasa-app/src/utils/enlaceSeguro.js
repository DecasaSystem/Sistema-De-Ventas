/**
 * Los enlaces que vienen de datos (una foto guardada, el chat de un cliente, un
 * enlace de Herramientas) no pueden ejecutar nada en la app.
 *
 * Un `javascript:` guardado como enlace corre con la sesión de quien lo toca. El
 * servidor ya no deja guardar archivos que no sean nuestros, pero quedan los
 * datos de antes y los enlaces de verdad a otros sitios. En vez de acordarse en
 * cada `:href`, se frena en un solo punto antes de que el clic llegue a nadie.
 */
const PERMITIDOS = new Set(['http:', 'https:', 'tel:', 'mailto:', 'sms:', 'blob:', 'whatsapp:'])

/** El enlace si se puede abrir; null si es peligroso o no es un enlace. */
export function enlaceSeguro(url) {
  if (!url) return null
  try {
    const u = new URL(String(url), window.location.href)
    return PERMITIDOS.has(u.protocol) ? u.href : null
  } catch {
    return null
  }
}

/** window.open para un enlace que viene de datos. Devuelve false si no se abrió. */
export function abrirEnlace(url) {
  const seguro = enlaceSeguro(url)
  if (!seguro) return false
  window.open(seguro, '_blank', 'noopener')
  return true
}

function frenar(e) {
  const a = e.target instanceof Element ? e.target.closest('a[href], area[href]') : null
  if (!a || enlaceSeguro(a.getAttribute('href'))) return
  e.preventDefault()
  e.stopImmediatePropagation()
}

/** En la ventana y antes que todos: vale también para el botón del medio. */
export function instalarEnlacesSeguros() {
  window.addEventListener('click', frenar, true)
  window.addEventListener('auxclick', frenar, true)
}
