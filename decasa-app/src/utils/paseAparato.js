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

/**
 * Todos los pases de aquí: con ellos el servidor sabe si la persona ya había
 * entrado en este aparato, o si hay que avisar que es uno nuevo.
 */
export function cabeceraDeAparatos() {
  const todos = Object.values(leer()).join(',')
  return todos ? { 'X-Aparatos': todos } : {}
}

/** Cabeceras para entrar: el pase de ese correo o, si no hay, el último usado aquí. */
export function cabecerasDeEntrada(correo) {
  const pases = leer()
  const pase = pases[limpio(correo)] ?? Object.values(pases).at(-1)
  const confianzas = Object.values(leerConfianzas()).join(',')
  return { ...cabeceraDeAparatos(), ...(pase ? { 'X-Aparato': pase } : {}), ...(confianzas ? { 'X-Confianza': confianzas } : {}) }
}

/**
 * "Confiar en este aparato": la seña de cada cuenta que lo marcó. Con ella no
 * se pide el código aquí durante 30 días (la contraseña, siempre). Se queda al
 * cerrar sesión; el servidor la olvida al cambiar la contraseña.
 */
const CONFIANZA = 'confianzaAparato'

function leerConfianzas() {
  try { return JSON.parse(localStorage.getItem(CONFIANZA) ?? '{}') || {} } catch { return {} }
}

export function guardarConfianza(usuarioId, sena) {
  if (!usuarioId || !sena) return
  const todas = leerConfianzas()
  delete todas[usuarioId]
  // Las llaves son números y se ordenan solas: sobran las que no quepan.
  const demas = Object.entries(todas).slice(-(MAXIMO - 1))
  try {
    localStorage.setItem(CONFIANZA, JSON.stringify({ ...Object.fromEntries(demas), [usuarioId]: sena }))
  } catch { /* sin almacenamiento: se vuelve a pedir el código */ }
}
