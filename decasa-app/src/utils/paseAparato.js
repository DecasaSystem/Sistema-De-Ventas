/**
 * El pase de cada cuenta que ya entró en este aparato (ver PaseDeAparato en el
 * servidor). Se manda al entrar: así, si alguien falla la contraseña de esa
 * persona a propósito desde otro lado, aquí se puede seguir entrando. No abre
 * nada por sí solo, por eso se queda guardado aunque se cierre la sesión.
 */
const LLAVE = 'pasesAparato'
const MAXIMO = 8

const limpio = (correo) => String(correo ?? '').trim().toLowerCase()

function leer() {
  try { return JSON.parse(localStorage.getItem(LLAVE) ?? '{}') || {} } catch { return {} }
}

export function guardarPase(correo, pase, { siFalta = false } = {}) {
  const c = limpio(correo)
  if (!c || !pase) return
  const pases = leer()
  if (siFalta && pases[c]) return
  delete pases[c] // que quede de último: el más reciente
  pases[c] = pase
  try {
    localStorage.setItem(LLAVE, JSON.stringify(Object.fromEntries(Object.entries(pases).slice(-MAXIMO))))
  } catch { /* sin almacenamiento: se entra igual, sin el pase */ }
}

/** Cabeceras para entrar: el pase de ese correo o, si no hay, el último usado aquí. */
export function cabecerasDeEntrada(correo) {
  const pases = leer()
  const pase = pases[limpio(correo)] ?? Object.values(pases).at(-1)
  return pase ? { 'X-Aparato': pase } : {}
}
