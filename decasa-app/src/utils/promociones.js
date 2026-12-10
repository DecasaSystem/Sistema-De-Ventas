/**
 * Promociones por tienda (Inventario → Promociones): qué promoción le toca a
 * una línea de la orden y cuánto le rebaja. El servidor guarda el precio ya
 * rebajado, como con el descuento por producto, más `promocion_id`.
 *
 * La misma cuenta que Promocion::precioCon en el backend.
 */
import { formatearPesos } from '@/utils/pesos'

/**
 * ¿Esta línea puede llevar promoción? Lo del catálogo a su precio: de stock o
 * mandado a fabricar igual. Lo personalizado (otro precio), lo que espera
 * precio del taller, los regalos y las restauraciones no.
 * `_sin_promo`: vino de un borrador o cotización guardados, con el precio ya
 * rebajado (o no): volver a aplicarla lo rebajaría dos veces.
 */
export function puedeLlevarPromo(item) {
  if (!item?.producto_id || item._sin_promo) return false
  if (item._regalo || item._cotizarPrecio || item._es_restauracion) return false
  if (item.es_personalizado && !item._fabricar_pedido) return false
  return true
}

/** Las opciones elegidas de la línea: una sola, o varias (1.40 y con baúl). */
function opcionesDe(item) {
  const ids = [...(item._config_ids ?? []), item._config_id].filter(Boolean).map(Number)
  return new Set(ids)
}

/** Piezas en que se parte el precio de la promoción si se vende por pieza suelta. */
function partes(item) {
  const n = Number(item._piezas_por_juego) || 0
  return n > 1 && item._por_juego === false ? n : 1
}

/** Cuánto le quita la promoción a una unidad de la línea, en pesos. */
export function rebajaDePromo(promo, item) {
  if (!promo) return 0
  const base  = Number(item.precio_unitario) || 0
  const valor = Number(promo.valor) || 0
  const n     = partes(item)
  let rebaja = 0
  if (promo.tipo === 'porcentaje') rebaja = Math.round(base * valor / 100)
  else if (promo.tipo === 'monto') rebaja = Math.round(valor / n)
  else if (promo.tipo === 'precio') rebaja = base - Math.round(valor / n)
  return Math.max(0, Math.min(base, rebaja))
}

/**
 * La promoción de la línea entre las que corren en la tienda de la venta
 * (llegan una fila por producto o versión: una promoción de varios productos
 * sale varias veces con el mismo `id`). La de una medida o tela, o la "sin
 * opciones" cuando la línea no lleva ninguna, gana sobre la del producto
 * entero; entre dos del mismo nivel, la que más rebaja.
 *
 * Y solo las que le sirven a esa clase de línea (`aplica_a`, como
 * Promocion::porQueNoAplica en el servidor): de stock, la pieza puntual de su
 * tienda mientras le quede cupo, todo, o solo lo que se manda a fabricar. La
 * pieza va por encima de las demás. `tiendaVentaId`: de dónde sale la línea
 * cuando no dice otra tienda.
 */
export function aplicaALaLinea(promo, item, tiendaVentaId = null) {
  const fabricar = Boolean(item._fabricar_pedido)
  switch (promo.aplica_a ?? 'todo') {
    case 'existencia': return !fabricar
    case 'fabricar':   return fabricar
    case 'pieza': {
      if (fabricar) return false
      const origen = item.tienda_origen_id ?? tiendaVentaId
      const queda = promo.cupo_restante ?? Infinity
      return Number(origen) === Number(promo.tienda_origen_id) && queda >= (Number(item.cantidad) || 1)
    }
    default: return true
  }
}

export function promoParaItem(promos, item, tiendaVentaId = null) {
  if (!promos?.length || !puedeLlevarPromo(item)) return null
  let delProducto = promos.filter(p =>
    Number(p.producto_id) === Number(item.producto_id) && aplicaALaLinea(p, item, tiendaVentaId))
  if (!delProducto.length) return null
  const piezas = delProducto.filter(p => p.aplica_a === 'pieza')
  if (piezas.length) delProducto = piezas

  const opciones = opcionesDe(item)
  const sinVersion = !opciones.size && !item.variante_id
  const concretas = delProducto.filter(p =>
    (p.config_id && opciones.has(Number(p.config_id))) ||
    (p.variante_id && Number(p.variante_id) === Number(item.variante_id)) ||
    (p.sin_versiones && sinVersion)
  )
  const generales = delProducto.filter(p => !p.config_id && !p.variante_id && !p.sin_versiones)
  const candidatas = concretas.length ? concretas : generales
  if (!candidatas.length) return null
  return candidatas.reduce((mejor, p) => rebajaDePromo(p, item) > rebajaDePromo(mejor, item) ? p : mejor)
}

/** Las promociones de un producto (para marcarlo en la búsqueda). */
export function promosDelProducto(promos, productoId) {
  return (promos ?? []).filter(p => Number(p.producto_id) === Number(productoId))
}

/** "−15 %", "−$200.000", "a $1.290.000". */
export function textoRebaja(promo) {
  if (!promo) return ''
  const v = Number(promo.valor) || 0
  if (promo.tipo === 'porcentaje') return `−${Number.isInteger(v) ? v : v.toFixed(1)} %`
  if (promo.tipo === 'monto') return `−$${formatearPesos(v)}`
  return `a $${formatearPesos(v)}`
}

/** A qué aplica, en el orden en que se ofrece ("solo fabricar" de última). */
export const ALCANCES_PROMO = [
  { valor: 'existencia', titulo: 'Solo existencia',       ayuda: 'Lo que ya está fabricado y libre en cualquier tienda o en la fábrica.' },
  { valor: 'pieza',      titulo: 'Una pieza específica',  ayuda: 'Un mueble puntual de una tienda, por ejemplo el de exhibición. Al venderlo deja de aplicar sola.' },
  { valor: 'todo',       titulo: 'Existencia y para fabricar', ayuda: 'Lo de stock y lo que se manda a fabricar.' },
  { valor: 'fabricar',   titulo: 'Solo para fabricar',    ayuda: 'Solo lo que se manda a fabricar.' },
]

/** "Solo existencia", "Pieza de El Edén (1 de 1)"… para la lista y Nueva orden. */
export function textoAlcance(promo) {
  if (!promo) return ''
  if (promo.aplica_a === 'pieza') {
    const cupo = promo.cupo ? ` · quedan ${promo.cupo_restante ?? promo.cupo} de ${promo.cupo}` : ''
    return `Pieza de ${promo.tienda_origen || 'una tienda'}${cupo}`
  }
  return ALCANCES_PROMO.find(a => a.valor === (promo.aplica_a ?? 'todo'))?.titulo ?? ''
}

/** "31 oct": hasta cuándo va, corto. */
export function textoHasta(fecha) {
  if (!fecha) return ''
  const [a, m, d] = String(fecha).slice(0, 10).split('-').map(Number)
  const meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic']
  return `${d} ${meses[m - 1]}${a !== new Date().getFullYear() ? ' ' + a : ''}`
}
