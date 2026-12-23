/**
 * Lo que piden casi todas las pantallas y casi nunca cambia (tiendas,
 * categorías, roles, la fábrica) se pide una vez y se recuerda un rato.
 *
 * Cada módulo volvía a pedir la lista de tiendas al abrirse, y varios la
 * esperaban antes de empezar a cargar lo suyo: una vuelta entera al servidor
 * (~1 s) en cada pantalla (2026-12-23). Vive solo en la memoria de la pestaña,
 * por sesión (con otro perfil se vuelve a pedir).
 *
 * Para que no se quede viejo:
 *   - Cualquier cosa que se guarde desde aquí (POST, PATCH, PUT, DELETE) lo borra.
 *   - Lo que cambie otra persona se ve a los DURA_MS, o al recargar.
 *
 * Va por debajo de axios (adapter): cada quien recibe su propia copia ya leída
 * del texto, así que una pantalla que le cambie algo a la lista no se la daña a
 * otra. Dos pantallas que la piden a la vez comparten la misma petición.
 */
const RECORDAR = new Set(['/tiendas', '/productos/categorias', '/roles', '/reserva/info'])
const DURA_MS  = 5 * 60_000

const guardado = new Map()   // llave → { promesa, hasta }

function llaveDe(config) {
  if ((config.method || 'get').toLowerCase() !== 'get' || config.signal || config.responseType) return null
  if (!RECORDAR.has(config.url)) return null
  return `${config.headers?.Authorization ?? ''}|${config.url}|${JSON.stringify(config.params ?? {})}`
}

export function olvidarCatalogos() {
  guardado.clear()
}

/** Envuelve el adapter de axios: `config => promesa de respuesta`. */
export function conMemoria(adaptador) {
  return async (config) => {
    if ((config.method || 'get').toLowerCase() !== 'get') {
      // Antes y después: lo que se haya pedido mientras se guardaba tampoco sirve.
      olvidarCatalogos()
      try {
        return await adaptador(config)
      } finally {
        olvidarCatalogos()
      }
    }

    const llave = llaveDe(config)
    if (!llave) return adaptador(config)

    let g = guardado.get(llave)
    if (!g || g.hasta < Date.now()) {
      g = { promesa: adaptador(config), hasta: Date.now() + DURA_MS }
      guardado.set(llave, g)
      // Un error no se recuerda.
      g.promesa.catch(() => { if (guardado.get(llave) === g) guardado.delete(llave) })
    }
    const r = await g.promesa
    return { ...r, config }
  }
}
