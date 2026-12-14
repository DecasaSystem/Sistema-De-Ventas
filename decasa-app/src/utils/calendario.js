/**
 * Qué días se abre (horario + días especiales + festivos), para avisar antes de
 * escoger una fecha cerrada. La regla vive en el servidor (CalendarioNegocio);
 * aquí solo se pide una vez por tienda y se recuerda mientras la app esté
 * abierta. Usuario, 2026-12-14.
 */
import api from '@/api'
import { hoyBogota } from '@/utils/fechas'

const pedidos = new Map()   // tiendaId|'general' → Promise<{ cerrados, horario } | null>

/** Los días cerrados de hoy a ~13 meses, de la tienda o el general (null). */
export function cargarCalendario(tiendaId = null) {
  const llave = tiendaId || 'general'
  if (!pedidos.has(llave)) {
    const hoy = hoyBogota()
    const [a, m, d] = hoy.split('-').map(Number)
    const hasta = new Date(Date.UTC(a, m - 1, d + 400)).toISOString().slice(0, 10)
    pedidos.set(llave, api.get('/calendario', {
      params: { desde: hoy, hasta, ...(tiendaId ? { tienda_id: tiendaId } : {}) },
      silencioso: true,
    }).then(r => r.data).catch(() => { pedidos.delete(llave); return null }))
  }
  return pedidos.get(llave)
}

/** Después de cambiar el horario o un día especial en Gestión. */
export function olvidarCalendario() {
  pedidos.clear()
}

const sumarDia = (f, n = 1) => {
  const [a, m, d] = f.split('-').map(Number)
  return new Date(Date.UTC(a, m - 1, d + n)).toISOString().slice(0, 10)
}

/** El primer día abierto desde `fecha` (incluida), con la lista de cerrados. */
export function siguienteAbierto(cerrados, fecha) {
  let f = fecha
  for (let i = 0; i < 60 && cerrados?.[f]; i++) f = sumarDia(f)
  return f
}

/** "lun 14 dic" */
export function fechaCorta(f) {
  const [a, m, d] = f.split('-').map(Number)
  return new Date(Date.UTC(a, m - 1, d)).toLocaleDateString('es-CO', {
    weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC',
  }).replace(/\./g, '')
}
