/**
 * Las dos listas del embudo comercial (usuario, 2026-12-23), de Gestión →
 * Ajustes: cómo nos conoció el cliente y por qué se perdió una cotización.
 * Se piden una vez por sesión de la app; si fallan, van las de fábrica (las
 * mismas del servidor, AjustesSistema::ORIGENES_FABRICA / MOTIVOS_FABRICA).
 */
import { getAjustesSistema } from '@/api/ajustes'

export const ORIGENES_FABRICA = ['Instagram', 'Facebook', 'WhatsApp', 'Referido', 'Pasó por la tienda', 'Google', 'Ya era cliente', 'Otro']
export const MOTIVOS_FABRICA  = ['Precio', 'Tiempo de entrega', 'Compró en otro lado', 'No respondió', 'Lo pensó mejor', 'No había lo que buscaba', 'Otro']

let pedido = null

export function listasEmbudo() {
  pedido ??= getAjustesSistema({ silencioso: true })
    .then(({ data }) => ({
      origenes: data?.origenes_cliente?.length ? data.origenes_cliente : ORIGENES_FABRICA,
      motivos:  data?.motivos_perdida?.length ? data.motivos_perdida : MOTIVOS_FABRICA,
    }))
    .catch(() => { pedido = null; return { origenes: ORIGENES_FABRICA, motivos: MOTIVOS_FABRICA } })
  return pedido
}

/** Después de cambiarlas en Gestión, para que la próxima vez se vuelvan a pedir. */
export function olvidarListasEmbudo() { pedido = null }
