import api from './index'
import { cabecerasDeEntrada } from '@/utils/paseAparato'

export const login = (email, password) =>
  api.post('/auth/login', { email, password }, { headers: cabecerasDeEntrada(email) })

// El ID token que devuelve el botón de Google. El servidor lo verifica contra
// Google y responde la sesión, igual que el login normal.
export const loginGoogle = (credential) =>
  api.post('/auth/google', { credential }, { headers: cabecerasDeEntrada() })

// La invitación por correo: con Google, con la contraseña que creó, o las dos.
export const aceptarInvitacion = (llave, datos) =>
  api.post(`/auth/invitaciones/${llave}`, datos, { headers: cabecerasDeEntrada() })

// Olvidé mi contraseña: pide el enlace, mira de quién es y crea la nueva.
export const pedirClaveNueva = (email) => api.post('/auth/olvide-clave', { email })
export const verClaveNueva   = (llave) => api.post('/auth/nueva-clave/ver', { llave }, { silencioso: true })
export const crearClaveNueva = (datos) => api.post('/auth/nueva-clave', datos, { headers: cabecerasDeEntrada() })

export const logout = () =>
  api.post('/auth/logout')

export const me = () =>
  api.get('/auth/me')
