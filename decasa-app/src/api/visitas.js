import api from './index'

// Citas → Visitas: visitas y tareas que alguien le asigna a otra persona.

// ver: 'mias' (las que me asignaron y las que asigné) o 'todas' (supervisor).
export const getVisitas = (ver = 'mias') =>
  api.get('/visitas', { params: { ver } })

// El número de Citas en el Inicio: las que me toca hacer.
export const getVisitasPendientes = () =>
  api.get('/visitas/pendientes/cuantas', { silencioso: true })

// A quién se le puede asignar: cualquiera activo que use el programa.
export const getPersonasParaVisitas = () =>
  api.get('/visitas/personas')

export const crearVisita = (data) =>
  api.post('/visitas', data)

export const editarVisita = (id, data) =>
  api.patch(`/visitas/${id}`, data)

// estado: 'realizada' | 'no_realizada'; resultado obligatorio si no se hizo.
export const cerrarVisita = (id, data) =>
  api.post(`/visitas/${id}/cerrar`, data)

export const cancelarVisita = (id, motivo) =>
  api.post(`/visitas/${id}/cancelar`, { motivo })
