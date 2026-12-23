import api from './index'

export const getCostos       = ()      => api.get('/configuracion/costos')
export const guardarCostos   = (data)  => api.put('/configuracion/costos', data)
export const crearCargo      = (data)  => api.post('/configuracion/costos/cargos', data)
export const eliminarCargo   = (cargo) => api.delete(`/configuracion/costos/cargos/${cargo}`)
export const guardarFactorVenta = (factor) => api.put('/configuracion/costos/factor-venta', { factor_venta_sugerido: factor })
export const crearProceso    = (data)  => api.post('/configuracion/costos/procesos', data)
export const eliminarProceso = (id)    => api.delete(`/configuracion/costos/procesos/${id}`)
// Mano de obra sin costo fijo (Esqueletería…): el costo se escribe en cada ficha
export const getTiposManoObra    = ()         => api.get('/costos/tipos-mano-obra')
export const crearTipoManoObra   = (nombre)   => api.post('/costos/tipos-mano-obra', { nombre })
export const editarTipoManoObra  = (id, data) => api.patch(`/costos/tipos-mano-obra/${id}`, data)
export const borrarTipoManoObra  = (id)       => api.delete(`/costos/tipos-mano-obra/${id}`)
export const getPrecisionCotizador = () => api.get('/cotizador/precision')
// Desperdicio e indirectos generales: recalcula todas las recetas
export const guardarExtrasCostos = (data) => api.put('/configuracion/costos/extras', data)
export const guardarFactores     = (data) => api.put('/configuracion/costos/factor-venta', data)
export const guardarReglasCotizador = (texto) => api.put('/configuracion/costos/reglas-cotizador', { reglas_cotizador: texto })
// "¿Qué pasa si…?": no cambia nada, solo calcula
export const simularCostos       = (data) => api.post('/costos/simular', data)
export const getMargenVentas     = (params = {}) => api.get('/costos/margen-ventas', { params })
