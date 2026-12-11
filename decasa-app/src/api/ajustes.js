import api from './index'

// Interruptores de Gestión → Ajustes. Leerlos, cualquiera; cambiarlos, supervisor.
export const getAjustesSistema = (opciones = {}) =>
  api.get('/ajustes-sistema', opciones)

export const guardarAjustesSistema = (data) =>
  api.patch('/ajustes-sistema', data)

// Días que no se abre como siempre (24 y 31 dic, inventario). Solo supervisor.
export const getDiasEspeciales     = () => api.get('/dias-especiales')
export const crearDiaEspecial      = (data) => api.post('/dias-especiales', data)
export const actualizarDiaEspecial = (id, data) => api.patch(`/dias-especiales/${id}`, data)
export const eliminarDiaEspecial   = (id) => api.delete(`/dias-especiales/${id}`)
