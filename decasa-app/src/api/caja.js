import api from '@/api'

export const getBalance = (params = {}) =>
  api.get('/caja/balance', { params })

export const getMovimientos = (params = {}) =>
  api.get('/caja/movimientos', { params })

export const registrarMovimiento = (data) =>
  api.post('/caja/movimiento', data)

// Anula (no borra): deja de sumar y queda a la vista con el motivo.
export const eliminarMovimiento = (id, motivo = null) =>
  api.delete(`/caja/movimiento/${id}`, { data: { motivo } })

export const getResumenTiendas = () =>
  api.get('/caja/resumen-tiendas')

// Cierre diario con arqueo (2026-12-22): la sesión abierta, abrir con base,
// cerrar contando el efectivo y la lista de cierres.
export const getSesionCaja = (params = {}) => api.get('/caja/sesion', { params })
export const abrirCaja = (data, params = {}) => api.post('/caja/abrir', data, { params })
export const cerrarCaja = (data, params = {}) => api.post('/caja/cerrar', data, { params })
export const getCierresCaja = (params = {}) => api.get('/caja/cierres', { params })

// Caja del conductor, apagada de fábrica (Gestión → Ajustes, 2026-12-22): quién
// trae efectivo cobrado al entregar, recibirlo en la caja y lo que trae uno mismo.
export const getEfectivoDeEntregas = () => api.get('/caja/efectivo-de-entregas')
export const recibirEfectivoDeEntregas = (data, params = {}) => api.post('/caja/recibir-efectivo', data, { params })
export const getMiEfectivoDeEntregas = () => api.get('/mi-efectivo-de-entregas', { silencioso: true })
