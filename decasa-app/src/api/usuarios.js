import api from './index'

export const getUsuarios = (params = {}) => api.get('/usuarios', { params })
export const getUsuario = (id) => api.get(`/usuarios/${id}`)
export const createUsuario = (data) => api.post('/usuarios', data)
export const updateUsuario = (id, data) => api.put(`/usuarios/${id}`, data)
export const toggleActivo = (id) => api.patch(`/usuarios/${id}/toggle-activo`)
// Qué grupos de avisos le llegan (Trabajadores → Notificaciones)
export const getNotificacionesUsuario = (id) => api.get(`/usuarios/${id}/notificaciones`)
export const setNotificacionesUsuario = (id, grupos) => api.put(`/usuarios/${id}/notificaciones`, { grupos })
// Qué le llega urgente (rojo y fijado en la campana). Ver NotificacionesUsuarioController.
export const setUrgentesUsuario = (id, urgentes) => api.put(`/usuarios/${id}/notificaciones`, { urgentes })
export const getMisUrgentes = () => api.get('/auth/mis-notificaciones')
export const setMisUrgentes = (urgentes) => api.put('/auth/mis-notificaciones', { urgentes })
// Avisos repetitivos: uno por uno (false) o en un resumen al día (true). Ver TiposNotificacion::RESUMIBLES.
export const setResumenUsuario = (id, resumen) => api.put(`/usuarios/${id}/notificaciones`, { resumen })
export const setMisResumen = (resumen) => api.put('/auth/mis-notificaciones', { resumen })
export const resetPassword =(id, password) => api.post(`/usuarios/${id}/reset-password`, { password })
// Que entre con su correo de verdad: le llega un enlace (InvitarCuenta en el servidor).
// Los datos de quien tiene la sesión (Configuración → Mi cuenta).
export const getMisDatos     = () => api.get('/auth/mis-datos')
export const guardarMisDatos = (datos) => api.patch('/auth/mis-datos', datos)
export const invitarUsuario = (id, correo, por = 'correo') => api.post(`/usuarios/${id}/invitacion`, { correo, por })
export const anularInvitacion = (id) => api.delete(`/usuarios/${id}/invitacion`)
// Va a reemplazar a alguien en otra tienda, o a apoyar (Trabajadores → ficha).
// Ver UsuarioReemplazoController en el servidor.
export const getReemplazosUsuario = (id) => api.get(`/usuarios/${id}/reemplazos`)
export const getEquipoParaReemplazo = (tiendaId, desde) => api.get('/usuarios/reemplazos/equipo', { params: { tienda_id: tiendaId, desde } })
export const crearReemplazo = (id, data) => api.post(`/usuarios/${id}/reemplazos`, data)
export const editarReemplazo = (id, rid, data) => api.patch(`/usuarios/${id}/reemplazos/${rid}`, data)
export const yaVolvioReemplazo = (id, rid) => api.post(`/usuarios/${id}/reemplazos/${rid}/ya-volvio`)
export const quitarReemplazo = (id, rid) => api.delete(`/usuarios/${id}/reemplazos/${rid}`)
