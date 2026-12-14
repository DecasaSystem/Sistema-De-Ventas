import api from './index'
import { olvidarCalendario } from '@/utils/calendario'

// Lo que cambia el horario o los días especiales: el calendario que avisa en
// las fechas (utils/calendario) se vuelve a pedir.
const yOlvidar = (p) => p.then((r) => { olvidarCalendario(); return r })

// Interruptores de Gestión → Ajustes. Leerlos, cualquiera; cambiarlos, supervisor.
export const getAjustesSistema = (opciones = {}) =>
  api.get('/ajustes-sistema', opciones)

export const guardarAjustesSistema = (data) =>
  yOlvidar(api.patch('/ajustes-sistema', data))

// Días que no se abre como siempre (24 y 31 dic, inventario). Solo supervisor.
export const getDiasEspeciales     = () => api.get('/dias-especiales')
export const crearDiaEspecial      = (data) => yOlvidar(api.post('/dias-especiales', data))
export const actualizarDiaEspecial = (id, data) => yOlvidar(api.patch(`/dias-especiales/${id}`, data))
export const eliminarDiaEspecial   = (id) => yOlvidar(api.delete(`/dias-especiales/${id}`))
