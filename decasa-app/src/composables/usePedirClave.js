/**
 * Volver a escribir la contraseña antes de algo grave: cambiar roles, pagar
 * nómina, cambiar correos (App\Support\ClaveReciente en el servidor).
 *
 * Ninguna pantalla la llama: el servidor contesta 409 `pide_clave`, api/index.js
 * abre la hoja (HojaClave.vue, una sola en App.vue) y repite la petición. Vale
 * 15 minutos en esa sesión. Devuelve true si la escribió bien, false si canceló.
 */
import { ref } from 'vue'

export const claveAbierta = ref(false)
let enCurso = null
let resolver = null

export function pedirClave() {
  // Varias peticiones a la vez: una sola hoja para todas.
  if (!enCurso) {
    enCurso = new Promise((r) => { resolver = r })
    claveAbierta.value = true
  }
  return enCurso
}

export function responderClave(si) {
  const r = resolver
  enCurso = null
  resolver = null
  claveAbierta.value = false
  r?.(si)
}
