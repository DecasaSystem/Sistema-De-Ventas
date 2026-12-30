/**
 * Reglas de la cantidad de un producto que ya está en la orden (Editar orden).
 * El servidor las vuelve a revisar (`CambiarCantidad`): esto es para no dejar
 * escribir algo que no se va a poder guardar.
 */

/** Un juego completo va de a N piezas; lo demás, de a una. */
export function pasoDeCantidad(item) {
  const n = Number(item?._piezasJuego) || 0
  // Con otro producto escogido ya no es ese juego.
  return n > 1 && item.producto_id === item._productoOriginal ? n : 1
}

/** Lo entregado y lo que volvió por garantía ya es del cliente. */
export function minimoDeCantidad(item) {
  const suyas = (Number(item?._entregadas) || 0) + (Number(item?._enGarantia) || 0)
  return Math.max(suyas, pasoDeCantidad(item))
}

export function cantidadValida(item) {
  const c = parseInt(item?.cantidad) || 0
  return c >= minimoDeCantidad(item) && c % pasoDeCantidad(item) === 0
}

/** Igual que en el servidor: una programada que espera su día no está empezada. */
export function tallerEmpezado(produccion) {
  if (!produccion || produccion.estado === 'cancelado') return false
  return produccion.estado !== 'pendiente'
    || !!produccion.pasos?.some(p => ['en_proceso', 'completado'].includes(p.estado))
}
