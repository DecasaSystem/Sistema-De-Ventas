import api from './index'

export const getMateriales       = (search = '') => api.get('/materiales', { params: { search } })
export const crearMaterial       = (data) => api.post('/materiales', data)
export const actualizarMaterial  = (id, data) => api.patch(`/materiales/${id}`, data)
export const importarMateriales  = () => api.post('/materiales/importar')
// Pasa el material a otro solo en las fichas escogidas: { reemplazar_con_id, fichas: [ids] }
export const reemplazarMaterial  = (id, data) => api.post(`/materiales/${id}/reemplazar`, data)
export const getHistorialMaterial = (id) => api.get(`/materiales/${id}/historial`)
export const getMaterialesArchivados = () => api.get('/materiales', { params: { archivados: 1 } })
export const restaurarMaterial       = (id) => api.post(`/materiales/${id}/restaurar`)

// Existencias de materias primas (auditoría ERP, Fase 2)
export const getExistencias        = () => api.get('/materiales/existencias')
// { lleva_existencias?, stock_minimo? }
export const configurarExistencias = (id, data) => api.patch(`/materiales/${id}/existencias`, data)
export const getMovimientosMaterial = (id) => api.get(`/materiales/${id}/movimientos`)
// { tipo: entrada|salida|conteo, cantidad, costo_unitario?, motivo?, orden_id? }
export const moverMaterial         = (id, data) => api.post(`/materiales/${id}/movimientos`, data)
export const definirConsumoAutomatico = (activo) => api.put('/materiales/consumo-automatico', { activo })
