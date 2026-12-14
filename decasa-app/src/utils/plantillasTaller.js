/**
 * Los pasos de la plantilla del taller para un tipo de mueble (Gestión → Ajustes
 * → Taller; PlantillasTaller en el servidor). Usuario, 2026-12-14.
 */
import { SPECS_TEMPLATES, resolverCategoria } from '@/constants/specsConfig'

/** El tipo de mueble (clave de las especificaciones) a partir de nombre/categoría. */
export const tipoDeMueble = (...textos) => resolverCategoria(...textos) ?? 'generico'

/**
 * { titulo, pasos: [{ tipo_proceso, orden }] } o null si ese tipo no tiene pasos.
 * Se saltan los pasos apagados en Producción → Procesos y los que no aplican
 * (`sinPasos`, ej. despacho en lo que va a la Reserva).
 */
export function pasosDePlantilla(plantillas, tipo, tiposProceso = [], sinPasos = []) {
  const p = plantillas?.[tipo]
  if (!p?.pasos?.length) return null
  const activos = new Set(tiposProceso.filter(t => t.activo).map(t => t.clave))
  const pasos = p.pasos.filter(c => activos.has(c) && !sinPasos.includes(c))
  if (!pasos.length) return null
  return {
    titulo: SPECS_TEMPLATES[tipo]?.titulo ?? tipo,
    pasos: pasos.map((c, i) => ({ tipo_proceso: c, orden: i + 1 })),
  }
}
