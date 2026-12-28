/**
 * El botón "Entrar con Google". Lo dibuja Google, no nosotros: es el que la
 * gente reconoce y el único permitido por sus reglas de marca. Lo usan la
 * entrada y la invitación (InvitacionView).
 */
const ID = import.meta.env.VITE_GOOGLE_CLIENT_ID ?? ''
export const hayGoogle = !!ID

function cargarScript() {
  return new Promise((resolve, reject) => {
    if (window.google?.accounts?.id) return resolve()
    const existente = document.getElementById('gsi-client')
    if (existente) {
      existente.addEventListener('load', () => resolve())
      existente.addEventListener('error', reject)
      return
    }
    const s = document.createElement('script')
    s.id     = 'gsi-client'
    s.src    = 'https://accounts.google.com/gsi/client'
    s.async  = true
    s.defer  = true
    s.onload  = () => resolve()
    s.onerror = reject
    document.head.appendChild(s)
  })
}

/**
 * Lo pone en `caja` y llama `alEntrar(credencial)`. Devuelve false si no está
 * configurado o no cargó (sin internet hacia Google, bloqueado): la contraseña
 * tiene que seguir ahí. `ancho`: el de los campos, que Google lo pide en píxeles.
 * Entrar nunca puede depender de que un tercero responda.
 */
export async function ponerBotonGoogle(caja, alEntrar, { texto = 'signin_with', ancho = 320 } = {}) {
  if (!ID) return false
  try {
    await cargarScript()
    window.google.accounts.id.initialize({ client_id: ID, callback: (r) => alEntrar(r.credential) })
    window.google.accounts.id.renderButton(caja, {
      theme: 'outline', size: 'large', text: texto, shape: 'rectangular',
      width: Math.round(Math.max(200, Math.min(400, ancho))), locale: 'es',
    })
    return true
  } catch {
    return false
  }
}
