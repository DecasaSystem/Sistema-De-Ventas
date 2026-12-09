/**
 * Confirmar algo con una hoja propia de la app, en vez del confirm() del
 * navegador (usuario, 2026-12-09: "busca en todos los lugares donde se usa esa
 * notificación de Google para confirmar algo y cámbiala por una propia
 * dependiendo de lo que se haga").
 *
 *   if (!await confirmar('¿Eliminar esta cotización? No afecta inventario ni ventas.',
 *     { boton: 'Eliminar', tono: 'peligro' })) return
 *
 * - La pregunta del principio ("¿Eliminar esta cotización?") sale de título y
 *   el resto de explicación. Con `titulo` se pone uno a mano.
 * - `boton`: lo que hace ("Eliminar", "Pagar", "Archivar"…), nunca "Aceptar".
 * - `tono`: 'peligro' (rojo: borra o quita), 'aviso' (ámbar: no se deshace
 *   fácil o mueve plata) o 'normal' (azul).
 * - Un salto de línea en el texto es un párrafo aparte.
 *
 * Devuelve una promesa: true si tocó el botón, false si canceló, tocó afuera
 * o apretó Escape. La hoja vive una sola vez en App.vue (HojaConfirmar.vue).
 */
import { ref } from 'vue'

const pedido = ref(null)   // { titulo, texto, boton, cancelar, tono, resolver }

/** "¿Quitar la foto? Elena deja de mandarla." → título y explicación. */
function partir(texto) {
  const t = String(texto ?? '').trim()
  const m = t.match(/^(¿[^?]*\?)\s*([\s\S]*)$/)
  return m ? { titulo: m[1], resto: m[2] } : { titulo: null, resto: t }
}

export function confirmar(texto = '', opciones = {}) {
  if (texto && typeof texto === 'object') { opciones = texto; texto = opciones.texto ?? '' }
  // Con título a mano, la pregunta corta del final ("¿Seguir?", "¿Descartarlos?")
  // sobra: ya la hace el título.
  const { titulo, resto } = opciones.titulo
    ? { titulo: opciones.titulo, resto: String(texto ?? '').replace(/\s*¿[^?]{1,60}\?\s*$/, '') }
    : partir(texto)

  // Si ya había una abierta (dos toques seguidos), la anterior se da por cancelada.
  pedido.value?.resolver(false)
  return new Promise(resolver => {
    pedido.value = {
      titulo:   titulo ?? '¿Seguro?',
      texto:    resto,
      boton:    opciones.boton ?? 'Sí, seguir',
      cancelar: opciones.cancelar ?? 'Cancelar',
      tono:     opciones.tono ?? 'normal',
      resolver,
    }
  })
}

export function responderConfirmacion(si) {
  const p = pedido.value
  pedido.value = null
  p?.resolver(!!si)
}

export function useConfirmar() {
  return { confirmar, pedido, responder: responderConfirmacion }
}
