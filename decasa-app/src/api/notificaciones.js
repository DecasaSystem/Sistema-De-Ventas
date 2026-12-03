import api from './index'

export const notificacionesApi = {
  listar:       (antesDe) => api.get('/notificaciones', { params: antesDe ? { antes_de: antesDe } : {} }),
  // Un aviso completo: la lista de un resumen del día que llegó en vivo o por el push
  obtener:      (id) => api.get(`/notificaciones/${id}`, { silencioso: true }),
  marcarLeida:  (id) => api.patch(`/notificaciones/${id}/leida`),
  marcarTodas:  ()   => api.patch('/notificaciones/leer-todas'),
  eliminar:     (id) => api.delete(`/notificaciones/${id}`),
  eliminarTodas: ()  => api.delete('/notificaciones/todas'),
}
