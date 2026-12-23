const NOMBRES = {
  efectivo: 'efectivo', transferencia: 'transferencia', tarjeta: 'tarjeta', addi: 'Addi', otro: 'otro medio',
}

/** "✓ Pagada · tarjeta y efectivo": lo que antes tocaba escribir en una nota. */
export function textoPagada(formas) {
  const lista = (formas ?? []).map(f => NOMBRES[f] ?? f)
  if (!lista.length) return '✓ Pagada'
  const medios = lista.length > 1 ? `${lista.slice(0, -1).join(', ')} y ${lista.at(-1)}` : lista[0]
  return `✓ Pagada · ${medios}`
}
