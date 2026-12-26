import api from './index'
import { cabecerasDeEntrada } from '@/utils/paseAparato'

export const login = (email, password) =>
  api.post('/auth/login', { email, password }, { headers: cabecerasDeEntrada(email) })

// El ID token que devuelve el botón de Google. El servidor lo verifica contra
// Google y responde la sesión, igual que el login normal.
export const loginGoogle = (credential) =>
  api.post('/auth/google', { credential }, { headers: cabecerasDeEntrada() })

export const logout = () =>
  api.post('/auth/logout')

export const me = () =>
  api.get('/auth/me')
