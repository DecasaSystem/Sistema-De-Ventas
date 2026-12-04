/**
 * Cuentas de la copia de una receta a otra medida (usuario, 2026-12-04). Las usan "Copiar a
 * otra medida" (CopiarReceta) y "Pasar a Inventario" (PasarAInventario): las dos tienen que
 * dar las mismas cantidades.
 */

/** Los números de un nombre de medida: "1,60 x 1,90" → [1.6, 1.9] */
export function numeros(texto) {
  return (String(texto ?? '').match(/\d+(?:[.,]\d+)?/g) ?? []).map(n => parseFloat(n.replace(',', '.'))).filter(n => n > 0)
}

/** % sugerido de una medida a otra: por el área si las dos traen las mismas medidas, si no por la primera */
export function sugerirPct(desde, hasta) {
  const a = numeros(desde), b = numeros(hasta)
  if (!a.length || !b.length) return null
  const prod = (xs) => xs.reduce((p, x) => p * x, 1)
  const r = a.length === b.length ? prod(b) / prod(a) : b[0] / a[0]
  return Math.round((r - 1) * 1000) / 10
}

// Lo que se cuenta por unidades: se redondea hacia arriba (no hay media pata)
const POR_UNIDAD = new Set(['u', 'un', 'und', 'unid', 'unidad', 'unidades', 'pieza', 'piezas', 'pza', 'pz', 'par', 'pares', 'juego', 'juegos', 'kit',
  'lamina', 'laminas', 'lámina', 'láminas', 'hoja', 'hojas', 'plancha', 'planchas'])
export const porUnidad = (unidad) => POR_UNIDAD.has(String(unidad ?? '').toLowerCase().replace(/[.\s]/g, ''))

/** La cantidad de un renglón con el %: `f` = { cantidad, unidad, ajusta } */
export function ajustada(f, p) {
  if (!f.ajusta) return f.cantidad
  const x = f.cantidad * (1 + p / 100)
  if (x <= 0) return 0
  return porUnidad(f.unidad) ? Math.ceil(x - 1e-9) : Math.round(x * 1000) / 1000
}

/** "1,5" → 1.5; null si no es un número */
export const num = (v) => { const x = parseFloat(String(v ?? '').replace(',', '.')); return Number.isFinite(x) ? x : null }
