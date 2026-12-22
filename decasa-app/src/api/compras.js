import api from '@/api'

export const getCompras = (estado) => api.get('/compras', { params: estado ? { estado } : {} })
export const crearCompra = (payload) => api.post('/compras', payload)
export const marcarComprado = (id, payload) => api.patch(`/compras/${id}/comprar`, payload)
export const eliminarCompra = (id) => api.delete(`/compras/${id}`)

// Ciclo de compras (auditoría ERP, Fase 2; 2026-12-22): orden de compra → recepción → factura.
export const getOrdenesCompra    = (estado = 'abiertas') => api.get('/compras/ordenes', { params: { estado } })
export const getOrdenCompra      = (id) => api.get(`/compras/ordenes/${id}`)
export const crearOrdenCompra    = (payload) => api.post('/compras/ordenes', payload)
export const accionOrdenCompra   = (id, accion, payload = {}) => api.post(`/compras/ordenes/${id}/${accion}`, payload)
export const recibirOrdenCompra  = (id, payload) => api.post(`/compras/ordenes/${id}/recibir`, payload)
export const facturaOrdenCompra  = (id, payload) => api.post(`/compras/ordenes/${id}/facturas`, payload)
export const getMaterialesCompra = () => api.get('/compras/materiales')
export const getSugeridoComprar  = () => api.get('/compras/sugerido')
export const getPreciosMaterial  = (id) => api.get(`/compras/materiales/${id}/precios`)
export const getEvaluacion       = () => api.get('/compras/proveedores/evaluacion')
export const getAjustesCompras   = () => api.get('/compras/ajustes')
export const guardarAjustesCompras = (payload) => api.put('/compras/ajustes', payload)
export const getProveedores      = () => api.get('/proveedores')
