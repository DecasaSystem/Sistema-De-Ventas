import api from './index'

export const getFichas              = (params = {}) => api.get('/fichas-tecnicas', { params })
// Los productos de Inventario con su receta (o en espera) y las fichas sueltas
export const getRecetasProductos    = () => api.get('/fichas-tecnicas/productos')
// Importado o comprado hecho (no se le calcula costo); origen null le quita la marca
export const marcarOrigenProducto   = (productoId, origen, nota = null) =>
  api.put(`/fichas-tecnicas/productos/${productoId}/origen`, { origen, nota })
export const getFicha               = (id) => api.get(`/fichas-tecnicas/${id}`)
export const crearFicha             = (data) => api.post('/fichas-tecnicas', data)
export const getMaterialesSugeridos = (search) => api.get('/fichas-tecnicas/materiales-sugeridos', { params: { search } })
export const actualizarFicha        = (id, data) => api.patch(`/fichas-tecnicas/${id}/items`, data)
export const eliminarFicha          = (id) => api.delete(`/fichas-tecnicas/${id}`)
// `destino` = { producto_id, variante_config_id }: la copia queda como receta de esa versión
export const duplicarFicha          = (id, nombre, destino = {}) => api.post(`/fichas-tecnicas/${id}/duplicar`, { ...(nombre ? { nombre } : {}), ...destino })
export const vincularProducto       = (id, producto_id, variante_config_id = null) =>
  api.patch(`/fichas-tecnicas/${id}/producto`, { producto_id, variante_config_id })
export const buscarProductos        = (search) => api.get('/productos', { params: { search, limit: 20 } })
// Archivadas (borrar = archivar): ?archivadas=1 trae solo esas
export const getFichasArchivadas    = () => api.get('/fichas-tecnicas', { params: { archivadas: 1 } })
export const restaurarFicha         = (id) => api.post(`/fichas-tecnicas/${id}/restaurar`)
// Cómo fue cambiando el costo de la receta y por qué
export const getHistorialFicha      = (id) => api.get(`/fichas-tecnicas/${id}/historial`)

// Al revés de vincular: la receta hecha en Costos crea su producto en Inventario
export const pasarAInventario       = (id, data) => api.post(`/fichas-tecnicas/${id}/a-inventario`, data)
