import api from './index'
import { cabecerasDeEntrada } from '@/utils/paseAparato'

// Código para entrar (App\Services\SegundoPaso en el servidor).
export const entrarConCodigo = (reto, codigo, confiar) =>
  api.post('/auth/segundo-paso', { reto, codigo, confiar }, { headers: cabecerasDeEntrada() })

export const getSegundoPaso    = () => api.get('/auth/dos-pasos', { silencioso: true })
export const prepararSegundoPaso = (datos = {}) => api.post('/auth/dos-pasos/preparar', datos)
export const activarSegundoPaso  = (datos) => api.post('/auth/dos-pasos/activar', datos)
export const nuevosRespaldos   = (codigo) => api.post('/auth/dos-pasos/respaldos', { codigo })
export const quitarSegundoPaso = (codigo) => api.delete('/auth/dos-pasos', { data: { codigo } })
export const olvidarAparatos   = () => api.delete('/auth/dos-pasos/aparatos')
export const quitarSegundoPasoA = (usuarioId) => api.delete(`/usuarios/${usuarioId}/dos-pasos`)
