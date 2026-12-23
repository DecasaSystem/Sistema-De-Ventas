// Lo que comparten las pantallas del ciclo de compras (2026-12-22).

import { nombreEmpresa } from '@/utils/textosNegocio'

export const ESTADOS_OC = {
  por_aprobar: { texto: 'Por aprobar',      clase: 'bg-amber-100 text-amber-800' },
  aprobada:    { texto: 'Esperando',        clase: 'bg-blue-100 text-blue-700' },
  parcial:     { texto: 'Llegó una parte',  clase: 'bg-indigo-100 text-indigo-700' },
  recibida:    { texto: 'Recibida',         clase: 'bg-green-100 text-green-700' },
  cerrada:     { texto: 'Cerrada',          clase: 'bg-gray-100 text-gray-600' },
  anulada:     { texto: 'Anulada',          clase: 'bg-red-100 text-red-700' },
}

export function pesos(n) {
  return '$' + Math.round(Number(n) || 0).toLocaleString('es-CO')
}

/** 2,5 · 100 · 0,25 (sin ceros de más). */
export function cantidad(n) {
  const v = Number(n) || 0
  return v.toLocaleString('es-CO', { maximumFractionDigits: 2 })
}

export function fechaCorta(f) {
  if (!f) return ''
  return new Date(String(f).slice(0, 10) + 'T12:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short' })
}

/** "2,5" o "2.5" → 2.5; vacío → 0. */
export function numero(texto) {
  const v = parseFloat(String(texto ?? '').replace(/\s/g, '').replace(',', '.'))
  return Number.isFinite(v) ? v : 0
}

/** Del texto libre de la solicitud ("4 cajas", "1 rollo de 50m") saca el primer número. */
export function cantidadDeTexto(texto) {
  const m = String(texto ?? '').match(/\d+(?:[.,]\d+)?/)
  return m ? numero(m[0]) : 1
}

/** Texto para mandarle la orden al proveedor por WhatsApp. */
export function textoParaProveedor(oc) {
  const lineas = oc.items.map(i => `• ${cantidad(i.cantidad)} ${i.unidad || 'und'} de ${i.descripcion}` + (i.precio ? ` a ${pesos(i.precio)}` : ''))
  return [
    `Buen día${oc.proveedor ? ', ' + oc.proveedor : ''}. Le enviamos la orden de compra ${oc.referencia} de ${nombreEmpresa()}:`,
    '',
    ...lineas,
    '',
    `Total: ${pesos(oc.total)}`,
    oc.fecha_entrega ? `Para entregar a más tardar el ${fechaCorta(oc.fecha_entrega)}.` : null,
    oc.notas ? `Notas: ${oc.notas}` : null,
    '',
    'Por favor nos confirma. Gracias.',
  ].filter(l => l !== null).join('\n')
}

/** wa.me con el número del proveedor (Colombia si viene sin indicativo). */
export function enlaceWhatsApp(telefono, texto) {
  let n = String(telefono ?? '').replace(/\D/g, '')
  if (n.length === 10) n = '57' + n
  return `https://wa.me/${n}?text=${encodeURIComponent(texto)}`
}
