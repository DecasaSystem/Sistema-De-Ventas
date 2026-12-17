/**
 * Qué se le hace en la fábrica a un mueble de inventario: cambio de tela, de
 * color, un arreglo o una modificación. Vive en las specs (`trabajo`); lo
 * marcado antes de que hubiera tipos era tela. Solo el cambio de tela lleva tela
 * nueva; los otros, que se diga qué.
 */
export const TRABAJOS_FABRICA = [
  { k: 'tela',    label: 'Cambio de tela',  icono: '🧵' },
  { k: 'color',   label: 'Cambio de color', icono: '🎨',
    pregunta: '¿Qué color lleva?', ejemplo: 'Ej: lacar en nogal oscuro, patas en negro mate…' },
  { k: 'arreglo', label: 'Arreglo',         icono: '🔧',
    pregunta: '¿Qué hay que arreglarle?', ejemplo: 'Ej: cambiar pata rota, ajustar cajón, retocar rayón…' },
  // Agregarle o cambiarle algo que no está roto (cubierta de madera en vez de vidrio).
  { k: 'modificacion', label: 'Modificación', icono: '🪚',
    pregunta: '¿Qué se le agrega o se le cambia?', ejemplo: 'Ej: cubierta de madera en vez de vidrio, agregarle un cajón…' },
]

export function trabajoDe(item) {
  // `trabajo` suelto es el del ítem que se está agregando, que aún no tiene specs.
  return item.specs?.trabajo || item.trabajo || 'tela'
}
export function trabajoInfo(item) { return TRABAJOS_FABRICA.find(t => t.k === trabajoDe(item)) }
export function esCambioTela(item) { return trabajoDe(item) === 'tela' }
export function elegirTrabajoItem(item, k) {
  item.specs = { ...(item.specs ?? {}), trabajo: k }
  if (k !== 'tela') {
    delete item.specs.tela
    item._telaSelections = {}
  }
}

// ── Selección de tela nueva por campo (marca → tipo → color) ────────────────
export function getTelaSelection(item, key) {
  if (!item._telaSelections[key]) item._telaSelections[key] = { marca: '', tipo: '', color: '' }
  return item._telaSelections[key]
}
export function telaResumidaCampo(item, key) {
  const s = item._telaSelections?.[key]
  if (!s?.marca || !s?.tipo || !s?.color) return ''
  return [s.marca, s.tipo, s.color].join(' · ')
}
