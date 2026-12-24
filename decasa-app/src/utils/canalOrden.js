/**
 * El canal en vivo del chat de una orden, compartido.
 *
 * Desde que hay burbuja (2026-12-24) el mismo chat puede estar dos veces en
 * pantalla: abajo en la orden y en la ventana flotante. Cada uno por su cuenta
 * se dañaban: al cerrar la ventana, `Echo.leave` callaba también el de la orden.
 * Aquí el canal se abre con el primero y se suelta con el último.
 */
const abiertos = new Map()   // ordenId → Set de { alLlegar, alCambiar }

function repartir(id, cual, m) {
  for (const oyente of [...(abiertos.get(id) ?? [])]) oyente[cual]?.(m)
}

/** @returns {Function} para soltarlo */
export function escucharChatOrden(ordenId, oyente) {
  const id    = Number(ordenId)
  const canal = `orden.${id}`
  if (!abiertos.has(id)) {
    abiertos.set(id, new Set())
    window.Echo?.private(canal)
      .listen('.orden.mensaje', (m) => repartir(id, 'alLlegar', m))
      .listen('.orden.mensaje.editado', (m) => repartir(id, 'alCambiar', m))
  }
  abiertos.get(id).add(oyente)

  return () => {
    const oyentes = abiertos.get(id)
    if (!oyentes?.delete(oyente) || oyentes.size) return
    abiertos.delete(id)
    window.Echo?.leave(canal)
  }
}

/** Lo que se acaba de escribir o corregir aquí, al otro chat abierto (sin esperar al servidor). */
export const contarMensajeNuevo    = (ordenId, m) => repartir(Number(ordenId), 'alLlegar', m)
export const contarMensajeCambiado = (ordenId, m) => repartir(Number(ordenId), 'alCambiar', m)
